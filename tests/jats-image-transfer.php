<?php
declare(strict_types=1);

// Execute the actual controller, SVG validator, proof verifier and private store
// with in-memory native repositories. Real PKP validation is exercised in CI's
// disposable OMP fixture; this harness does not imitate its validation rules.
namespace Illuminate\Http {
    class Request { public function __construct(private array $body) {} public function all() { return $this->body; } }
    class JsonResponse {
        public array $headers = [];
        public function __construct(public array $data, public int $status = 200) {}
        public function header($name, $value) { $this->headers[$name] = $value; return $this; }
    }
}
namespace Symfony\Component\HttpKernel\Exception { class HttpException extends \RuntimeException { public function __construct(int $status, string $message = '') { parent::__construct($message, $status); } } }
namespace PKP\core { class PKPBaseController {} }
namespace PKP\security { class Role { const ROLE_ID_MANAGER = 16, ROLE_ID_SITE_ADMIN = 1, ROLE_ID_SUB_EDITOR = 17, ROLE_ID_ASSISTANT = 4097; } }
namespace PKP\submissionFile { class SubmissionFile { const SUBMISSION_FILE_PROOF = 10; } }
namespace APP\submission { class Submission { const STATUS_QUEUED = 1, STATUS_PUBLISHED = 3; } }
namespace PKP\plugins { class PluginRegistry { public static function getPlugin(...$args) { return null; } } }
namespace PKP\validation { class ValidatorFactory { public static function make($data, $rules) { return new class($data) {
    public function __construct(private array $data) {} public function fails() { return false; } public function validated() { return $this->data; }
}; } } }
namespace APP\core { class Application {
    const ROUTE_PAGE = 1, ASSOC_TYPE_PUBLICATION_FORMAT = 2;
    public static function get() { return new self(); }
    public function getRequest() { return new \NativeRequest(); }
    public static function getRepresentationDAO() { return new \FormatDao(); }
} }
namespace APP\facades { class Repo {
    public static function submission() { return new \Repository('submissions'); }
    public static function publication() { return new \Repository('publications'); }
    public static function submissionFile() { return new \Repository('proofs'); }
    public static function user() { return new \Repository('users'); }
} }
namespace PKP\db { class DAORegistry { public static function getDAO($name) { return new \Dao($name); } } }
namespace Illuminate\Support\Facades { class DB {
    public static function table($name) { return new self(); }
    public function where(...$args) { return $this; }
    public function lockForUpdate() { return $this; }
    public function first() { return null; }
    public function get() { return []; }
    public static function transaction($fn) {
        $before = serialize([\State::$rows, \State::$settings]);
        try {
            if (\State::$duringTransaction) (\State::$duringTransaction)();
            $result = $fn();
            if (\State::$fail === 'commit') throw new \RuntimeException('Injected commit failure');
            return $result;
        } catch (\Throwable $error) { [\State::$rows, \State::$settings] = unserialize($before); throw $error; }
    }
} }
namespace APP\plugins\generic\studioIntegration { class StudioIntegrationPlugin {
    public function getName() { return 'studiointegrationplugin'; }
    public function getEnabled($contextId) { return true; }
    public function getInstallationId(...$args) { return 'omp-fixture'; }
    public function updateSetting($contextId, $key, $value, ...$args) {
        if (++\State::$settingWrites === 2 && \State::$fail === 'setting') throw new \RuntimeException('Injected manifest write failure');
        \State::$settings[$contextId][$key] = $value;
    }
} }
namespace {
    use APP\plugins\generic\studioIntegration\classes\Core\JatsPublicationImages;
    use APP\plugins\generic\studioIntegration\StudioIntegrationApiController;
    use APP\plugins\generic\studioIntegration\StudioIntegrationPlugin;
    use Illuminate\Http\Request;
    const WORKFLOW_STAGE_ID_PRODUCTION = 5, REALLY_BIG_NUMBER = 99999;
    require dirname(__DIR__) . '/StudioIntegrationApiController.php';
    require __DIR__ . '/support/PublicationBuild.php';

