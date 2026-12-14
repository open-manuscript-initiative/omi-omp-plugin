<?php
declare(strict_types=1);

namespace PKP\plugins {
    class GenericPlugin {
        public function getName() { return 'studiointegrationplugin'; }
        public function getSetting($contextId, $name) { return \State::$cachedSettings[$contextId][$name] ?? \State::$settings[$contextId][$name] ?? null; }
        public function updateSetting($contextId, $name, $value, ...$rest) { \State::$settings[$contextId][$name] = $value; return true; }
        public function getEnabled($contextId = null) { return \State::$enabled; }
    }
}
namespace APP\handler { class Handler { public function __construct() {} } }
namespace APP\submission { class Submission { public const STATUS_PUBLISHED = 3; } }
namespace PKP\submission { class PKPSubmission { public const STATUS_PUBLISHED = 3; } }
namespace PKP\submissionFile { class SubmissionFile { public const SUBMISSION_FILE_PROOF = 10, SUBMISSION_FILE_DEPENDENT = 20; } }
namespace Symfony\Component\HttpKernel\Exception {
    class HttpException extends \RuntimeException {
        public function __construct(int $status) { parent::__construct('Hidden', $status); }
    }
}
namespace APP\core {
    class Application {
        public const ROUTE_PAGE = 1, ASSOC_TYPE_PUBLICATION_FORMAT = 2, ASSOC_TYPE_SUBMISSION_FILE = 3;
        public static function get() { return new self(); }
        public function getRequest() { return \State::$request; }
        public static function getRepresentationDAO() { return new \FormatDao(); }
    }
}
namespace APP\facades {
    class Repo {
        public static function submissionFile() { return new \Repository('files'); }
        public static function submission() { return new \Repository('submissions'); }
        public static function publication() { return new \Repository('publications'); }
    }
}
namespace PKP\db {
    class DAORegistry {
        public static function getDAO($name) {
            if ($name === 'PluginSettingsDAO') return new class {
                public function getPluginSettings($contextId, $pluginName) {
                    if ($pluginName !== 'studiointegrationplugin') throw new \LogicException('Wrong plugin settings scope');
                    \State::$freshReads++;
                    return \State::$settings[$contextId] ?? [];
                }
                public function deleteSetting($contextId, $pluginName, $key) {
                    if ($pluginName !== 'studiointegrationplugin') throw new \LogicException('Wrong plugin settings deletion scope');
                    unset(\State::$settings[$contextId][$key]);
                    return true;
                }
            };
            if ($name !== 'ChapterDAO') throw new \LogicException('Unexpected DAO ' . $name);
            return new class {
                public function getChapter($id, $publicationId = null) {
                    $chapter = \State::$rows['chapters'][$id] ?? null;
                    return $chapter && ($publicationId === null || (int)$chapter->getData('publicationId') === (int)$publicationId) ? $chapter : null;
                }
            };
        }
    }
}
namespace APP\plugins\generic\studioIntegration {
    function header(string $header, ...$args): void { \State::$headers[] = $header; }
}
namespace {
    use APP\core\Application;
    use APP\plugins\generic\studioIntegration\classes\Core\JatsPublicationImages;
    use APP\plugins\generic\studioIntegration\StudioIntegrationApiHandler;
    use APP\plugins\generic\studioIntegration\StudioIntegrationPlugin;
    use PKP\submissionFile\SubmissionFile;
    use Symfony\Component\HttpKernel\Exception\HttpException;

    require dirname(__DIR__) . '/StudioIntegrationPlugin.php';
    require dirname(__DIR__) . '/StudioIntegrationApiHandler.php';

    function abort(int $status, ...$unused): never { throw new HttpException($status); }
    function app() { return new class { public function get($service) { if ($service !== 'file') throw new LogicException('Unexpected service'); return new Store(); } }; }

