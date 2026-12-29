<?php
namespace APP\plugins\generic\studioIntegration;

use APP\core\Application;
use APP\facades\Repo;
use APP\submission\Submission;
use APP\plugins\generic\studioIntegration\classes\Core\LaunchToken;
use APP\plugins\generic\studioIntegration\classes\StudioIntegrationSettingsForm;
use PKP\core\APIRouter;
use PKP\core\JSONMessage;
use PKP\core\PKPApplication;
use PKP\db\DAORegistry;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\security\Role;
use PKP\submission\reviewAssignment\ReviewAssignment;

if (is_readable(__DIR__ . '/bootstrap.php')) {
    require_once __DIR__ . '/bootstrap.php';
}

class StudioIntegrationPlugin extends GenericPlugin
{
    private bool $assetsInjected = false;

    private static function readableFile(string $relative): bool
    {
        $path = __DIR__ . '/' . $relative;
        clearstatcache(true, $path);
        return is_file($path) && is_readable($path) && filesize($path) > 0;
    }

    public function getInstallationError(): ?array
    {
        try {
            if (!self::readableFile('PackageIntegrity.php')) {
                throw new \RuntimeException('Missing, empty or unreadable OMP PackageIntegrity.php');
            }
            require_once __DIR__ . '/PackageIntegrity.php';
            PackageIntegrity::assertComplete(__DIR__);
            return null;
        } catch (\Throwable $error) {
            error_log('OMI OMP installation: ' . $error->getMessage());
        }
        return [
            'code' => 'PLUGIN_INSTALLATION_INCOMPLETE',
            'message' => 'The OMP integration plugin installation is incomplete or unreadable. Ask the OMP administrator to check permissions and reinstall the complete release package.',
        ];
    }

