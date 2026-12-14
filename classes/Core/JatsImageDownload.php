<?php
namespace APP\plugins\generic\studioIntegration\classes\Core;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\studioIntegration\StudioIntegrationPlugin;
use APP\submission\Submission;
use PKP\submissionFile\SubmissionFile;
use PKP\db\DAORegistry;

/** A private image is reachable only through its normal parent proof's native catalog authorization. */
final class JatsImageDownload
{
    public static function inspect(StudioIntegrationPlugin $plugin, $request, $submission, $format, $proof, string $imageSet, string $digest): array
    {
        try {
            $context = $request->getContext();
            if (!$context || !preg_match('/^[a-f0-9]{64}$/D', $imageSet) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) self::missing();
            $manifest = JatsPublicationImages::forProof($plugin, (int)$context->getId(), (int)$proof->getId());
            if (!$manifest || $manifest['imageSet'] !== $imageSet || $manifest['contextId'] !== (int)$context->getId()) self::missing();
            self::assertOwner($manifest, $submission, $proof, $format);
            $publication = Repo::publication()->get($manifest['publicationId']);
            if (!$publication || (int)$publication->getData('submissionId') !== $manifest['submissionId'] ||
                (int)$publication->getData('status') !== Submission::STATUS_PUBLISHED ||
                !$format->getIsApproved() || !$format->getIsAvailable() || $format->getPhysicalFormat() || $format->getData('urlRemote') ||
                !$proof->getData('viewable')) self::missing();
            $template = JatsPublicationImages::urlTemplate($request, $context, $manifest['submissionId'], $manifest['publicationId'],
                $manifest['chapterId'], $manifest['routeFormatId'], $imageSet);
            if ($manifest['template'] !== $template) self::missing();
            $image = null;
            foreach ($manifest['images'] as $entry) if ($entry['sha256'] === $digest) { $image = $entry; break; }
            if (!$image) self::missing();
            self::assertProofReference($proof, $manifest, str_replace('OMI_IMAGE_SHA256', $digest, $template));
            return JatsPublicationImages::readStored($manifest, $image);
        } catch (\Throwable) { self::missing(); }
    }

    /** Also used by cleanup. An unrelated or native-cloned proof must never claim another proof's assets. */
    public static function assertOwner(array $manifest, $submission, $proof, $format): void
    {
        if (!$submission || (int)$submission->getId() !== $manifest['submissionId'] ||
            (int)$submission->getData('contextId') !== $manifest['contextId'] ||
            (int)$proof->getId() !== $manifest['proofId'] || (int)$proof->getData('submissionId') !== $manifest['submissionId'] ||
            (int)$proof->getData('fileStage') !== SubmissionFile::SUBMISSION_FILE_PROOF ||
            (int)$proof->getData('assocType') !== Application::ASSOC_TYPE_PUBLICATION_FORMAT ||
            (int)$proof->getData('assocId') !== $manifest['publicationFormatId'] ||
            (int)($proof->getData('chapterId') ?? 0) !== $manifest['chapterId']) self::missing();
        if (!$format) {
            foreach (Application::getRepresentationDAO()->getByPublicationId($manifest['publicationId'], $manifest['contextId']) as $candidate) {
                if ((int)$candidate->getId() === $manifest['publicationFormatId']) { $format = $candidate; break; }
            }
        }
        if (!$format || (int)$format->getId() !== $manifest['publicationFormatId'] ||
            (int)$format->getData('publicationId') !== $manifest['publicationId'] ||
            (!$manifest['chapterId'] && !preg_match('/^omi-jats-[a-f0-9]{40}$/D', (string)$format->getData('urlPath')))) self::missing();
        if ($manifest['chapterId']) {
            $chapter = DAORegistry::getDAO('ChapterDAO')->getChapter($manifest['chapterId'], $manifest['publicationId']);
            if (!$chapter || (int)$chapter->getData('publicationId') !== $manifest['publicationId']) self::missing();
        }
        $expectedName = ($manifest['chapterId'] ? 'omi-chapter-' . $manifest['chapterId'] . '-' : 'omi-') . 'jats-' . $manifest['proofSha256'] . '.xml';
        if ($proof->getData('name', $manifest['locale']) !== $expectedName) self::missing();
    }

    private static function assertProofReference($proof, array $manifest, string $expected): void
    {
        $dom = self::storedProof($proof, $manifest);
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('xlink', 'http://www.w3.org/1999/xlink');
        foreach ($xpath->query('//*[local-name()="graphic" or local-name()="inline-graphic" or local-name()="media"]/@xlink:href') as $reference) {
            if ($reference->value === $expected) return;
        }
        self::missing();
    }

    /** Confirm the stored parent bytes before a transfer receipt or public image response. */
    public static function storedProof($proof, array $manifest): \DOMDocument
    {
        $store = app()->get('file');
        $path = $store->get($proof->getData('fileId'))?->path;
        $limit = PublicationArtifactDocument::definition('jats')['maxBytes'];
        if (!$path) self::missing();
        $size = $store->fs->fileSize($path);
        if ($size < 1 || $size > $limit) self::missing();
        $xml = JatsPublicationImages::boundedRead($store->fs, $path, $limit);
        if (strlen($xml) !== $size || !hash_equals($manifest['proofSha256'], hash('sha256', $xml)) ||
            str_contains($xml, "\0") || preg_match('/<!ENTITY\b/i', $xml)) self::missing();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $dom = new \DOMDocument();
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            if (!$dom->loadXML($xml, LIBXML_NONET) || libxml_get_errors() || ($dom->doctype && $dom->doctype->internalSubset)) self::missing();
            return $dom;
        } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    }

    private static function missing(): never { throw new \Symfony\Component\HttpKernel\Exception\HttpException(404); }
}