    class Record {
        public function __construct(public array $data = []) {}
        public function getId() { return $this->data['id']; }
        public function getData($key, $locale = null) { $value = $this->data[$key] ?? null; return $locale && is_array($value) ? ($value[$locale] ?? null) : $value; }
        public function setData($key, $value, $locale = null) { if ($locale) $this->data[$key][$locale] = $value; else $this->data[$key] = $value; }
        public function getLocalizedData($key) { $value = $this->getData($key); return is_array($value) ? reset($value) : $value; }
        public function getSupportedSubmissionLocales() { return ['en']; }
        public function getSupportedSubmissionMetadataLocales() { return ['en']; }
        public function getPath() { return 'test-press'; }
        public function __call($method, $args) { $key = lcfirst(substr($method, 3)); if (str_starts_with($method, 'set')) $this->setData($key, $args[0]); else return $this->getData($key); }
    }
    class NativeRequest {
        public function getContext() { return new Record(['id' => 1]); }
        public function getUser() { return new Record(['id' => 10]); }
        public function getDispatcher() { return $this; }
        public function url($request, $route, $press, $page, $operation, $path, ...$rest) { return 'https://press.example/index.php/' . implode('/', [$press, $page, $operation, ...$path]); }
    }
    class Repository {
        public function __construct(private string $table) {}
        public function get($id, ...$scope) { return State::$rows[$this->table][$id] ?? null; }
        public function canEditPublication(...$args) { return State::$editor; }
        public function getAccessibleWorkflowStages(...$args) { return State::$editor ? [5 => [16]] : []; }
        public function getSubmissionDir($context, $submission) { return 'presses/' . $context . '/monographs/' . $submission; }
        public function getCollector() { return new class(State::$rows[$this->table]) {
            public function __construct(private array $rows) {}
            private function match($key, $values) { $this->rows = array_filter($this->rows, fn($row) => in_array($row->getData($key), $values, true)); return $this; }
            public function filterBySubmissionIds($ids) { return $this->match('submissionId', $ids); }
            public function filterByFileStages($stages) { return $this->match('fileStage', $stages); }
            public function filterByAssoc($type, $ids) { return $this->match('assocType', [$type])->match('assocId', $ids); }
            public function getMany() { return $this->rows; }
        }; }
        public function validate(...$args) { return State::$fail === 'native-validation' ? ['invalid' => true] : []; }
        public function newDataObject($params) { return new Record($params); }
        public function add($record) {
            if (State::$fail === 'proof-add') throw new RuntimeException('Injected proof creation failure');
            $id = ++State::$nextProof; $record->data['id'] = $id;
            if (State::$fail === 'chapter-loss') unset($record->data['chapterId']);
            State::$rows[$this->table][$id] = $record; return $id;
        }
    }
    class FormatDao {
        public function getByPublicationId($id, ...$scope) { return array_filter(State::$rows['formats'], fn($row) => (int)$row->getData('publicationId') === (int)$id); }
        public function newDataObject() { return new Record(); }
        public function insertObject($record) { $id = ++State::$nextFormat; $record->data['id'] = $id; State::$rows['formats'][$id] = $record; return $id; }
    }
    class Dao {
        public function __construct(private string $name) {}
        public function getPluginSettings($context, $name) { return State::$settings[$context] ?? []; }
        public function getChapter($id, $publication) { $row = State::$rows['chapters'][$id] ?? null; return $row && $row->getData('publicationId') === $publication ? $row : null; }
        public function getEnabledByContextId($context) { return new class { private bool $read = false; public function next() { if ($this->read) return null; $this->read = true; return new Record(['id' => 3, 'dependent' => false, 'supplementary' => false, 'localizedName' => 'Manuscript']); } }; }
    }
    class Store {
        public $fs;
        public function __construct() { $this->fs = $this; }
        public function add($tmp, $path) {
            $image = str_contains($path, '/omi-jats-assets/');
            if ($image && State::$fail === 'image-stage') throw new RuntimeException('Injected image staging failure');
            $bytes = file_get_contents($tmp);
            if (State::$fail === ($image ? 'image-corrupt' : 'proof-corrupt')) $bytes .= 'corrupt';
            $id = ++State::$nextFile; State::$stored[$id] = ['id' => $id, 'path' => $path, 'bytes' => $bytes]; return $id;
        }
        public function get($id) { return isset(State::$stored[$id]) ? (object)State::$stored[$id] : null; }
        public function delete($id) { State::$deleted[] = $id; unset(State::$stored[$id]); }
        public function fileSize($path) { foreach (State::$stored as $file) if ($file['path'] === $path) return strlen($file['bytes']); throw new RuntimeException('Missing stored file'); }
        public function readStream($path) { foreach (State::$stored as $file) if ($file['path'] === $path) { $stream = fopen('php://temp', 'w+b'); fwrite($stream, $file['bytes']); rewind($stream); return $stream; } throw new RuntimeException('Missing stored file'); }
    }
    class State {
        public static array $rows = [], $stored = [], $settings = [], $deleted = [];
        public static int $nextProof = 30, $nextFormat = 6, $nextFile = 0, $settingWrites = 0;
        public static string $fail = '';
        public static bool $editor = true;
        public static $duringTransaction = null;
        public static function reset() {
            self::$stored = self::$settings = self::$deleted = []; self::$nextProof = 30; self::$nextFormat = 6; self::$nextFile = self::$settingWrites = 0; self::$fail = ''; self::$editor = true; self::$duringTransaction = null;
            self::$rows = ['submissions' => [12 => new Record(['id' => 12, 'contextId' => 1, 'currentPublicationId' => 13, 'locale' => 'en', 'stageId' => 5, 'status' => 1])],
                'publications' => [13 => new Record(['id' => 13, 'submissionId' => 12, 'status' => 1, 'lastModified' => '2026-12-14'])],
                'formats' => [5 => new Record(['id' => 5, 'publicationId' => 13, 'physicalFormat' => false, 'isAvailable' => false, 'isApproved' => false, 'urlPath' => 'chapter-jats'])],
                'chapters' => [9 => new Record(['id' => 9, 'publicationId' => 13, 'sourceChapterId' => 7, 'title' => ['en' => 'Chapter']])], 'proofs' => []];
        }
    }
    function response() { return new class { public function json($body, $status = 200) { return new \Illuminate\Http\JsonResponse($body, $status); } }; }
    function app() { return new class { public function get($service) { if ($service !== 'file') throw new LogicException('Unexpected service'); return new Store(); } }; }
    $controller = new StudioIntegrationApiController(new StudioIntegrationPlugin());
    $count = 0;
    function check(bool $ok, string $label): void { global $count; if (!$ok) throw new LogicException($label); $count++; }
    function send(array $body) { global $controller; return $controller->publicationArtifact(new Request($body)); }
    function input(bool $chapter = false, string $nonce = '', ?string $bytes = null, string $mime = 'image/svg+xml'): array {
        $nonce = $nonce ?: str_repeat('a', 64);
        $target = ['submissionId' => 12, 'publicationId' => 13, 'manuscriptId' => 'study-12', 'expectedInstallationId' => 'omp-fixture', 'expectedContextId' => 1, 'jatsImageSet' => $nonce,
            ...($chapter ? ['chapterId' => 9, 'expectedSourceChapterId' => 7, 'chapterPublicationFormatId' => 5] : [])];
        $inspected = send(['action' => 'inspect', ...$target]);
        check($inspected->status === 200 && $inspected->data['jatsImages']['imageSet'] === $nonce, 'Bound scoped inspection failed');
        check($inspected->data['jatsImages']['imageTransfer'] === JatsPublicationImages::capability(), 'Capability differs');
        $bytes ??= '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="10"><path d="M0 0C0 10 20 0 20 10Z" fill="#123456"/></svg>';
        $digest = hash('sha256', $bytes);
        $xml = '<article dtd-version="1.4" xmlns:xlink="http://www.w3.org/1999/xlink"><body><fig><graphic mimetype="image" mime-subtype="' . substr($mime, 6) . '" xlink:href="' . str_replace('OMI_IMAGE_SHA256', $digest, $inspected->data['jatsImages']['imageUrlTemplate']) . '"/></fig></body></article>';
        return [...$target, 'action' => 'transfer', 'confirmed' => true, 'expectedWorkflowToken' => $inspected->data['workflowToken'], 'locale' => 'en', 'genreId' => 3, 'format' => 'jats', 'mediaType' => 'application/xml', 'fileName' => 'study.xml',
            'artifactBase64' => base64_encode($xml), 'build' => PublicationBuild::jats($xml, 'study-12'), 'jatsImages' => [['fileName' => $mime === 'image/svg+xml' ? 'figure.svg' : 'figure.png', 'contentBase64' => base64_encode($bytes), 'mediaType' => $mime, 'sha256' => $digest]]];
    }
    function unchangedState(): string { return serialize([State::$rows, State::$stored, State::$settings]); }
    function rejected(array $body, string $label, ?int $status = null): void {
        $before = unchangedState(); $denied = false;
        try { $response = send($body); $denied = $response->status >= 400 && (!$status || $response->status === $status); }
        catch (\Throwable $error) { $denied = !$status || $error->getCode() === $status; }
        check($denied, 'Expected rejection: ' . $label); check(unchangedState() === $before, 'Rejected request changed native state or leaked stored assets: ' . $label);
    }
    foreach ([false, true] as $chapter) {
        State::reset(); $body = input($chapter);
        $before = unchangedState(); $validated = send([...$body, 'action' => 'validate']);
        check($validated->status === 200 && $validated->data['validated'], 'Validation failed');
        check($validated->data['jatsImageSet'] === $body['jatsImageSet'] && $validated->data['jatsImageDigests'] === array_column($body['jatsImages'], 'sha256'), 'Validation receipt differs');
        check($before === unchangedState() && State::$settingWrites === 0, 'Validate created native state');
        $receipt = send($body); check($receipt->status === 200 && !$receipt->data['unchanged'] && $receipt->data['provenanceVerified'], 'Transfer failed');
        check($receipt->data['jatsImageSet'] === $body['jatsImageSet'] && $receipt->data['jatsImageDigests'] === array_column($body['jatsImages'], 'sha256'), 'Transfer receipt differs');
        check(count(State::$rows['proofs']) === 1 && count(State::$stored) === 2, 'Images must have private file records only, without dependent SubmissionFile rows');
        $proof = State::$rows['proofs'][$receipt->data['submissionFileId']]; $format = State::$rows['formats'][$receipt->data['publicationFormatId']];
        check(!$proof->getData('viewable') && !$format->getIsApproved() && !$format->getIsAvailable() && $proof->getData('chapterId') === ($chapter ? 9 : null), 'Native publication authority changed');
        check(State::$stored[$proof->getData('fileId')]['bytes'] === base64_decode($body['artifactBase64']), 'Stored proof bytes changed');
        $manifest = JatsPublicationImages::forProof(new StudioIntegrationPlugin(), 1, $proof->getId());
        check(State::$stored[$manifest['images'][0]['fileId']]['bytes'] === base64_decode($body['jatsImages'][0]['contentBase64']), 'Stored vector bytes changed');
        $before = unchangedState(); $retry = send($body);
        check($retry->data['unchanged'] && $retry->data['submissionFileId'] === $proof->getId() && $retry->data['jatsImageDigests'] === $receipt->data['jatsImageDigests'], 'Retry duplicated or failed confirmation');
        check(unchangedState() === $before && count(State::$deleted) === 2, 'Retry retained redundant staged files');
        State::$stored[$proof->getData('fileId')]['bytes'] .= 'tampered'; rejected($body, 'unchanged named proof with corrupted bytes');
    }
    State::reset(); $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC');
    check(send(input(false, '', $png, 'image/png'))->status === 200, 'PNG fallback transfer failed');
    foreach (['image-stage', 'native-validation', 'proof-add', 'chapter-loss', 'setting', 'proof-corrupt', 'image-corrupt', 'commit'] as $fault) {
        State::reset(); $body = input(true); State::$fail = $fault; rejected($body, $fault);
        check(State::$stored === [] && State::$settings === [], 'Rollback left private assets or settings: ' . $fault);
    }
    foreach (['digest', 'mime', 'missing', 'unsafe', 'foreign-set', 'unreferenced', 'bound-context', 'bound-installation', 'bound-workflow', 'missing-set', 'chapter-source'] as $fault) {
        State::reset(); $body = input(true);
        if ($fault === 'digest') $body['jatsImages'][0]['sha256'] = str_repeat('0', 64);
        elseif ($fault === 'mime') $body['jatsImages'][0]['mediaType'] = 'image/png';
        elseif ($fault === 'missing') unset($body['jatsImages']);
        elseif ($fault === 'missing-set') unset($body['jatsImageSet']);
        elseif ($fault === 'bound-context') $body['expectedContextId'] = 2;
        elseif ($fault === 'bound-installation') $body['expectedInstallationId'] = 'other';
        elseif ($fault === 'bound-workflow') $body['expectedWorkflowToken'] = str_repeat('f', 64);
        elseif ($fault === 'chapter-source') $body['expectedSourceChapterId'] = 99;
        else {
            $xml = base64_decode($body['artifactBase64']);
            if ($fault === 'foreign-set') $xml = str_replace($body['jatsImageSet'], str_repeat('b', 64), $xml);
            elseif ($fault === 'unreferenced') $xml = '<article dtd-version="1.4"/>';
            else { $unsafe = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="10" onload="alert(1)"/>'; $hash = hash('sha256', $unsafe); $xml = str_replace($body['jatsImages'][0]['sha256'], $hash, $xml); $body['jatsImages'][0]['sha256'] = $hash; $body['jatsImages'][0]['contentBase64'] = base64_encode($unsafe); }
            $body['artifactBase64'] = base64_encode($xml); $body['build'] = PublicationBuild::jats($xml, $body['manuscriptId']);
        }
        rejected($body, $fault); check(State::$nextFile === 0, 'Invalid input reached file staging: ' . $fault);
    }
    State::reset(); $body = input(); State::$editor = false; rejected($body, 'native editor denied', 403);
    State::reset(); $body = input(); State::$duringTransaction = static function () { State::$rows['publications'][13]->data['lastModified'] = 'changed-after-inspect'; }; rejected($body, 'workflow raced after staging', 409);
    State::reset(); $body = input(true); send($body); $existing = unchangedState();
    $different = input(true, $body['jatsImageSet'], '<svg xmlns="http://www.w3.org/2000/svg" width="5" height="5"><rect width="5" height="5"/></svg>');
    rejected([...$different, 'action' => 'validate'], 'image set validate conflict', 409);
    rejected($different, 'image set attach conflict rolls back proof and staged assets', 409);
    check($existing === unchangedState(), 'Image set conflict overwrote original assets');
    $manifestKey = JatsPublicationImages::setSetting($body['jatsImageSet'], 12); State::$settings[1][$manifestKey] = '{}'; rejected($body, 'retry corrupt stored manifest');
    check(JatsPublicationImages::setSetting(str_repeat('a', 64), 12) !== JatsPublicationImages::setSetting(str_repeat('a', 64), 99), 'Independent submission locks must not address the same image-set key');
    echo "OMP JATS actual receiver, read-only validation, private staging, retry and rollback: {$count} checks passed.\n";
}