    private function installationErrorHtml(): string
    {
        $message = htmlspecialchars(__('plugins.generic.studioIntegration.settings.installationIncomplete'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<div class="pkp_notification" role="alert"><p>' . $message
            . '</p><p><code>PLUGIN_INSTALLATION_INCOMPLETE</code></p></div>';
    }

    public function register($category, $path, $mainContextId = null)
    {
        $success = parent::register($category, $path, $mainContextId);
        if ($success && $this->getEnabled($mainContextId)) {
            Hook::add('TemplateManager::display', $this->displayTemplateHook(...));
            Hook::add('LoadHandler', $this->loadApiHandler(...));
            Hook::add('APIHandler::endpoints::plugin', $this->registerApiController(...));
            Hook::add('CatalogBookHandler::download', $this->downloadJatsImage(...));
            Hook::add('File::download', $this->blockPrivateJatsImageDownload(...));
            Hook::add('SubmissionFile::delete::before', $this->deleteJatsImages(...));
        }
        return $success;
    }

    /** Called only after OMP's normal parent-proof price, purchase and registration checks. */
    public function downloadJatsImage(string $hook, array $args): bool
    {
        $request = Application::get()->getRequest();
        $digest = $request->getUserVar('omiJatsImage');
        $imageSet = $request->getUserVar('omiJatsImageSet');
        if ($digest === null && $imageSet === null) return false;
        if (!is_string($digest) || !is_string($imageSet)) throw new \Symfony\Component\HttpKernel\Exception\HttpException(404);
        [, $submission, $format, $proof] = $args;
        $image = \APP\plugins\generic\studioIntegration\classes\Core\JatsImageDownload::inspect(
            $this, $request, $submission, $format, $proof, $imageSet, $digest
        );
        header('Content-Type: ' . $image['mediaType'] . ($image['mediaType'] === 'image/svg+xml' ? '; charset=UTF-8' : ''));
        header('Content-Disposition: inline; filename="omi-' . $image['sha256'] . '.' . $image['extension'] . '"');
        header('Content-Length: ' . strlen($image['bytes']));
        header("Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store, max-age=0');
        header('Referrer-Policy: no-referrer');
        echo $image['bytes'];
        return true;
    }

    /** Private FileService objects never use OMP's raw file/dependent-file download path. */
    public function blockPrivateJatsImageDownload(string $hook, array $args): bool
    {
        $file = $args[0];
        if (\APP\plugins\generic\studioIntegration\classes\Core\JatsPublicationImages::privatePath((string)$file->path)) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(404);
        }
        return false;
    }

    public function deleteJatsImages(string $hook, array $args): bool
    {
        \APP\plugins\generic\studioIntegration\classes\Core\JatsPublicationImages::deleteForProof($this, $args[0]);
        return false;
    }

    public function getDisplayName(): string
    {
        return __('plugins.generic.studioIntegration.displayName');
    }

    public function getDescription(): string
    {
        return __('plugins.generic.studioIntegration.description');
    }

    public function getActions($request, $verb): array
    {
        $router = $request->getRouter();
        return array_merge($this->getEnabled() ? [
            new LinkAction(
                'settings',
                new AjaxModal(
                    $router->url($request, null, null, 'manage', null, [
                        'verb' => 'settings',
                        'plugin' => $this->getName(),
                        'category' => 'generic',
                    ]),
                    $this->getDisplayName()
                ),
                __('manager.plugins.settings'),
                null
            ),
        ] : [], parent::getActions($request, $verb));
    }

    public function manage($args, $request)
    {
        if ($request->getUserVar('verb') !== 'settings') {
            return parent::manage($args, $request);
        }
        $installationError = $this->getInstallationError();
        if ($installationError && $request->getUserVar('save')) {
            return new JSONMessage(false, $this->installationErrorHtml());
        }
        foreach (['classes/StudioIntegrationSettingsForm.php', 'templates/settings.tpl'] as $file) {
            if (!self::readableFile($file)) {
                return new JSONMessage(true, $this->installationErrorHtml());
            }
        }
        try {
            require_once __DIR__ . '/classes/StudioIntegrationSettingsForm.php';
            if (!class_exists(StudioIntegrationSettingsForm::class, false)) {
                throw new \RuntimeException('OMP settings class missing');
            }
        } catch (\Throwable $error) {
            error_log('OMI OMP settings: ' . $error->getMessage());
            return new JSONMessage(true, $this->installationErrorHtml());
        }
        $context = $request->getContext();
        $contextId = $context ? $context->getId() : PKPApplication::SITE_CONTEXT_ID;
        $form = new StudioIntegrationSettingsForm($this, $contextId);
        $form->setData('installationIncomplete', $installationError !== null);
        $form->setData('installationErrorMessage', $installationError ? __('plugins.generic.studioIntegration.settings.installationIncomplete') : '');
        if ($request->getUserVar('save')) {
            $form->readInputData();
            if ($form->validate()) {
                $form->execute();
                return new JSONMessage(true);
            }
        } else {
            $form->initData();
        }
        return new JSONMessage(true, $form->fetch($request));
    }

    public function loadApiHandler(string $hookName, array $args): bool
    {
        $page = &$args[0];
        $handler = &$args[3];
        if ($page !== 'omiIntegration') return false;
        if (!self::readableFile('StudioIntegrationApiHandler.php')) {
            $this->getInstallationError();
            return false;
        }
        require_once(__DIR__ . '/StudioIntegrationApiHandler.php');
        $handler = new StudioIntegrationApiHandler($this);
        return true;
    }

    public function registerApiController(string $hookName, APIRouter $apiRouter): bool
    {
        if (!self::readableFile('StudioIntegrationApiController.php')) {
            $this->getInstallationError();
            return Hook::CONTINUE;
        }
        require_once(__DIR__ . '/StudioIntegrationApiController.php');
        if (self::readableFile('StudioIntegrationNativeApiController.php')) {
            require_once(__DIR__ . '/StudioIntegrationNativeApiController.php');
        }

        // PKP 3.5 rejects duplicate plugin API handler paths. Both the legacy
        // and OMP-native route sets intentionally live under /omi-integration,
        // so register one controller with APIRouter and let it compose the
        // native route set inside the same Laravel route group.
        $apiRouter->registerPluginApiControllers([
            new StudioIntegrationApiController($this),
        ]);
        return Hook::CONTINUE;
    }

    public function displayTemplateHook(string $hookName, array $params): bool
    {
        if ($this->assetsInjected) {
            return false;
        }

        $request = Application::get()->getRequest();
        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || !$user) {
            return false;
        }

        $requestedPage = $request->getRequestedPage();
        if (!in_array($requestedPage, ['workflow', 'dashboard', 'reviewer'], true)) {
            return false;
        }

        $installationError = $this->getInstallationError();
        $launchMode = $this->resolveLaunchMode(
            $request,
            $requestedPage === 'reviewer' ? 'review' : 'auto'
        );
        $contextId = (int)$context->getId();
        $studioUrl = self::studioBaseUrl($this->getSetting($contextId, 'studioUrl'));
        if ($studioUrl === '') {
            return false;
        }
        if (!$installationError && $this->getSharedSecret($contextId) === '') {
            return false;
        }

        $templateMgr = $params[0];
        $pluginBase = $request->getBaseUrl() . '/' . $this->getPluginPath();
        $launchEndpoint = $request->url(
            $context->getPath(),
            'omiIntegration',
            'launch'
        );

        $config = json_encode([
            'launchEndpoint' => $launchEndpoint,
            'mode' => $launchMode,
            'installationError' => $installationError ? __('plugins.generic.studioIntegration.settings.installationIncomplete') : null,
            'label' => __('plugins.generic.studioIntegration.openInStudio'),
            'volumeEnabled' => !$installationError && $requestedPage === 'workflow' && $launchMode === 'editor'
                && $this->volumeLauncherEnabled($context, $user),
            'volumeLabel' => __('plugins.generic.studioIntegration.openVolumeInStudio'),
            'openingLabel' => __('plugins.generic.studioIntegration.openingStudio'),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        if ($config === false) {
            return false;
        }

        $templateMgr->addHeader(
            'studioIntegrationConfig',
            '<script>window.OMI_STUDIO_INTEGRATION=' . $config . ';</script>',
            ['contexts' => ['backend']]
        );
        $templateMgr->addJavaScript(
            'studioIntegrationLauncher191',
            $pluginBase . '/js/studioIntegration.js?v=1.9.1',
            ['contexts' => ['backend']]
        );
        $templateMgr->addStyleSheet(
            'studioIntegrationLauncher191',
            $pluginBase . '/css/studioIntegration.css?v=1.9.1',
            ['contexts' => ['backend']]
        );

        $this->assetsInjected = true;
        return false;
    }

    public function resolveLaunchMode($request, string $requestedMode): string
    {
        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || !$user) return 'editor';
        if ($this->isEditorialUser($user, $context)) return 'editor';
        if ($requestedMode === 'review' && $user->hasRole([Role::ROLE_ID_REVIEWER], $context->getId())) return 'review';
        if ($user->hasRole([Role::ROLE_ID_AUTHOR], $context->getId())) return 'author';
        if ($user->hasRole([Role::ROLE_ID_REVIEWER], $context->getId())) return 'review';
        return 'editor';
    }

    public function createLaunchUrl($request, int $submissionId, string $mode = 'editor'): ?string
    {
        if ($this->getInstallationError()) return null;
        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || !$user || $submissionId < 1) return null;

        if ($mode === 'editor') {
            if (!$this->isEditorialUser($user, $context)) return null;
        } elseif ($mode === 'author') {
            if (!$user->hasRole([Role::ROLE_ID_AUTHOR], $context->getId())) return null;
        } else {
            return null;
        }
        if (!$this->userCanAccessSubmission($user, $context, $submissionId)) return null;

        $contextId = (int)$context->getId();
        $studioUrl = self::studioBaseUrl($this->getSetting($contextId, 'studioUrl'));
        if ($studioUrl === '') return null;
        $secret = $this->getSharedSecret($contextId);
        if ($secret === '') return null;

        $ttl = $this->getTokenTtl($contextId);
        $now = time();
        $apiBaseUrl = $request->getDispatcher()->url(
            $request,
            Application::ROUTE_API,
            $context->getPath(),
            'omi-integration'
        );

        $scope = $mode === 'editor'
            ? [
                'metadata.read',
                'contributors.read',
                'reviewers.read',
                'files.read',
                'review.identity.read',
            ]
            : [
                'metadata.read',
                'contributors.read',
                'files.read',
                'author.revision.write',
            ];

        $claims = [
            'protocol' => 'omi-integration/1',
            'profile' => 'omi-integration/1/omp',
            'installationId' => $this->getInstallationId($contextId, $request),
            'context' => [
                'externalId' => (string)$contextId,
                'type' => 'press',
                'path' => $context->getPath(),
            ],
            'submission' => ['externalId' => (string)$submissionId],
            'actor' => ['externalId' => (string)$user->getId()],
            'actorMode' => $mode,
            'scope' => $scope,
            'iat' => $now,
            'exp' => $now + $ttl,
            'nonce' => bin2hex(random_bytes(16)),
            'externalBaseUrl' => $request->getBaseUrl(),
            'apiBaseUrl' => $apiBaseUrl,
        ];

        try {
            $token = LaunchToken::issue($claims, $secret);
        } catch (\Throwable) {
            return null;
        }

        return $studioUrl . '/integrations/omp/launch?' . http_build_query($token, '', '&', PHP_QUERY_RFC3986);
    }

    /** Resolve current manager access and publication state for every volume request. */
    public function volumeLauncherEnabled($context, $user): bool
    {
        return $context && $user && $this->getEnabled($context->getId())
            && (bool)$this->getSetting($context->getId(), 'enableVolumeLauncher')
            && ($user->hasRole([Role::ROLE_ID_MANAGER], $context->getId())
                || $user->hasRole([Role::ROLE_ID_SITE_ADMIN], Application::SITE_CONTEXT_ID));
    }

    public function volumeImportTarget($context, $user, int $submissionId, ?int $expectedPublicationId = null): ?array
    {
        if (!$context || !$user || $submissionId < 1 || !$this->getEnabled($context->getId())) return null;
        if (!$user->hasRole([Role::ROLE_ID_MANAGER], $context->getId())
            && !$user->hasRole([Role::ROLE_ID_SITE_ADMIN], Application::SITE_CONTEXT_ID)) return null;
        $submission = Repo::submission()->get($submissionId, $context->getId());
        if (!$submission || (int)$submission->getData('contextId') !== (int)$context->getId()
            || (int)$submission->getData('stageId') !== WORKFLOW_STAGE_ID_PRODUCTION) return null;
        $stages = Repo::user()->getAccessibleWorkflowStages($user->getId(), $context->getId(), $submission);
        if (!array_intersect($stages[WORKFLOW_STAGE_ID_PRODUCTION] ?? [], [Role::ROLE_ID_MANAGER, Role::ROLE_ID_SITE_ADMIN])) return null;
        $publication = Repo::publication()->get((int)$submission->getData('currentPublicationId'));
        if (!$publication || (int)$publication->getData('submissionId') !== $submissionId
            || (int)$publication->getData('status') !== Submission::STATUS_QUEUED
            || ($expectedPublicationId !== null && (int)$publication->getId() !== $expectedPublicationId)) return null;
        return [$submission, $publication];
    }

    /** Separate read-only assertion; never reuse the ordinary editor or review grant. */
    public function createVolumeLaunchUrl($request, int $submissionId): ?string
    {
        if ($this->getInstallationError()) return null;
        $context = $request->getContext();
        $user = $request->getUser();
        $target = $this->volumeImportTarget($context, $user, $submissionId);
        if (!$target) return null;
        [, $publication] = $target;
        $contextId = (int)$context->getId();
        $studioUrl = self::studioBaseUrl($this->getSetting($contextId, 'studioUrl'));
        if ($studioUrl === '') return null;
        $secret = $this->getSharedSecret($contextId);
        if ($secret === '') return null;
        $now = time();
        $claims = [
            'protocol' => 'omi-integration/1',
            'profile' => 'omi-integration/1/omp',
            'installationId' => $this->getInstallationId($contextId, $request),
            'context' => ['externalId' => (string)$contextId, 'type' => 'press', 'path' => $context->getPath()],
            'volume' => ['submissionId' => (string)$submissionId, 'publicationId' => (string)$publication->getId()],
            'actor' => ['externalId' => (string)$user->getId()],
            'actorMode' => 'volume',
            'scope' => ['volume.import.read'],
            'iat' => $now,
            'exp' => $now + min(300, $this->getTokenTtl($contextId)),
            'nonce' => bin2hex(random_bytes(16)),
            'externalBaseUrl' => $request->getBaseUrl(),
            'apiBaseUrl' => $request->getDispatcher()->url($request, Application::ROUTE_API, $context->getPath(), 'omi-integration'),
        ];
        try {
            $token = LaunchToken::issue($claims, $secret);
        } catch (\Throwable) {
            return null;
        }
        return $studioUrl . '/integrations/omp/volume-launch?' . http_build_query($token, '', '&', PHP_QUERY_RFC3986);
    }

    public function createReviewerLaunchUrl($request, int $submissionId): ?string
    {
        if ($this->getInstallationError()) return null;
        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || !$user || $submissionId < 1) return null;
        if (!$user->hasRole([Role::ROLE_ID_REVIEWER], $context->getId())) return null;

        $submission = Repo::submission()->get($submissionId, $context->getId());
        if (!$submission) return null;
        $reviewAssignment = Repo::reviewAssignment()->getCollector()
            ->filterByContextIds([$context->getId()])
            ->filterBySubmissionIds([$submissionId])
            ->filterByReviewerIds([$user->getId()])
            ->filterByIsIncomplete(true)
            ->limit(1)
            ->getMany()
            ->first();
        if (!($reviewAssignment instanceof ReviewAssignment) || $reviewAssignment->getDateCompleted()) return null;
        $component = $this->reviewComponentForAssignment($submission, $reviewAssignment);
        if ($component === null) return null;

        $contextId = (int)$context->getId();
        $studioUrl = self::studioBaseUrl($this->getSetting($contextId, 'studioUrl'));
        if ($studioUrl === '') return null;
        $secret = $this->getSharedSecret($contextId);
        if ($secret === '') return null;

        $now = time();
        $apiBaseUrl = $request->getDispatcher()->url(
            $request,
            Application::ROUTE_API,
            $context->getPath(),
            'omi-integration'
        );
        $claims = [
            'protocol' => 'omi-integration/1',
            'profile' => 'omi-integration/1/omp',
            'installationId' => $this->getInstallationId($contextId, $request),
            'context' => [
                'externalId' => (string)$contextId,
                'type' => 'press',
                'path' => $context->getPath(),
            ],
            'submission' => ['externalId' => (string)$submissionId],
            'component' => $component,
            'reviewAssignment' => ['externalId' => (string)$reviewAssignment->getId()],
            'actor' => ['externalId' => (string)$user->getId()],
            'actorMode' => 'review',
            'scope' => [
                'review.metadata.read',
                'review.files.read',
                'review.manuscript.read',
                'review.response.write',
                'review.form.read',
                'review.form.write',
                'review.revision.write',
            ],
            'iat' => $now,
            'exp' => $now + $this->getTokenTtl($contextId),
            'nonce' => bin2hex(random_bytes(16)),
            'externalBaseUrl' => $request->getBaseUrl(),
            'apiBaseUrl' => $apiBaseUrl,
        ];

        try {
            $token = LaunchToken::issue($claims, $secret);
        } catch (\Throwable) {
            return null;
        }
        return $studioUrl . '/integrations/omp/launch?' . http_build_query($token, '', '&', PHP_QUERY_RFC3986);
    }

