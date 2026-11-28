<?php
declare(strict_types=1);

namespace PKP\plugins {
    class GenericPlugin {}
    class PluginRegistry {
        public static $plugin;
        public static function getPlugin($category, $name) { return self::$plugin; }
    }
}
namespace PKP\core {
    class PKPBaseController {}
    class JSONMessage {
        public function __construct(public bool $status, public mixed $content) {}
    }
}
namespace APP\handler { class Handler { public function __construct() {} } }
namespace Illuminate\Http {
    class Request {}
    class JsonResponse {
        public array $headers = [];
        public function __construct(public array $data, public int $status) {}
        public function header($key, $value) { $this->headers[$key] = $value; return $this; }
    }
}
namespace {
    use APP\plugins\generic\studioIntegration\StudioIntegrationPlugin;
    use APP\plugins\generic\studioIntegration\StudioIntegrationApiController;
    use APP\plugins\generic\studioIntegration\StudioIntegrationApiHandler;
    use APP\plugins\generic\studioIntegration\EnsureCompleteInstallation;
    use PKP\plugins\PluginRegistry;

    function __($key) { return '<diagnostic>'; }
    function response() {
        return new class {
            public function json($data, $status) { return new \Illuminate\Http\JsonResponse($data, $status); }
        };
    }
    function check(bool $condition, string $message): void {
        if (!$condition) throw new \RuntimeException($message);
    }

    $source = dirname(__DIR__);
    $fixture = sys_get_temp_dir() . '/omi-omp-runtime-' . bin2hex(random_bytes(12));
    mkdir($fixture, 0700);
    try {
        copy($source . '/PackageIntegrity.php', $fixture . '/PackageIntegrity.php');
        require_once $fixture . '/PackageIntegrity.php';
        $files = (new \ReflectionClass(\APP\plugins\generic\studioIntegration\PackageIntegrity::class))->getConstant('REQUIRED_FILES');
        foreach ($files as $relative) {
            $target = $fixture . '/' . $relative;
            if (!is_dir(dirname($target))) mkdir(dirname($target), 0700, true);
            if (!is_file($target)) check(copy($source . '/' . $relative, $target), 'Copy failed: ' . $relative);
        }
        require_once $fixture . '/StudioIntegrationPlugin.php';
        require_once $fixture . '/StudioIntegrationApiController.php';
        require_once $fixture . '/StudioIntegrationApiHandler.php';
        $plugin = new StudioIntegrationPlugin();
        PluginRegistry::$plugin = $plugin;
        $controller = new StudioIntegrationApiController($plugin);
        $middleware = new EnsureCompleteInstallation();
        $request = new \Illuminate\Http\Request();
        $next = static fn ($request) => 'continued';

        check($plugin->getInstallationError() === null, 'Complete fixture rejected');
        check(in_array(EnsureCompleteInstallation::class, $controller->getRouteGroupMiddleware(), true), 'Group middleware missing');
        check($middleware->handle($request, $next) === 'continued', 'Healthy middleware blocks request');

        $adapter = $fixture . '/classes/Adapters/Omp35Adapter.php';
        unlink($adapter);
        $error = $plugin->getInstallationError();
        check($error['code'] === 'PLUGIN_INSTALLATION_INCOMPLETE', 'Missing adapter undetected');
        check(!str_contains($error['message'], $fixture) && !str_contains($error['message'], 'Omp35Adapter.php'), 'Private filesystem information leaked');
        $blocked = $middleware->handle($request, $next);
        check($blocked->status === 503 && $blocked->data['error']['code'] === $error['code'], 'API did not fail closed');
        check($blocked->headers['Cache-Control'] === 'private, no-store', 'Missing no-store header');
        $launch = (new StudioIntegrationApiHandler($plugin))->launch([], null);
        check(!$launch->status && $launch->content['error']['code'] === $error['code'] && http_response_code() === 503, 'Launch did not fail closed');
        check($plugin->createLaunchUrl(null, 1) === null && $plugin->createVolumeLaunchUrl(null, 1) === null && $plugin->createReviewerLaunchUrl(null, 1) === null, 'An internal launch path bypasses the guard');

        $saveRequest = new class {
            public function getUserVar($key) { return $key === 'verb' ? 'settings' : true; }
        };
        $save = $plugin->manage([], $saveRequest);
        check(!$save->status && str_contains($save->content, '&lt;diagnostic&gt;'), 'Settings save not blocked or error not escaped');
        unlink($fixture . '/templates/settings.tpl');
        $viewRequest = new class {
            public function getUserVar($key) { return $key === 'verb' ? 'settings' : null; }
        };
        $view = $plugin->manage([], $viewRequest);
        check($view->status && str_contains($view->content, 'PLUGIN_INSTALLATION_INCOMPLETE'), 'Missing settings template does not have renderable fallback');

        copy($source . '/classes/Adapters/Omp35Adapter.php', $adapter);
        copy($source . '/templates/settings.tpl', $fixture . '/templates/settings.tpl');
        check($plugin->getInstallationError() === null && $middleware->handle($request, $next) === 'continued', 'Repair does not restore request access');
        unlink($fixture . '/PackageIntegrity.php');
        check($middleware->handle($request, $next)->status === 503, 'Missing guard file accepted after class loading');
        PluginRegistry::$plugin = new \stdClass();
        check($middleware->handle($request, $next)->status === 503, 'Mixed-version plugin accepted');
    } finally {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($fixture, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($fixture);
    }
    echo "OMP runtime installation protection checks passed\n";
}
