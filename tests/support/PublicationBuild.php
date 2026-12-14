<?php
/** Test-only builder used by the standalone and real-OMP JATS transfer regressions. */
final class PublicationBuild
{
    public static function jats(string $xml, string $manuscriptId, string $fileName = 'study.xml'): array
    {
        $identity = [
            'model' => 'omi-publication-build', 'version' => '0.1.0',
            'manuscript' => ['id' => $manuscriptId, 'revisionId' => 'test-revision', 'stateDigest' => ['algorithm' => 'sha256', 'value' => str_repeat('1', 64), 'canonicalization' => 'omi-manuscript-state-json-v1']],
            'profile' => ['id' => 'default', 'version' => '1.0.0', 'digest' => ['algorithm' => 'sha256', 'value' => str_repeat('2', 64), 'canonicalization' => 'omi-publication-profile-json-v1']],
            'output' => ['format' => 'jats', 'mediaType' => 'application/xml', 'fileName' => $fileName, 'byteLength' => strlen($xml), 'digest' => ['algorithm' => 'sha256', 'value' => hash('sha256', $xml)]],
            'generator' => ['application' => 'open-manuscript-studio', 'applicationVersion' => '1.0.0', 'renderer' => 'open-manuscript-studio', 'rendererVersion' => '1.0.0'],
        ];
        return [...$identity, 'id' => 'urn:omi:publication-build:sha256:' . hash('sha256', self::canonical($identity)), 'createdAt' => '2026-12-14T00:00:00.000Z'];
    }

    private static function canonical(mixed $value): string
    {
        if (!is_array($value)) return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (array_is_list($value)) return '[' . implode(',', array_map(self::canonical(...), $value)) . ']';
        ksort($value, SORT_STRING);
        $parts = [];
        foreach ($value as $key => $item) $parts[] = self::canonical((string)$key) . ':' . self::canonical($item);
        return '{' . implode(',', $parts) . '}';
    }
}