    private function reviewComponentForAssignment(object $submission, ReviewAssignment $assignment): ?array
    {
        /** @var \PKP\submission\ReviewFilesDAO $reviewFilesDao */
        $reviewFilesDao = DAORegistry::getDAO('ReviewFilesDAO');
        $chapterIds = [];
        $files = Repo::submissionFile()->getCollector()
            ->filterBySubmissionIds([(int)$submission->getId()])
            ->getMany();
        foreach ($files as $file) {
            if (!$reviewFilesDao->check((int)$assignment->getId(), (int)$file->getId())) continue;
            $chapterId = (int)$file->getData('chapterId');
            if ($chapterId > 0) $chapterIds[$chapterId] = true;
        }
        if (count($chapterIds) !== 1) return null;

        $chapterId = (int)array_key_first($chapterIds);
        $publication = $submission->getCurrentPublication();
        if (!$publication) return null;
        /** @var \APP\monograph\ChapterDAO $chapterDao */
        $chapterDao = DAORegistry::getDAO('ChapterDAO');
        $chapter = $chapterDao->getChapter($chapterId, (int)$publication->getId());
        if (!$chapter) return null;

        return [
            'externalId' => (string)$chapterId,
            'type' => 'article',
            'title' => (string)$chapter->getTitle((string)$submission->getData('locale')),
        ];
    }

