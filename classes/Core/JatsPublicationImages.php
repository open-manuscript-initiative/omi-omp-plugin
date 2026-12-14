<?php
namespace APP\plugins\generic\studioIntegration\classes\Core;

use APP\core\Application;
use APP\facades\Repo;
use PKP\db\DAORegistry;
use APP\plugins\generic\studioIntegration\StudioIntegrationPlugin;

final class JatsPublicationImages
{
    public const MAX_BYTES = 25165824;
    public const MAX_IMAGES = 100;
    private const EXTENSIONS = [
        'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif',
        'image/webp' => 'webp', 'image/tiff' => 'tif', 'image/bmp' => 'bmp', 'image/svg+xml' => 'svg',
    ];

    public static function capability(): array
    {
        return ['protocol' => 'omi-jats-images/1', 'mediaTypes' => array_keys(self::EXTENSIONS),
            'maxBytes' => self::MAX_BYTES, 'maxImages' => self::MAX_IMAGES,
            'svg' => ['profile' => StaticSvgDocument::PROFILE, 'maxBytes' => StaticSvgDocument::MAX_BYTES]];
    }

    public static function urlTemplate($request, $context, int $submissionId, int $publicationId, int $chapterId, int $formatId, string $imageSet): string
    {
        return $request->getDispatcher()->url($request, Application::ROUTE_PAGE, $context->getPath(),
            'omiIntegration', 'jatsImage', [(string)$submissionId, (string)$publicationId, (string)$chapterId, (string)$formatId, $imageSet, 'OMI_IMAGE_SHA256'], null, null, false, '');
    }

