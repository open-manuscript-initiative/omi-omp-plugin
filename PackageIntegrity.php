<?php
namespace APP\plugins\generic\studioIntegration;

/** Standalone native installer guard; no PKP or plugin helper autoload needed. */
final class PackageIntegrity
{
    private const REQUIRED_FILES = [
        'bootstrap.php', 'version.xml', 'install.xml', 'upgrade.xml',
        'PackageIntegrity.php', 'StudioIntegrationPlugin.php',
        'StudioIntegrationApiHandler.php', 'StudioIntegrationApiController.php',
        'StudioIntegrationNativeApiController.php',
        'classes/StudioIntegrationSettingsForm.php',
        'classes/Adapters/Omp35Adapter.php',
        'classes/Core/Base64Url.php', 'classes/Core/LaunchToken.php', 'classes/Core/ApiResponse.php',
        'classes/Core/WorkflowSnapshot.php', 'classes/Core/MetadataReconciliation.php',
        'classes/Core/WorkflowFileDocument.php', 'classes/Core/HtmlPublicationDocument.php',
        'classes/Core/PublicationArtifactDocument.php',
        'classes/Core/JatsPublicationImages.php', 'classes/Core/JatsImageDownload.php',
        'classes/Core/StaticSvgDocument.php', 'schemas/omi-svg-static-v1.json',
        'templates/settings.tpl', 'js/studioIntegration.js', 'css/studioIntegration.css',
        'locale/en/locale.po', 'locale/hu/locale.po', 'locale/de/locale.po',
    ];

    public static function assertComplete(string $root): void
    {
        $invalid = [];
        foreach (self::REQUIRED_FILES as $relative) {
            $path = $root . '/' . $relative;
            clearstatcache(true, $path);
            if (!is_file($path)) {
                $invalid[] = $relative . ' (missing)';
            } elseif (!is_readable($path)) {
                $invalid[] = $relative . ' (unreadable)';
            } else {
                $size = filesize($path);
                if ($size === false || $size === 0) {
                    $invalid[] = $relative . ' (empty or inaccessible)';
                }
            }
        }
        if ($invalid) {
            throw new \RuntimeException(
                'OMI OMP plugin package is incomplete. Invalid required files: '
                . implode(', ', $invalid)
                . '. Check PHP read access and plugin-directory write permissions, then reinstall the complete studioIntegration release archive.'
            );
        }
    }

    /** Invoked by the native PKP installer before recording a successful version. */
    public static function install($installer, array $attributes): bool
    {
        self::assertComplete(__DIR__);
        return true;
    }
}
