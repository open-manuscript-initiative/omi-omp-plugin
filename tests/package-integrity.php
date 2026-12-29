<?php
declare(strict_types=1);

use APP\plugins\generic\studioIntegration\PackageIntegrity;

$root = getenv('OMI_PACKAGE_ROOT') ?: dirname(__DIR__);
require_once $root . '/PackageIntegrity.php';
PackageIntegrity::assertComplete($root);
if (!PackageIntegrity::install(null, [])) {
    throw new RuntimeException('Native installer callback did not succeed.');
}
foreach (['install.xml', 'upgrade.xml'] as $descriptor) {
    $xml = simplexml_load_file($root . '/' . $descriptor, 'SimpleXMLElement', LIBXML_NONET);
    if ($xml === false || count($xml->code) !== 1
        || (string)$xml->code['file'] !== 'plugins/generic/studioIntegration/PackageIntegrity.php'
        || (string)$xml->code['class'] !== PackageIntegrity::class
        || (string)$xml->code['function'] !== 'install') {
        throw new RuntimeException('Incorrect native installer callback: ' . $descriptor);
    }
}
$files = (new ReflectionClass(PackageIntegrity::class))->getConstant('REQUIRED_FILES');
$fixture = sys_get_temp_dir() . '/omi-omp-package-' . bin2hex(random_bytes(12));
if (!mkdir($fixture, 0700)) {
    throw new RuntimeException('Could not create package fixture.');
}
$adapter = $fixture . '/classes/Adapters/Omp35Adapter.php';
function expectInvalid(string $root, string $expected): void
{
    try {
        PackageIntegrity::assertComplete($root);
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), $expected)) {
            throw $e;
        }
        return;
    }
    throw new RuntimeException('Invalid package was accepted: ' . $expected);
}
try {
    foreach ($files as $relative) {
        $path = $fixture . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        if (file_put_contents($path, 'fixture') === false) {
            throw new RuntimeException('Could not create ' . $relative);
        }
    }
    PackageIntegrity::assertComplete($fixture);
    unlink($adapter);
    expectInvalid($fixture, 'classes/Adapters/Omp35Adapter.php (missing)');
    file_put_contents($adapter, '');
    expectInvalid($fixture, 'classes/Adapters/Omp35Adapter.php (empty or inaccessible)');
    file_put_contents($adapter, 'fixture');
    chmod($adapter, 0000);
    clearstatcache(true, $adapter);
    if (!is_readable($adapter)) {
        expectInvalid($fixture, 'classes/Adapters/Omp35Adapter.php (unreadable)');
    } else {
        echo "Unreadable-file negative check skipped: current user can read mode 0000.\n";
    }
    chmod($adapter, 0400);
    PackageIntegrity::assertComplete($fixture);
    unlink($fixture . '/StudioIntegrationNativeApiController.php');
    expectInvalid($fixture, 'StudioIntegrationNativeApiController.php (missing)');
} finally {
    if (is_file($adapter)) {
        chmod($adapter, 0600);
    }
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($fixture);
}
echo "OMP native package integrity checks passed\n";