    class Record {
        public function __construct(public array $data) {}
        public function getId() { return $this->data['id']; }
        public function getData($key, $locale = null) { $value = $this->data[$key] ?? null; return $locale && is_array($value) ? ($value[$locale] ?? null) : $value; }
        public function getBestId() { return (string)$this->getId(); }
        public function getLocalizedData($key) { $value = $this->getData($key); return is_array($value) ? reset($value) : $value; }
        public function getPath() { return 'sample'; }
        public function getIsApproved() { return $this->data['isApproved'] ?? false; }
        public function getIsAvailable() { return $this->data['isAvailable'] ?? false; }
        public function getPhysicalFormat() { return $this->data['physicalFormat'] ?? false; }
        public function getSourceChapterId() { return $this->data['sourceChapterId'] ?? null; }
        public function getDirectSalesPrice() { return $this->data['directSalesPrice'] ?? null; }
    }
    class Repository {
        public function __construct(private string $table) {}
        public function get($id, ...$scope) { return State::$rows[$this->table][$id] ?? null; }
        public function getSubmissionDir($contextId, $submissionId) { return 'presses/' . $contextId . '/monographs/' . $submissionId; }
        public function getCollector() {
            return new class(State::$rows[$this->table]) {
                public function __construct(private array $rows) {}
                private function match($key, $values) { $this->rows = array_filter($this->rows, fn($item) => in_array($item->getData($key), $values, true)); return $this; }
                public function filterBySubmissionIds($ids) { return $this->match('submissionId', $ids); }
                public function filterByFileStages($stages) { return $this->match('fileStage', $stages); }
                public function filterByAssoc($type, $ids) { return $this->match('assocType', [$type])->match('assocId', $ids); }
                public function getMany() { return $this->rows; }
            };
        }
    }
    class FormatDao {
        public function getById($id, ...$scope) { return State::$rows['formats'][$id] ?? null; }
        public function getByPublicationId($id, ...$scope) { return array_filter(State::$rows['formats'], fn($row) => (int)$row->getData('publicationId') === (int)$id); }
        public function getByBestId($id, $publicationId) { return $this->getById($id); }
    }
    class Store {
        public $fs;
        public function __construct() { $this->fs = $this; }
        public function get($id) { return isset(State::$stored[$id]) ? (object)State::$stored[$id] : null; }
        public function readStream($path) {
            State::$reads++;
            State::$readPaths[] = $path;
            foreach (State::$stored as $file) {
                if ($file['path'] !== $path) continue;
                $stream = fopen('php://temp', 'w+b');
                fwrite($stream, $file['bytes']);
                rewind($stream);
                return $stream;
            }
            throw new RuntimeException('Missing file');
        }
        public function fileSize($path) { foreach (State::$stored as $file) if ($file['path'] === $path) return $file['size'] ?? strlen($file['bytes']); throw new RuntimeException('Missing file'); }
        public function delete($id) { State::$deleted[] = $id; unset(State::$stored[$id]); }
    }
    class Request {
        public function getContext() { return State::$context; }
        public function getPress() { return State::$context; }
        public function getUser() { return State::$user; }
        public function getUserVar($name) { return State::$query[$name] ?? null; }
        public function getDispatcher() { return $this; }
        public function url($request, $route, $press, $page, $operation, $path, $query = []) {
            return 'https://press.example/index.php/' . implode('/', [$press, $page, $operation, ...$path]) . ($query ? '?' . http_build_query($query) : '');
        }
        public function redirect($context, $page, $operation, $path, $query = []) { State::$redirect = [$page, $operation, $path, $query]; return State::$redirect; }
    }
    class State {
        public static array $rows = [], $stored = [], $headers = [], $settings = [], $cachedSettings = [], $query = [], $deleted = [], $readPaths = [];
        public static $request, $context, $user, $submission, $format, $proof, $redirect;
        public static int $reads = 0, $freshReads = 0;
        public static bool $enabled = true;
        public static string $svg, $digest, $proofKey;

