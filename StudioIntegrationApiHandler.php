<?php
namespace APP\plugins\generic\studioIntegration;

use APP\handler\Handler;
use PKP\core\JSONMessage;

if (is_readable(__DIR__ . '/bootstrap.php')) {
    require_once __DIR__ . '/bootstrap.php';
}

class StudioIntegrationApiHandler extends Handler
{
    private StudioIntegrationPlugin $plugin;

    public function __construct(StudioIntegrationPlugin $plugin)
    {
        parent::__construct();
        $this->plugin = $plugin;
    }

    /** Resolve an immutable set to its parent; native catalog authorization decides whether bytes may be returned. */
    public function jatsImage(array $args, $request)
    {
        header('Cache-Control: private, no-store');
        header('Referrer-Policy: no-referrer');
        if (count($args) !== 6) throw new \Symfony\Component\HttpKernel\Exception\HttpException(404);
        foreach (array_slice($args, 0, 4) as $id) if (!is_string($id) || !ctype_digit($id)) throw new \Symfony\Component\HttpKernel\Exception\HttpException(404);
        [$sid, $pid, $chapter, $routeFormat, $imageSet, $digest] = $args;
        if (!is_string($imageSet) || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $imageSet) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) throw new \Symfony\Component\HttpKernel\Exception\HttpException(404);
        $context = $request->getContext();
        if (!$context) throw new \Symfony\Component\HttpKernel\Exception\HttpException(404);
        try {
            $manifest = \APP\plugins\generic\studioIntegration\classes\Core\JatsPublicationImages::manifest($this->plugin, (int)$context->getId(), $imageSet, (int)$sid);
            if (!$manifest || $manifest['submissionId'] !== (int)$sid || $manifest['publicationId'] !== (int)$pid ||
                $manifest['chapterId'] !== (int)$chapter || $manifest['routeFormatId'] !== (int)$routeFormat ||
                !in_array($digest, array_column($manifest['images'], 'sha256'), true)) throw new \Symfony\Component\HttpKernel\Exception\HttpException(404);
            $submission = \APP\facades\Repo::submission()->get((int)$sid);
            $proof = \APP\facades\Repo::submissionFile()->get($manifest['proofId'], (int)$sid);
            if (!$proof) throw new \Symfony\Component\HttpKernel\Exception\HttpException(404);
            \APP\plugins\generic\studioIntegration\classes\Core\JatsImageDownload::assertOwner($manifest, $submission, $proof, null);
            return $request->redirect(null, 'catalog', 'download', [$submission->getBestId(), 'version', (string)$pid,
                (string)$manifest['publicationFormatId'], $proof->getBestId()], ['omiJatsImageSet' => $imageSet, 'omiJatsImage' => $digest, 'inline' => true]);
        } catch (\Throwable) { throw new \Symfony\Component\HttpKernel\Exception\HttpException(404); }
    }

    public function launch(array $args, $request)
    {
        $error = method_exists($this->plugin, 'getInstallationError')
            ? $this->plugin->getInstallationError()
            : ['code' => 'PLUGIN_INSTALLATION_INCOMPLETE', 'message' => 'The OMP integration files are from different versions. Reinstall the complete release package.'];
        if ($error) {
            header('Cache-Control: private, no-store');
            http_response_code(503);
            return new JSONMessage(false, ['error' => $error]);
        }

        $submissionId = filter_var(
            $request->getUserVar('submissionId'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if (!$submissionId) {
            return new JSONMessage(false, [
                'error' => [
                    'code' => 'INVALID_SUBMISSION_ID',
                    'message' => 'A valid monograph submissionId is required.',
                ],
            ]);
        }

        $requestedMode = (string)$request->getUserVar('mode');
        if ($requestedMode === 'volume-check') {
            header('Cache-Control: private, no-store');
            $context = $request->getContext();
            $user = $request->getUser();
            $eligible = $this->plugin->volumeLauncherEnabled($context, $user)
                && $this->plugin->volumeImportTarget($context, $user, $submissionId) !== null;
            return new JSONMessage(true, ['eligible' => $eligible]);
        }
        $resolvedMode = $requestedMode === 'volume'
            ? 'volume' : $this->plugin->resolveLaunchMode($request, $requestedMode);
        if ($resolvedMode === 'volume') {
            $launchUrl = $this->plugin->createVolumeLaunchUrl($request, $submissionId);
        } elseif ($resolvedMode === 'review') {
            $launchUrl = $this->plugin->createReviewerLaunchUrl($request, $submissionId);
            if ($launchUrl !== null) {
                $launchUrl = $this->reviewWorkspaceLaunchUrl($launchUrl);
            }
        } elseif ($resolvedMode === 'author') {
            $launchUrl = $this->plugin->createLaunchUrl($request, $submissionId, 'author');
        } else {
            $launchUrl = $this->plugin->createLaunchUrl($request, $submissionId, 'editor');
        }

        if ($launchUrl === null) {
            return new JSONMessage(false, [
                'error' => [
                    'code' => 'LAUNCH_FORBIDDEN',
                    'message' => 'The current user cannot launch this monograph in Open Manuscript Studio for the requested role.',
                ],
            ]);
        }

        if ((string)$request->getUserVar('redirect') === '1') {
            $this->sendDirectRedirect($launchUrl);
        }

        return new JSONMessage(
            true,
            ['launchUrl' => $launchUrl, 'mode' => $resolvedMode],
            '0',
            ['launchUrl' => $launchUrl, 'mode' => $resolvedMode]
        );
    }

    private function reviewWorkspaceLaunchUrl(string $launchUrl): string
    {
        $marker = '/integrations/omp/launch?';
        if (!str_contains($launchUrl, $marker)) {
            return $launchUrl;
        }
        return str_replace(
            $marker,
            '/?review=1&ompReviewLaunch=1&',
            $launchUrl
        );
    }

    private function sendDirectRedirect(string $launchUrl): void
    {
        header('Cache-Control: no-store, max-age=0');
        header('Pragma: no-cache');
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $launchUrl, true, 303);
        exit;
    }
}
