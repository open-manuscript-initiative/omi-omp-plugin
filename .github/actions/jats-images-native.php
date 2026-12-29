<?php
// Runs only in the installed, disposable OMP CI application. This fixture uses
// real native repositories/DAOs/Flysystem and directly invokes the post-access
// hook. It does not simulate or claim an end-to-end catalog purchase session.
use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\studioIntegration\classes\Core\JatsPublicationImages;
use APP\plugins\generic\studioIntegration\StudioIntegrationApiController;
use APP\plugins\generic\studioIntegration\StudioIntegrationApiHandler;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use PKP\config\Config;
use PKP\core\Registry;
use PKP\db\DAORegistry;
use PKP\security\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

if (PHP_SAPI !== 'cli' || !getenv('PKP_EXPECTED_VERSION') || !Config::getVar('general', 'installed') ||
    Config::getVar('database', 'name') !== 'omp-ci' || Config::getVar('database', 'username') !== 'omp-ci' ||
    Config::getVar('database', 'host') !== 'localhost' || !function_exists('posix_geteuid') || posix_geteuid() === 0) {
    throw new RuntimeException('Native image tests require the installed, unprivileged disposable omp-ci fixture.');
}
require_once $plugin->getPluginPath() . '/tests/support/PublicationBuild.php';
$pressId = DB::table('presses')->insertGetId(['path' => 'images-' . bin2hex(random_bytes(5)), 'primary_locale' => 'en', 'enabled' => 1], 'press_id');
$press = Application::getContextDAO()->getById($pressId);
$press->setData('supportedSubmissionLocales', ['en']);
$press->setData('supportedSubmissionMetadataLocales', ['en']);
$request = Application::get()->getRequest();
$request->getRouter()->_context = $press;
$adminId = DB::table('users')->where('username', 'omi_ci_admin')->value('user_id');
if (!$adminId) throw new RuntimeException('Missing native CI editor');
$group = DB::table('user_groups')->insertGetId(['context_id' => $pressId, 'role_id' => Role::ROLE_ID_MANAGER], 'user_group_id');
DB::table('user_user_groups')->insert(['user_id' => $adminId, 'user_group_id' => $group, 'date_start' => '2020-01-01']);
$fixtureAdmin = Repo::user()->get($adminId);
Registry::set('user', $fixtureAdmin);
$plugin->updateSetting($pressId, 'enabled', true, 'bool');
$plugin->updateSetting($pressId, 'installationId', 'native-images', 'string');
// Registration is repeated for this explicitly enabled fixture context so the
// low-level File::download and native proof-deletion hooks are exercised too.
$plugin->register('generic', $plugin->getPluginPath(), $pressId);
$genreId = DB::table('genres')->insertGetId(['context_id' => $pressId, 'seq' => 1], 'genre_id');
$controller = new StudioIntegrationApiController($plugin);
$send = static function (array $body) use ($controller): array {
    $response = $controller->publicationArtifact(\Illuminate\Http\Request::create('/publicationArtifact', 'POST', $body));
    $result = $response->getData(true);
    if ($response->getStatusCode() !== 200) throw new RuntimeException('Native JATS request failed: ' . json_encode($result));
    return $result;
};
$target = static function (bool $chapter) use ($pressId): array {
    $sid = DB::table('submissions')->insertGetId(['context_id' => $pressId, 'stage_id' => WORKFLOW_STAGE_ID_PRODUCTION, 'locale' => 'en', 'status' => Submission::STATUS_QUEUED], 'submission_id');
    $pid = DB::table('publications')->insertGetId(['submission_id' => $sid, 'version' => 1, 'status' => Submission::STATUS_QUEUED], 'publication_id');
    DB::table('submissions')->where('submission_id', $sid)->update(['current_publication_id' => $pid]);
    $scope = ['submissionId' => $sid, 'publicationId' => $pid, 'manuscriptId' => 'study-' . $sid,
        'expectedInstallationId' => 'native-images', 'expectedContextId' => $pressId, 'jatsImageSet' => bin2hex(random_bytes(32))];
    if ($chapter) {
        $dao = DAORegistry::getDAO('ChapterDAO');
        $entry = $dao->newDataObject();
        $entry->setData('publicationId', $pid);
        $entry->setSequence(1);
        $entry->setTitle('Vector chapter', 'en');
        $chapterId = $dao->insertChapter($entry);
        // Native OMP exposes an original chapter's own ID as sourceChapterId.
        $sourceId = $dao->getChapter($chapterId, $pid)->getSourceChapterId();
        $formatDao = Application::getRepresentationDAO();
        $format = $formatDao->newDataObject();
        $format->setData('publicationId', $pid);
        $format->setData('name', 'Chapter JATS', 'en');
        $format->setData('urlPath', 'chapter-jats');
        $format->setEntryKey('DA');
        $format->setSequence(1);
        $format->setPhysicalFormat(false);
        $format->setIsApproved(false);
        $format->setIsAvailable(false);
        $formatDao->insertObject($format);
        $scope += ['chapterId' => $chapterId, 'expectedSourceChapterId' => $sourceId ? (int)$sourceId : null, 'chapterPublicationFormatId' => (int)$format->getId()];
    }
    return $scope;
};
$prepare = static function (array $scope, string $bytes, string $mime) use ($send, $genreId): array {
    $inspection = $send(['action' => 'inspect', ...$scope]);
    if (($inspection['jatsImages']['imageSet'] ?? null) !== $scope['jatsImageSet'] ||
        ($inspection['jatsImages']['imageTransfer'] ?? null) !== JatsPublicationImages::capability()) throw new RuntimeException('Native SVG capability/nonce was not advertised');
    $digest = hash('sha256', $bytes);
    $url = str_replace('OMI_IMAGE_SHA256', $digest, $inspection['jatsImages']['imageUrlTemplate']);
    $xml = '<article dtd-version="1.4" xml:lang="en" xmlns:xlink="http://www.w3.org/1999/xlink"><front><article-meta><title-group><article-title>Illustration</article-title></title-group></article-meta></front>'
        . '<body><fig><alt-text>Native figure</alt-text><graphic mimetype="image" mime-subtype="' . substr($mime, 6) . '" xlink:href="' . htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '"/></fig></body></article>';
    return [...$scope, 'action' => 'transfer', 'confirmed' => true, 'locale' => 'en', 'genreId' => $genreId, 'format' => 'jats',
        'mediaType' => 'application/xml', 'fileName' => 'study.xml', 'artifactBase64' => base64_encode($xml),
        'build' => PublicationBuild::jats($xml, $scope['manuscriptId']), 'expectedWorkflowToken' => $inspection['workflowToken'],
        'jatsImages' => [['fileName' => $mime === 'image/svg+xml' ? 'figure.svg' : 'figure.png', 'contentBase64' => base64_encode($bytes), 'sha256' => $digest, 'mediaType' => $mime]]];
};
$counts = static fn (): array => [DB::table('files')->count(), DB::table('submission_files')->count(), DB::table('publication_formats')->count(), DB::table('plugin_settings')->count()];
$denied = static function (callable $call, string $label): void {
    try { $call(); } catch (HttpException $error) { if ($error->getStatusCode() === 404) return; throw $error; }
    throw new RuntimeException('Native image request was not hidden: ' . $label);
};
$svgCorpus = json_decode(file_get_contents($plugin->getPluginPath() . '/tests/fixtures/omi-svg-static-v1.json'), true, 64, JSON_THROW_ON_ERROR);
$svg = $svgCorpus['cases'][1]['svg'];
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC');
foreach ([[false, $svg, 'image/svg+xml'], [true, $png, 'image/png']] as [$chapter, $bytes, $mime]) {
    $scope = $target($chapter);
    $body = $prepare($scope, $bytes, $mime);
    $before = $counts();
    $validation = $send([...$body, 'action' => 'validate']);
    if ($counts() !== $before || ($validation['jatsImageSet'] ?? null) !== $scope['jatsImageSet'] ||
        ($validation['jatsImageDigests'] ?? null) !== array_column($body['jatsImages'], 'sha256')) throw new RuntimeException('Native validation wrote data or returned the wrong digest receipt');
    $receipt = $send($body);
    if ($receipt['jatsImageSet'] !== $scope['jatsImageSet'] || $receipt['jatsImageDigests'] !== array_column($body['jatsImages'], 'sha256')) throw new RuntimeException('Native image transfer receipt differs');
    $proof = Repo::submissionFile()->get($receipt['submissionFileId']);
    $manifest = JatsPublicationImages::forProof($plugin, $pressId, (int)$proof->getId());
    if (!$manifest || $manifest['proofSha256'] !== hash('sha256', base64_decode($body['artifactBase64'])) || $manifest['chapterId'] !== (int)($scope['chapterId'] ?? 0)) throw new RuntimeException('Native proof or chapter manifest differs');
    $image = $manifest['images'][0];
    if (DB::table('submission_files')->where('file_id', $image['fileId'])->exists()) throw new RuntimeException('An image must never create a native dependent SubmissionFile');
    if (JatsPublicationImages::readStored($manifest, $image)['bytes'] !== $bytes) throw new RuntimeException('Native private image readback differs');
    $after = $counts(); $retry = $send($body);
    if (!$retry['unchanged'] || $retry['submissionFileId'] !== $receipt['submissionFileId'] || $counts() !== $after) throw new RuntimeException('Native retry duplicated a proof or retained staged files');
    $store = app()->get('file');
    $proofPath = $store->get($proof->getData('fileId'))->path;
    $proofXml = $store->fs->read($proofPath);
    try {
        $store->fs->write($proofPath, $proofXml . 'corruption');
        $denied(static fn () => $send($body), 'retry of a same-named corrupted proof');
        if ($counts() !== $after) throw new RuntimeException('Failed native retry retained staged assets');
    } finally { $store->fs->write($proofPath, $proofXml); }
    $denied(static fn () => $store->download($image['fileId'], 'figure.svg'), 'low-level FileService image download');
    $reader = new class($request) {
        public function __construct(private $request) {}
        public function getContext() { return $this->request->getContext(); }
        public function redirect($context, $page, $operation, $path, $query) { return [$page, $operation, $path, $query]; }
    };
    $redirect = (new StudioIntegrationApiHandler($plugin))->jatsImage([(string)$scope['submissionId'], (string)$scope['publicationId'], (string)($scope['chapterId'] ?? 0), (string)($scope['chapterPublicationFormatId'] ?? 0), $scope['jatsImageSet'], $image['sha256']], $reader);
    if ($redirect[0] !== 'catalog' || $redirect[1] !== 'download' || (string)end($redirect[2]) !== (string)$proof->getBestId() || $redirect[3]['omiJatsImageSet'] !== $scope['jatsImageSet']) throw new RuntimeException('Native wrapper did not choose the exact parent proof');
    $format = Application::getRepresentationDAO()->getById($receipt['publicationFormatId']);
    $submission = Repo::submission()->get($scope['submissionId']);
    $vars =& $request->getUserVars();
    $vars['omiJatsImageSet'] = $scope['jatsImageSet']; $vars['omiJatsImage'] = $image['sha256'];
    $invoke = static fn () => $plugin->downloadJatsImage('CatalogBookHandler::download', [null, $submission, $format, $proof, true]);
    $denied($invoke, 'unpublished, nonviewable proof');
    // Fixture-only publication state enables the post-native-access hook. No
    // HTTP payment/registration authorization is claimed by this direct call.
    DB::table('publications')->where('publication_id', $scope['publicationId'])->update(['status' => Submission::STATUS_PUBLISHED]);
    $format->setIsApproved(true); $format->setIsAvailable(true);
    Application::getRepresentationDAO()->updateObject($format);
    Repo::submissionFile()->edit($proof, ['viewable' => true]);
    $proof = Repo::submissionFile()->get((int)$proof->getId());
    ob_start();
    try { $handled = $plugin->downloadJatsImage('CatalogBookHandler::download', [null, $submission, $format, $proof, true]); $served = ob_get_contents(); }
    finally { ob_end_clean(); }
    if (!$handled || $served !== $bytes) throw new RuntimeException('Native post-authorization hook changed the exact image bytes');
    unset($vars['omiJatsImageSet'], $vars['omiJatsImage']);
    Repo::submissionFile()->delete($proof);
    if ($store->get($image['fileId']) || JatsPublicationImages::manifest($plugin, $pressId, $scope['jatsImageSet'], $scope['submissionId']) !== null) throw new RuntimeException('Native proof deletion retained its private image/manifest');
}
echo "Native OMP JATS SVG/PNG private storage, chapter association, no-write validation, retry, proof corruption, parent routing, raw-file denial, byte-snapshot hook and deletion passed.\n";