    public function getInstallationId(int $contextId, $request): string
    {
        $configured = trim((string)$this->getSetting($contextId, 'installationId'));
        if ($configured !== '') return $configured;
        return 'omp-' . substr(hash('sha256', strtolower(rtrim($request->getBaseUrl(), '/'))), 0, 16);
    }

    /** Check stored settings as well as form input before sending a launch assertion. */
    public static function studioBaseUrl(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $url = trim($value);
        if (!filter_var($url, FILTER_VALIDATE_URL) || str_contains($url, '\\')) {
            return '';
        }
        $parts = parse_url($url);
        if (empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            return '';
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $local = in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && $local)) {
            return '';
        }
        return rtrim($url, '/');
    }

    public function getSharedSecret(int $contextId): string
    {
        // Only a deliberate, validated configuration change may create or rotate a secret.
        return (string)$this->getSetting($contextId, 'sharedSecret');
    }

    private function getTokenTtl(int $contextId): int
    {
        $ttl = (int)$this->getSetting($contextId, 'tokenTtl');
        return $ttl >= 60 && $ttl <= 3600 ? $ttl : 300;
    }

    private function isEditorialUser($user, $context): bool
    {
        return $user->hasRole([
            Role::ROLE_ID_MANAGER,
            Role::ROLE_ID_SUB_EDITOR,
            Role::ROLE_ID_ASSISTANT,
        ], $context->getId()) || $user->hasRole([Role::ROLE_ID_SITE_ADMIN], Application::SITE_CONTEXT_ID);
    }

    private function userCanAccessSubmission($user, $context, int $submissionId): bool
    {
        $submission = Repo::submission()->get($submissionId, $context->getId());
        if (!$submission) return false;
        if ($this->isEditorialUser($user, $context)) return true;

        if ($user->hasRole([Role::ROLE_ID_AUTHOR], $context->getId())) {
            $accessibleWorkflowStages = Repo::user()->getAccessibleWorkflowStages(
                $user->getId(),
                $context->getId(),
                $submission
            );
            foreach ($accessibleWorkflowStages as $roles) {
                if (in_array(Role::ROLE_ID_AUTHOR, $roles, true)) return true;
            }
        }

        if ($user->hasRole([Role::ROLE_ID_REVIEWER], $context->getId())) {
            $assignment = Repo::reviewAssignment()->getCollector()
                ->filterByContextIds([$context->getId()])
                ->filterBySubmissionIds([$submissionId])
                ->filterByReviewerIds([$user->getId()])
                ->filterByIsAccessibleByReviewer(true)
                ->limit(1)
                ->getMany()
                ->first();
            return $assignment instanceof ReviewAssignment;
        }
        return false;
    }
}