    /** Bind every supplied binary to an exact xlink:href in this publication's validated XML. */
    public static function verify(string $xml, array $items, string $template): array
    {
        if (count($items) > self::MAX_IMAGES || !array_is_list($items) || substr_count($template, 'OMI_IMAGE_SHA256') !== 1) {
            throw new \InvalidArgumentException('Invalid JATS image count or destination.');
        }
        $images = [];
        $size = 0;
        foreach ($items as $item) {
            if (!is_array($item) || array_diff(array_keys($item), ['sha256', 'mediaType', 'fileName', 'contentBase64'])) {
                throw new \InvalidArgumentException('Invalid JATS image payload.');
            }
            $digest = $item['sha256'] ?? '';
            $mediaType = $item['mediaType'] ?? '';
            $extension = is_string($mediaType) ? (self::EXTENSIONS[$mediaType] ?? null) : null;
            $name = $item['fileName'] ?? '';
            if (!$extension || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest) ||
                isset($images[$digest]) || !is_string($name) || !strlen($name) || strlen($name) > 180 ||
                preg_match('~[/\\\\\\x00-\\x1f\\x7f]~', $name)) {
                throw new \InvalidArgumentException('Invalid or duplicate JATS image.');
            }
            $encoded = $item['contentBase64'] ?? '';
            if (!is_string($encoded) || strlen($encoded) > 4 * (int)ceil(min(self::MAX_BYTES - $size, $mediaType === 'image/svg+xml' ? StaticSvgDocument::MAX_BYTES : self::MAX_BYTES) / 3)) {
                throw new \InvalidArgumentException('JATS images exceed the article size limit.');
            }
            $bytes = base64_decode($encoded, true);
            if (!$bytes || base64_encode($bytes) !== $encoded || ($size += strlen($bytes)) > self::MAX_BYTES || !hash_equals($digest, hash('sha256', $bytes))) {
                throw new \InvalidArgumentException('Invalid JATS image bytes, media type or digest.');
            }
            self::validateBytes($bytes, $mediaType);
            $images[$digest] = ['bytes' => $bytes, 'mediaType' => $mediaType, 'extension' => $extension, 'name' => 'omi-' . $digest . '-' . $name];
        }
        if (preg_match('/<!ENTITY\b/i', $xml) || str_contains($xml, "\0")) throw new \InvalidArgumentException('Unsafe JATS image declarations.');
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new \DOMDocument();
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;
        try {
            if (!$dom->loadXML($xml, LIBXML_NONET) || libxml_get_errors() || ($dom->doctype && $dom->doctype->internalSubset)) {
                throw new \InvalidArgumentException('Invalid JATS image references.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('xlink', 'http://www.w3.org/1999/xlink');
        $matched = [];
        $pattern = '~^' . str_replace('OMI_IMAGE_SHA256', '([a-f0-9]{64})', preg_quote($template, '~')) . '$~D';
        foreach ($xpath->query('//*[local-name()="graphic" or local-name()="inline-graphic" or local-name()="media"]/@xlink:href') as $node) {
            $href = $node->value;
            if (preg_match($pattern, $href, $match)) {
                if (!isset($images[$match[1]])) throw new \InvalidArgumentException('JATS image is missing from this article.');
                $digest = $match[1];
                $graphic = $node->ownerElement;
                $mediaType = $images[$digest]['mediaType'];
                if (($graphic->hasAttribute('mimetype') && $graphic->getAttribute('mimetype') !== 'image') ||
                    ($graphic->hasAttribute('mime-subtype') && $graphic->getAttribute('mime-subtype') !== substr($mediaType, 6))) {
                    throw new \InvalidArgumentException('JATS image media type does not match its bytes.');
                }
            } elseif (preg_match('~^(https?://|mailto:|#)~i', $href) && stripos(rawurldecode($href), 'jatsImage') === false) {
                continue;
            } else {
                throw new \InvalidArgumentException('JATS image reference has no matching file in this article.');
            }
            $matched[$digest] = true;
        }
        if (count($matched) !== count($images)) throw new \InvalidArgumentException('Unreferenced JATS images supplied.');
        return $images;
    }

    public static function stage(array $image, string $dir, string $imageSet): int
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $imageSet)) throw new \InvalidArgumentException('Invalid JATS image set.');
        $tmp = tmpfile();
        try {
            if (!$tmp || fwrite($tmp, $image['bytes']) !== strlen($image['bytes'])) throw new \RuntimeException('Image staging failed.');
            return app()->get('file')->add(stream_get_meta_data($tmp)['uri'], $dir . '/omi-jats-assets/' . $imageSet . '/' . bin2hex(random_bytes(16)) . '.' . $image['extension']);
        } finally {
            if ($tmp) fclose($tmp);
        }
    }

    public static function validateBytes(string $bytes, string $mediaType): void
    {
        if ($mediaType === 'image/svg+xml') {
            StaticSvgDocument::validate($bytes);
            return;
        }
        if (!isset(self::EXTENSIONS[$mediaType]) || (@getimagesizefromstring($bytes)['mime'] ?? null) !== $mediaType) {
            throw new \InvalidArgumentException('Invalid JATS image media type.');
        }
    }

    /** Read one immutable snapshot; size checks precede allocation and digest/MIME checks precede output. */
    public static function boundedRead($filesystem, string $path, int $maxBytes): string
    {
        $stream = $filesystem->readStream($path);
        if (!is_resource($stream)) throw new \RuntimeException('Stored image cannot be read.');
        try {
            $bytes = stream_get_contents($stream, $maxBytes + 1);
            if ($bytes === false || strlen($bytes) > $maxBytes || !feof($stream)) throw new \RuntimeException('Stored content exceeds its limit.');
            return $bytes;
        } finally { fclose($stream); }
    }

    public static function manifestSetting(int $proofId): string { return 'jatsImagesProof' . $proofId; }
    public static function setSetting(string $imageSet, int $submissionId): string { return 'jatsImagesSet' . hash('sha256', $submissionId . ':' . $imageSet); }

    /** Read through the native DAO, not getSetting's cache: immutability is checked under the submission lock. */
    private static function setting(StudioIntegrationPlugin $plugin, int $contextId, string $key): mixed
    {
        return DAORegistry::getDAO('PluginSettingsDAO')->getPluginSettings($contextId, $plugin->getName())[$key] ?? null;
    }

    public static function forProof(StudioIntegrationPlugin $plugin, int $contextId, int $proofId): ?array
    {
        $imageSet = self::setting($plugin, $contextId, self::manifestSetting($proofId));
        if ($imageSet === null) return null;
        if (!is_string($imageSet) || !preg_match('/^[a-f0-9]{64}$/D', $imageSet)) throw new \RuntimeException('Invalid JATS image proof binding.');
        $proof = Repo::submissionFile()->get($proofId);
        if (!$proof) throw new \RuntimeException('JATS image parent proof is missing.');
        $manifest = self::manifest($plugin, $contextId, $imageSet, (int)$proof->getData('submissionId'));
        if (!$manifest || $manifest['proofId'] !== $proofId) throw new \RuntimeException('JATS image proof binding is missing or stale.');
        return $manifest;
    }

    public static function manifest(StudioIntegrationPlugin $plugin, int $contextId, string $imageSet, int $submissionId): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $imageSet)) throw new \RuntimeException('Invalid JATS image set.');
        $json = self::setting($plugin, $contextId, self::setSetting($imageSet, $submissionId));
        if ($json === null) return null;
        if (!is_string($json) || strlen($json) > 131072) throw new \RuntimeException('Invalid JATS image manifest.');
        $manifest = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || ($manifest['protocol'] ?? null) !== 'omi-omp-jats-images/1' ||
            ($manifest['imageSet'] ?? null) !== $imageSet || ($manifest['contextId'] ?? null) !== $contextId || ($manifest['submissionId'] ?? null) !== $submissionId ||
            !is_string($manifest['locale'] ?? null) || strlen($manifest['locale']) > 32 ||
            !is_string($manifest['template'] ?? null) || strlen($manifest['template']) > 8192 ||
            !is_string($manifest['proofSha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $manifest['proofSha256']) ||
            !is_array($manifest['images'] ?? null) || !array_is_list($manifest['images']) || count($manifest['images']) < 1 || count($manifest['images']) > self::MAX_IMAGES) {
            throw new \RuntimeException('Invalid JATS image manifest.');
        }
        foreach (['contextId', 'submissionId', 'publicationId', 'publicationFormatId', 'proofId'] as $name) {
            if (!is_int($manifest[$name] ?? null) || $manifest[$name] < 1) throw new \RuntimeException('Invalid JATS image owner.');
        }
        foreach (['chapterId', 'routeFormatId'] as $name) {
            if (!is_int($manifest[$name] ?? null) || $manifest[$name] < 0) throw new \RuntimeException('Invalid JATS image chapter binding.');
        }
        if (($manifest['chapterId'] > 0) !== ($manifest['routeFormatId'] > 0) ||
            ($manifest['routeFormatId'] && $manifest['routeFormatId'] !== $manifest['publicationFormatId'])) throw new \RuntimeException('Invalid JATS image format binding.');
        $digests = $files = []; $total = 0;
        foreach ($manifest['images'] as $image) {
            if (!is_array($image) || !is_string($image['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $image['sha256']) ||
                !is_string($image['mediaType'] ?? null) || !isset(self::EXTENSIONS[$image['mediaType']]) ||
                !is_int($image['fileId'] ?? null) || $image['fileId'] < 1 || !is_int($image['byteLength'] ?? null) || $image['byteLength'] < 1 ||
                $image['byteLength'] > ($image['mediaType'] === 'image/svg+xml' ? StaticSvgDocument::MAX_BYTES : self::MAX_BYTES) ||
                isset($digests[$image['sha256']]) || isset($files[$image['fileId']])) throw new \RuntimeException('Invalid JATS image manifest entry.');
            $digests[$image['sha256']] = true; $files[$image['fileId']] = true;
            if (($total += $image['byteLength']) > self::MAX_BYTES) throw new \RuntimeException('JATS image manifest exceeds its limit.');
        }
        return $manifest;
    }

    public static function assertScope(array $manifest, array $binding): void
    {
        foreach (['imageSet', 'contextId', 'submissionId', 'publicationId', 'chapterId', 'routeFormatId', 'proofSha256', 'locale', 'template'] as $key) {
            if (($manifest[$key] ?? null) !== ($binding[$key] ?? null)) throw new \RuntimeException('JATS image set belongs to another proof or target.');
        }
        foreach (['proofId', 'publicationFormatId'] as $key) if (isset($binding[$key]) && ($manifest[$key] ?? null) !== $binding[$key]) {
            throw new \RuntimeException('JATS image set belongs to another native proof.');
        }
    }

    /** Only plugin-owned context settings are written; native publication records remain under their repositories. */
    public static function attach(StudioIntegrationPlugin $plugin, array $images, array $fileIds, array $binding): void
    {
        if (self::manifest($plugin, $binding['contextId'], $binding['imageSet'], $binding['submissionId']) !== null ||
            self::setting($plugin, $binding['contextId'], self::manifestSetting($binding['proofId'])) !== null) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(409, 'This JATS image set is already bound. Prepare a new set or retry the exact proof.');
        }
        $manifest = ['protocol' => 'omi-omp-jats-images/1', ...$binding, 'images' => []];
        foreach ($images as $digest => $image) {
            $manifest['images'][] = ['sha256' => $digest, 'mediaType' => $image['mediaType'], 'byteLength' => strlen($image['bytes']), 'fileId' => $fileIds[$digest]];
        }
        $plugin->updateSetting($binding['contextId'], self::setSetting($binding['imageSet'], $binding['submissionId']), json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'string');
        $plugin->updateSetting($binding['contextId'], self::manifestSetting($binding['proofId']), $binding['imageSet'], 'string');
    }

    public static function confirm(StudioIntegrationPlugin $plugin, array $expected, array $binding): array
    {
        $manifest = self::forProof($plugin, $binding['contextId'], $binding['proofId']);
        if (!$manifest) throw new \RuntimeException('Missing stored JATS image manifest.');
        self::assertScope($manifest, $binding);
        $proof = Repo::submissionFile()->get($binding['proofId']);
        $submission = Repo::submission()->get($binding['submissionId']);
        if (!$proof || !$submission) throw new \RuntimeException('Missing stored JATS proof owner.');
        JatsImageDownload::assertOwner($manifest, $submission, $proof, null);
        JatsImageDownload::storedProof($proof, $manifest);
        if (count($manifest['images']) !== count($expected)) throw new \RuntimeException('Stored JATS image manifest differs from the confirmed proof.');
        $indexed = array_column($manifest['images'], null, 'sha256');
        foreach ($expected as $digest => $image) {
            $stored = $indexed[$digest] ?? null;
            if (!$stored || $stored['mediaType'] !== $image['mediaType'] || $stored['byteLength'] !== strlen($image['bytes'])) throw new \RuntimeException('Stored JATS image identity differs.');
            self::readStored($manifest, $stored);
        }
        return array_keys($expected);
    }

    public static function privatePath(string $path): bool { return (bool)preg_match('~(?:^|/)omi-jats-assets/~', $path); }

    public static function ownedPath(array $manifest, string $path): bool
    {
        $dir = Repo::submissionFile()->getSubmissionDir($manifest['contextId'], $manifest['submissionId']);
        return (bool)preg_match('~^' . preg_quote($dir . '/omi-jats-assets/' . $manifest['imageSet'] . '/', '~') . '[a-f0-9]{32}\.(?:svg|png|jpg|gif|webp|tif|bmp)$~D', $path);
    }

    public static function readStored(array $manifest, array $image): array
    {
        $store = app()->get('file');
        $stored = $store->get($image['fileId']);
        $path = $stored?->path;
        $mediaType = $image['mediaType'];
        if (!$path || !self::ownedPath($manifest, $path) || pathinfo($path, PATHINFO_EXTENSION) !== self::EXTENSIONS[$mediaType]) throw new \RuntimeException('Stored JATS image is outside its private owner.');
        $maxBytes = $mediaType === 'image/svg+xml' ? StaticSvgDocument::MAX_BYTES : self::MAX_BYTES;
        $size = $store->fs->fileSize($path);
        if ($size !== $image['byteLength'] || $size < 1 || $size > $maxBytes) throw new \RuntimeException('Stored JATS image exceeds its size limit.');
        $bytes = self::boundedRead($store->fs, $path, $maxBytes);
        if (strlen($bytes) !== $size || !hash_equals($image['sha256'], hash('sha256', $bytes))) throw new \RuntimeException('Stored JATS image bytes differ.');
        self::validateBytes($bytes, $mediaType);
        return ['bytes' => $bytes, 'mediaType' => $mediaType, 'sha256' => $image['sha256'], 'extension' => self::EXTENSIONS[$mediaType]];
    }

    /** Delete only an exact owner manifest; a native cloned proof must not delete its source's assets. */
    public static function deleteForProof(StudioIntegrationPlugin $plugin, $proof): void
    {
        $submission = Repo::submission()->get((int)$proof->getData('submissionId'));
        if (!$submission) return;
        $contextId = (int)$submission->getData('contextId');
        $manifest = self::forProof($plugin, $contextId, (int)$proof->getId());
        if (!$manifest) return;
        JatsImageDownload::assertOwner($manifest, $submission, $proof, null);
        $store = app()->get('file');
        // Validate every path before deleting any object.
        foreach ($manifest['images'] as $image) {
            $file = $store->get($image['fileId']);
            if ($file && !self::ownedPath($manifest, $file->path)) throw new \RuntimeException('Refusing to delete a foreign JATS image.');
        }
        foreach ($manifest['images'] as $image) if ($store->get($image['fileId'])) $store->delete($image['fileId']);
        $dao = DAORegistry::getDAO('PluginSettingsDAO');
        $dao->deleteSetting($contextId, $plugin->getName(), self::manifestSetting((int)$proof->getId()));
        $dao->deleteSetting($contextId, $plugin->getName(), self::setSetting($manifest['imageSet'], $manifest['submissionId']));
    }
}