        public static function reset(?string $bytes = null, string $mediaType = 'image/svg+xml', int $chapterId = 9): void {
            self::$request = new Request();
            self::$context = new Record(['id' => 1]);
            self::$user = null;
            self::$headers = self::$settings = self::$cachedSettings = self::$deleted = self::$readPaths = [];
            self::$reads = self::$freshReads = 0;
            self::$enabled = true;
            self::$redirect = null;
            self::$svg = $bytes ?? '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="20"><path d="M0 0C5 0 35 20 40 20" fill="none" stroke="black"/></svg>';
            self::$digest = hash('sha256', self::$svg);
            self::$proofKey = str_repeat('a', 64);
            self::$query = ['omiJatsImageSet' => self::$proofKey, 'omiJatsImage' => self::$digest];
            self::$submission = new Record(['id' => 12, 'contextId' => 1, 'locale' => 'hu', 'status' => 3, 'currentPublicationId' => 13]);
            self::$format = new Record(['id' => 5, 'publicationId' => 13, 'isApproved' => true, 'isAvailable' => true, 'physicalFormat' => false, 'urlRemote' => null, 'urlPath' => 'omi-jats-' . str_repeat('b', 40)]);
            $template = JatsPublicationImages::urlTemplate(self::$request, self::$context, 12, 13, $chapterId, $chapterId ? 5 : 0, self::$proofKey);
            $url = str_replace('OMI_IMAGE_SHA256', self::$digest, $template);
            $xml = '<article xmlns:xlink="http://www.w3.org/1999/xlink"><body><fig><graphic mimetype="image" mime-subtype="' . substr($mediaType, 6) . '" xlink:href="' . htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '"/></fig></body></article>';
            self::$proof = new Record(['id' => 30, 'submissionId' => 12, 'fileId' => 1, 'fileStage' => SubmissionFile::SUBMISSION_FILE_PROOF,
                'assocType' => Application::ASSOC_TYPE_PUBLICATION_FORMAT, 'assocId' => 5, 'chapterId' => $chapterId ?: null,
                'viewable' => true, 'directSalesPrice' => '0',
                'name' => ['hu' => ($chapterId ? 'omi-chapter-' . $chapterId . '-' : 'omi-') . 'jats-' . hash('sha256', $xml) . '.xml']]);
            self::$rows = [
                'submissions' => [12 => self::$submission],
                'publications' => [13 => new Record(['id' => 13, 'submissionId' => 12, 'status' => 3])],
                'formats' => [5 => self::$format],
                'chapters' => [9 => new Record(['id' => 9, 'publicationId' => 13, 'sourceChapterId' => 7])],
                'files' => [30 => self::$proof],
            ];
            $extension = $mediaType === 'image/svg+xml' ? 'svg' : 'png';
            self::$stored = [
                1 => ['path' => 'presses/1/monographs/12/proof/proof.xml', 'bytes' => $xml, 'mimetype' => 'application/xml'],
                2 => ['path' => 'presses/1/monographs/12/omi-jats-assets/' . self::$proofKey . '/' . str_repeat('c', 32) . '.' . $extension,
                    'bytes' => self::$svg, 'mimetype' => $mediaType],
            ];
            self::$settings[1] = [
                JatsPublicationImages::manifestSetting(30) => self::$proofKey,
                JatsPublicationImages::setSetting(self::$proofKey, 12) => json_encode([
                    'protocol' => 'omi-omp-jats-images/1', 'imageSet' => self::$proofKey,
                    'contextId' => 1, 'submissionId' => 12, 'publicationId' => 13, 'publicationFormatId' => 5,
                    'chapterId' => $chapterId, 'routeFormatId' => $chapterId ? 5 : 0, 'proofId' => 30,
                    'proofSha256' => hash('sha256', $xml), 'locale' => 'hu', 'template' => $template,
                    'images' => [['sha256' => self::$digest, 'mediaType' => $mediaType, 'byteLength' => strlen(self::$svg), 'fileId' => 2]],
                ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ];
        }

        public static function manifest(): array {
            return json_decode(self::$settings[1][JatsPublicationImages::setSetting(self::$proofKey, 12)], true, 16, JSON_THROW_ON_ERROR);
        }

        public static function changeManifest(callable $change): void {
            $manifest = self::manifest();
            $change($manifest);
            self::$settings[1][JatsPublicationImages::setSetting(self::$proofKey, 12)] = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        public static function replaceXml(string $xml): void {
            self::$stored[1]['bytes'] = $xml;
            $chapterId = (int)self::$proof->getData('chapterId');
            self::$proof->data['name']['hu'] = ($chapterId ? 'omi-chapter-' . $chapterId . '-' : 'omi-') . 'jats-' . hash('sha256', $xml) . '.xml';
            self::changeManifest(function (&$manifest) use ($xml) { $manifest['proofSha256'] = hash('sha256', $xml); });
        }
    }

    $plugin = new StudioIntegrationPlugin();
    $handler = new StudioIntegrationApiHandler($plugin);
    $count = 0;
    $download = fn() => $plugin->downloadJatsImage('CatalogBookHandler::download', [null, State::$submission, State::$format, State::$proof, true]);
    $route = fn(?array $args = null) => $handler->jatsImage($args ?? ['12', '13', '9', '5', State::$proofKey, State::$digest], State::$request);
    $missing = function (string $name, callable $action) use (&$count): void {
        State::$headers = [];
        $caught = null;
        ob_start();
        try { $action(); } catch (\Throwable $error) { $caught = $error; }
        $output = ob_get_clean();
        if (!$caught instanceof HttpException || $caught->getCode() !== 404) {
            throw new LogicException('Expected hidden 404 for ' . $name, 0, $caught);
        }
        $unexpectedHeaders = array_diff(State::$headers, ['Cache-Control: private, no-store', 'Referrer-Policy: no-referrer']);
        if ($output !== '' || $unexpectedHeaders) throw new LogicException('Rejected download emitted content or unsafe headers: ' . $name);
        $count++;
    };

    State::reset();
    ob_start();
    $handled = $download();
    $output = ob_get_clean();
    if (!$handled || $output !== State::$svg) throw new LogicException('OMP SVG download did not preserve original bytes');
    foreach ([
        'Content-Type: image/svg+xml; charset=UTF-8', 'Content-Length: ' . strlen(State::$svg),
        'Content-Disposition: inline; filename="omi-' . State::$digest . '.svg"',
        "Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'",
        'X-Content-Type-Options: nosniff', 'Cache-Control: private, no-store, max-age=0', 'Referrer-Policy: no-referrer',
    ] as $header) {
        if (!in_array($header, State::$headers, true)) throw new LogicException('Missing OMP image response protection: ' . $header);
    }
    if (!State::$freshReads) throw new LogicException('Image manifest was served from cached settings');
    $count++;

    foreach ([
        'wrong-press' => fn() => State::$context->data['id'] = 2,
        'wrong-submission-press' => fn() => State::$submission->data['contextId'] = 2,
        'wrong-submission' => fn() => State::$submission->data['id'] = 99,
        'wrong-publication-owner' => fn() => State::$rows['publications'][13]->data['submissionId'] = 99,
        'unpublished' => fn() => State::$rows['publications'][13]->data['status'] = 1,
        'wrong-format-publication' => fn() => State::$format->data['publicationId'] = 99,
        'wrong-format' => fn() => State::$format->data['id'] = 99,
        'unapproved-format' => fn() => State::$format->data['isApproved'] = false,
        'unavailable-format' => fn() => State::$format->data['isAvailable'] = false,
        'physical-format' => fn() => State::$format->data['physicalFormat'] = true,
        'remote-format' => fn() => State::$format->data['urlRemote'] = 'https://other.example/book',
        'hidden-proof' => fn() => State::$proof->data['viewable'] = false,
        'wrong-proof-id' => fn() => State::$proof->data['id'] = 99,
        'wrong-proof-owner' => fn() => State::$proof->data['submissionId'] = 99,
        'dependent-file-shortcut' => fn() => State::$proof->data['assocType'] = Application::ASSOC_TYPE_SUBMISSION_FILE,
        'wrong-proof-format' => fn() => State::$proof->data['assocId'] = 99,
        'wrong-proof-stage' => fn() => State::$proof->data['fileStage'] = SubmissionFile::SUBMISSION_FILE_DEPENDENT,
        'wrong-chapter' => fn() => State::$proof->data['chapterId'] = 99,
        'foreign-chapter-publication' => fn() => State::$rows['chapters'][9]->data['publicationId'] = 99,
        'renamed-managed-proof' => fn() => State::$proof->data['name']['hu'] = 'renamed.xml',
        'tampered-proof-bytes' => fn() => State::$stored[1]['bytes'] .= ' ',
        'oversized-proof' => fn() => State::$stored[1]['size'] = 134217728,
        'tampered-image-bytes' => fn() => State::$stored[2]['bytes'] = '<svg/>',
        'oversized-svg' => fn() => State::$stored[2]['size'] = 4194305,
        'size-change-after-check' => function () { State::$stored[2]['size'] = strlen(State::$svg); State::$stored[2]['bytes'] .= ' '; },
        'wrong-image-extension' => fn() => State::$stored[2]['path'] = substr(State::$stored[2]['path'], 0, -3) . 'png',
        'foreign-private-submission' => fn() => State::$stored[2]['path'] = str_replace('/monographs/12/', '/monographs/99/', State::$stored[2]['path']),
        'foreign-private-set' => fn() => State::$stored[2]['path'] = str_replace(State::$proofKey, str_repeat('d', 64), State::$stored[2]['path']),
        'missing-private-file' => function () { unset(State::$stored[2]); },
        'missing-proof-file' => function () { unset(State::$stored[1]); },
        'missing-manifest' => function () { unset(State::$settings[1][JatsPublicationImages::setSetting(State::$proofKey, 12)]); },
        'missing-proof-pointer' => function () { unset(State::$settings[1][JatsPublicationImages::manifestSetting(30)]); },
        'malformed-manifest' => fn() => State::$settings[1][JatsPublicationImages::setSetting(State::$proofKey, 12)] = '{',
        'malformed-proof-pointer' => fn() => State::$settings[1][JatsPublicationImages::manifestSetting(30)] = ['invalid'],
        'unreferenced-image' => fn() => State::replaceXml('<article/>'),
        'foreign-image-reference' => fn() => State::replaceXml(str_replace('/12/13/9/5/', '/12/99/9/5/', State::$stored[1]['bytes'])),
        'malformed-jats' => fn() => State::replaceXml('<article>'),
        'entity-declaration' => fn() => State::replaceXml('<!DOCTYPE article [<!ENTITY x "unsafe">]>' . State::$stored[1]['bytes']),
        'missing-digest-selector' => function () { unset(State::$query['omiJatsImage']); },
        'missing-set-selector' => function () { unset(State::$query['omiJatsImageSet']); },
        'array-digest-selector' => fn() => State::$query['omiJatsImage'] = [State::$digest],
        'array-set-selector' => fn() => State::$query['omiJatsImageSet'] = [State::$proofKey],
        'uppercase-set-selector' => fn() => State::$query['omiJatsImageSet'] = strtoupper(State::$proofKey),
        'uppercase-digest-selector' => fn() => State::$query['omiJatsImage'] = strtoupper(State::$digest),
        'unbound-set-selector' => fn() => State::$query['omiJatsImageSet'] = str_repeat('d', 64),
        'unbound-digest-selector' => fn() => State::$query['omiJatsImage'] = str_repeat('d', 64),
    ] as $name => $change) {
        State::reset();
        $change();
        $missing($name, $download);
        if ($name === 'oversized-svg' && in_array(State::$stored[2]['path'], State::$readPaths, true)) throw new LogicException('Oversized SVG read before bounding');
        if ($name === 'oversized-proof' && State::$reads !== 0) throw new LogicException('Oversized JATS proof read before bounding');
    }

    foreach ([
        'manifest-protocol' => fn(&$m) => $m['protocol'] = 'unknown',
        'manifest-press' => fn(&$m) => $m['contextId'] = 99,
        'manifest-submission' => fn(&$m) => $m['submissionId'] = 99,
        'manifest-publication' => fn(&$m) => $m['publicationId'] = 99,
        'manifest-proof' => fn(&$m) => $m['proofId'] = 99,
        'manifest-format' => fn(&$m) => $m['publicationFormatId'] = 99,
        'manifest-chapter' => fn(&$m) => $m['chapterId'] = 99,
        'manifest-route-format' => fn(&$m) => $m['routeFormatId'] = 99,
        'manifest-template' => fn(&$m) => $m['template'] = str_replace('press.example', 'other.example', $m['template']),
        'manifest-locale' => fn(&$m) => $m['locale'] = 'de',
        'manifest-image-length' => fn(&$m) => $m['images'][0]['byteLength'] = 1,
        'manifest-duplicate-image' => function (&$m) { $m['images'][] = $m['images'][0]; },
    ] as $name => $change) {
        State::reset();
        State::changeManifest($change);
        $missing($name, $download);
    }

    State::reset('<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" onload="alert(1)"/>');
    $missing('unsafe-svg-with-correct-digest', $download);
    State::reset();
    State::$cachedSettings = State::$settings;
    unset(State::$settings[1][JatsPublicationImages::setSetting(State::$proofKey, 12)]);
    $missing('stale-cached-manifest', $download);
    State::reset();
    State::$cachedSettings[1][JatsPublicationImages::setSetting(State::$proofKey, 12)] = '{}';
    ob_start(); $handled = $download(); $output = ob_get_clean();
    if (!$handled || $output !== State::$svg) throw new LogicException('Fresh native settings were replaced by cached manifest');
    $count++;

    State::reset();
    State::$query = [];
    if ($download() || State::$reads || State::$headers) throw new LogicException('Unrelated parent-proof download intercepted');
    $count++;
    State::reset(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC'), 'image/png');
    ob_start(); $handled = $download(); $output = ob_get_clean();
    if (!$handled || $output !== State::$svg || !in_array('Content-Type: image/png', State::$headers, true)) throw new LogicException('PNG compatibility snapshot changed');
    $count++;
    State::reset(null, 'image/svg+xml', 0);
    ob_start(); $handled = $download(); $output = ob_get_clean();
    if (!$handled || $output !== State::$svg) throw new LogicException('Standalone publication SVG download failed');
    $count++;
    State::reset(null, 'image/svg+xml', 0);
    State::$format->data['urlPath'] = 'manual-format';
    $missing('unmanaged-standalone-format', $download);

    // The resolver only redirects to the normal parent-proof URL. It never
    // sends private bytes before OMP applies payment and reader authorization.
    State::reset();
    $redirect = $route();
    if ($redirect !== ['catalog', 'download', ['12', 'version', '13', '5', '30'],
        ['omiJatsImageSet' => State::$proofKey, 'omiJatsImage' => State::$digest, 'inline' => true]] || State::$reads) {
        throw new LogicException('OMP image resolver bypassed parent-proof authorization');
    }
    $count++;
    foreach ([
        ['99', '13', '9', '5'], ['12', '99', '9', '5'], ['12', '13', '99', '5'], ['12', '13', '9', '99'],
        ['-1', '13', '9', '5'], ['12', '13', '9', []],
    ] as $ids) {
        State::reset();
        $missing('resolver-scope-' . json_encode($ids), fn() => $route([...$ids, State::$proofKey, State::$digest]));
        if (State::$reads) throw new LogicException('Rejected resolver read private bytes');
    }
    State::reset();
    $missing('resolver-extra-argument', fn() => $route(['12', '13', '9', '5', State::$proofKey, State::$digest, 'extra']));
    State::reset();
    $missing('resolver-invalid-set', fn() => $route(['12', '13', '9', '5', strtoupper(State::$proofKey), State::$digest]));
    State::reset();
    State::$context->data['id'] = 99;
    $missing('resolver-other-press', $route);
    State::reset();
    State::$proof->data['name']['hu'] = 'renamed.xml';
    $missing('resolver-renamed-proof', $route);

    State::reset();
    $oldKey = State::$proofKey;
    $newKey = str_repeat('d', 64);
    $newXml = str_replace($oldKey, $newKey, State::$stored[1]['bytes']);
    $newProof = new Record([...State::$proof->data, 'id' => 40, 'fileId' => 3,
        'name' => ['hu' => 'omi-chapter-9-jats-' . hash('sha256', $newXml) . '.xml']]);
    State::$rows['files'][40] = $newProof;
    $newManifest = [...State::manifest(), 'imageSet' => $newKey, 'proofId' => 40, 'proofSha256' => hash('sha256', $newXml),
        'template' => str_replace($oldKey, $newKey, State::manifest()['template']),
        'images' => [['sha256' => State::$digest, 'mediaType' => 'image/svg+xml', 'byteLength' => strlen(State::$svg), 'fileId' => 4]]];
    State::$stored[3] = ['path' => 'presses/1/monographs/12/proof/second.xml', 'bytes' => $newXml];
    State::$stored[4] = [...State::$stored[2], 'path' => str_replace($oldKey, $newKey, State::$stored[2]['path'])];
    State::$settings[1][JatsPublicationImages::manifestSetting(40)] = $newKey;
    State::$settings[1][JatsPublicationImages::setSetting($newKey, 12)] = json_encode($newManifest, JSON_THROW_ON_ERROR);
    $oldRedirect = $route();
    $newRedirect = $route(['12', '13', '9', '5', $newKey, State::$digest]);
    if ($oldRedirect[2][4] !== '30' || $newRedirect[2][4] !== '40' || State::$reads) throw new LogicException('Shared image digest selected the wrong proof version');
    $count++;
    State::$query['omiJatsImageSet'] = $newKey;
    $missing('other-proof-image-set', $download);
    if (JatsPublicationImages::setSetting($newKey, 12) === JatsPublicationImages::setSetting($newKey, 99)) throw new LogicException('Image set identity is not submission-scoped');
    $count++;

    State::reset();
    $filename = 'image.svg';
    $missing('direct-private-file-download', fn() => $plugin->blockPrivateJatsImageDownload('File::download', [(object)State::$stored[2], $filename, true]));
    State::reset();
    if ($plugin->blockPrivateJatsImageDownload('File::download', [(object)State::$stored[1], 'proof.xml', true])) throw new LogicException('Ordinary FileService download intercepted');
    $count++;

    State::reset();
    $plugin->deleteJatsImages('SubmissionFile::delete::before', [State::$proof]);
    if (State::$deleted !== [2] || isset(State::$stored[2]) || !isset(State::$stored[1]) || State::$settings[1]) throw new LogicException('Parent-proof cleanup left private assets or removed the proof');
    $count++;
    State::reset();
    $clone = new Record([...State::$proof->data, 'id' => 40]);
    State::$rows['files'][40] = $clone;
    $plugin->deleteJatsImages('SubmissionFile::delete::before', [$clone]);
    if (State::$deleted || !isset(State::$stored[2])) throw new LogicException('Native cloned proof deleted source images');
    $count++;
    foreach (['foreign-set', 'foreign-submission', 'foreign-press'] as $name) {
        State::reset();
        $path = State::$stored[2]['path'];
        if ($name === 'foreign-set') $path = str_replace(State::$proofKey, str_repeat('d', 64), $path);
        if ($name === 'foreign-submission') $path = str_replace('/monographs/12/', '/monographs/99/', $path);
        if ($name === 'foreign-press') $path = str_replace('/presses/1/', '/presses/99/', '/' . $path);
        State::$stored[3] = ['path' => ltrim($path, '/'), 'bytes' => State::$svg];
        State::changeManifest(function (&$m) { $m['images'][] = ['sha256' => str_repeat('f', 64), 'mediaType' => 'image/svg+xml', 'byteLength' => strlen(State::$svg), 'fileId' => 3]; });
        $caught = null;
        try { $plugin->deleteJatsImages('SubmissionFile::delete::before', [State::$proof]); } catch (\Throwable $error) { $caught = $error; }
        if (!$caught || State::$deleted || !isset(State::$stored[2], State::$stored[3]) || !State::$settings[1]) throw new LogicException('Cleanup deleted another owner before rejecting ' . $name);
        $count++;
    }
    echo "OMP JATS parent authorization, private assets, proof identity and cleanup: {$count} checks passed.\n";
}
