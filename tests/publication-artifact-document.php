<?php
require __DIR__ . '/../classes/Core/HtmlPublicationDocument.php';
require __DIR__ . '/../classes/Core/PublicationArtifactDocument.php';

use APP\plugins\generic\studioIntegration\classes\Core\PublicationArtifactDocument;

function canonical(mixed $value): string
{
    if ($value === null) return 'null';
    if (is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) throw new RuntimeException('encode failed');
        return $encoded;
    }
    if (!is_array($value)) throw new RuntimeException('unsupported canonical value');
    if (array_is_list($value)) {
        return '[' . implode(',', array_map('canonical', $value)) . ']';
    }
    ksort($value, SORT_STRING);
    $parts = [];
    foreach ($value as $key => $item) {
        $parts[] = json_encode((string)$key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . ':' . canonical($item);
    }
    return '{' . implode(',', $parts) . '}';
}

function buildManifest(
    string $format,
    string $mediaType,
    string $fileName,
    string $bytes,
    string $manuscriptId = 'manuscript-1'
): array {
    $output = [
        'format' => $format,
        'mediaType' => $mediaType,
        'fileName' => $fileName,
        'byteLength' => strlen($bytes),
        'digest' => ['algorithm' => 'sha256', 'value' => hash('sha256', $bytes)],
    ];
    $manifest = [
        'model' => 'omi-publication-build',
        'version' => '0.1.0',
        'manuscript' => [
            'id' => $manuscriptId,
            'revisionId' => 'revision-1',
            'stateDigest' => [
                'algorithm' => 'sha256',
                'value' => str_repeat('1', 64),
                'canonicalization' => 'omi-manuscript-state-json-v1',
            ],
        ],
        'profile' => [
            'id' => 'default',
            'version' => '1.0.0',
            'digest' => [
                'algorithm' => 'sha256',
                'value' => str_repeat('2', 64),
                'canonicalization' => 'omi-publication-profile-json-v1',
            ],
        ],
        'output' => $output,
        ...(($format === 'pdf-print' || $format === 'pdf-interactive') ? [
            'rendererInput' => [
                'mediaType' => 'text/html;charset=utf-8',
                'byteLength' => 31,
                'digest' => [
                    'algorithm' => 'sha256',
                    'value' => hash('sha256', '<html><body>PDF</body></html>'),
                ],
            ],
        ] : []),
        'generator' => [
            'application' => 'open-manuscript-studio',
            'applicationVersion' => '0.2.0-beta.1',
            'applicationBuild' => '1030',
            'applicationCommit' => str_repeat('a', 40),
            'renderer' => $format === 'pdf-print' || $format === 'pdf-interactive'
                ? 'vivliostyle-cli'
                : 'open-manuscript-studio',
            'rendererVersion' => $format === 'pdf-print' || $format === 'pdf-interactive'
                ? '11.0.4'
                : '0.2.0-beta.1',
        ],
    ];
    $identity = $manifest;
    $manifest['id'] = 'urn:omi:publication-build:sha256:' . hash('sha256', canonical($identity));
    $manifest['createdAt'] = '2026-09-18T11:30:00.000Z';

    return [
        'model' => $manifest['model'],
        'version' => $manifest['version'],
        'id' => $manifest['id'],
        'createdAt' => $manifest['createdAt'],
        'manuscript' => $manifest['manuscript'],
        'profile' => $manifest['profile'],
        'output' => $manifest['output'],
        ...(isset($manifest['rendererInput']) ? ['rendererInput' => $manifest['rendererInput']] : []),
        'generator' => $manifest['generator'],
    ];
}

function expectInvalid(callable $callback, string $message): void
{
    try {
        $callback();
        throw new RuntimeException($message);
    } catch (InvalidArgumentException $expected) {
    }
}

$html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Book</title><style>body{font-family:serif}</style></head><body><h1>Book</h1><p>Text</p></body></html>';
$htmlBuild = buildManifest('html', 'text/html;charset=utf-8', 'book.html', $html);
$htmlResult = PublicationArtifactDocument::validateTransfer(
    'html',
    'text/html;charset=utf-8',
    'book.html',
    base64_encode($html),
    $htmlBuild,
    'manuscript-1'
);
if ($htmlResult['sha256'] !== hash('sha256', $html) || !$htmlResult['buildId']) {
    throw new RuntimeException('HTML artifact provenance verification failed');
}

$jats = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
    . '<!DOCTYPE article SYSTEM "https://jats.nlm.nih.gov/articleauthoring/1.4/JATS-articleauthoring1-4-mathml3.dtd">' . "\n"
    . '<article dtd-version="1.4" xml:lang="en"><front><article-meta><title-group><article-title>Study</article-title></title-group></article-meta></front><body><p>Text</p></body></article>';
$jatsBuild = buildManifest('jats', 'application/xml', 'study.jats.xml', $jats);
PublicationArtifactDocument::validateTransfer(
    'jats',
    'application/xml',
    'study.jats.xml',
    base64_encode($jats),
    $jatsBuild,
    'manuscript-1'
);

$pdf = "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
$pdfBuild = buildManifest('pdf-print', 'application/pdf', 'book.pdf', $pdf);
PublicationArtifactDocument::validateTransfer(
    'pdf-print',
    'application/pdf',
    'book.pdf',
    base64_encode($pdf),
    $pdfBuild,
    'manuscript-1'
);

$interactiveBuild = buildManifest('pdf-interactive', 'application/pdf', 'book-interactive.pdf', $pdf);
PublicationArtifactDocument::validateTransfer(
    'pdf-interactive',
    'application/pdf',
    'book-interactive.pdf',
    base64_encode($pdf),
    $interactiveBuild,
    'manuscript-1'
);

$tampered = $htmlBuild;
$tampered['output']['digest']['value'] = str_repeat('0', 64);
expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'html',
        'text/html;charset=utf-8',
        'book.html',
        base64_encode($html),
        $tampered,
        'manuscript-1'
    ),
    'Tampered artifact digest accepted'
);

$tamperedId = $htmlBuild;
$tamperedId['id'] = 'urn:omi:publication-build:sha256:' . str_repeat('f', 64);
expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'html',
        'text/html;charset=utf-8',
        'book.html',
        base64_encode($html),
        $tamperedId,
        'manuscript-1'
    ),
    'Tampered build id accepted'
);

expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'html',
        'text/html;charset=utf-8',
        'book.html',
        base64_encode(str_replace('<p>Text</p>', '<p>Changed</p>', $html)),
        $htmlBuild,
        'manuscript-1'
    ),
    'Changed artifact bytes accepted'
);

expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'html',
        'text/html',
        '../book.html',
        base64_encode($html),
        $htmlBuild,
        'manuscript-1'
    ),
    'Unsafe filename accepted'
);

$unsafeJats = str_replace(
    '<!DOCTYPE article SYSTEM "https://jats.nlm.nih.gov/articleauthoring/1.4/JATS-articleauthoring1-4-mathml3.dtd">',
    '<!DOCTYPE article SYSTEM "https://example.test/evil.dtd">',
    $jats
);
$unsafeJatsBuild = buildManifest('jats', 'application/xml', 'study.jats.xml', $unsafeJats);
expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'jats',
        'application/xml',
        'study.jats.xml',
        base64_encode($unsafeJats),
        $unsafeJatsBuild,
        'manuscript-1'
    ),
    'Unexpected JATS DTD accepted'
);

$brokenPdf = "%PDF-1.7\nno eof";
$brokenPdfBuild = buildManifest('pdf-print', 'application/pdf', 'broken.pdf', $brokenPdf);
expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'pdf-print',
        'application/pdf',
        'broken.pdf',
        base64_encode($brokenPdf),
        $brokenPdfBuild,
        'manuscript-1'
    ),
    'Incomplete PDF accepted'
);

if (
    PublicationArtifactDocument::path('book', 'hu', 'jats') ===
        PublicationArtifactDocument::path('book', 'en', 'jats') ||
    PublicationArtifactDocument::path('book', 'hu', 'jats') ===
        PublicationArtifactDocument::path('book', 'hu', 'pdf-print')
) {
    throw new RuntimeException('Publication artifact format identity is unstable');
}

$formats = PublicationArtifactDocument::formats(false);
$htmlFormat = array_values(array_filter(
    $formats,
    fn(array $item): bool => $item['id'] === 'html'
))[0] ?? null;
if (!$htmlFormat || $htmlFormat['available'] !== false) {
    throw new RuntimeException('HTML reader availability was not reflected in capabilities');
}

function epubFixture(bool $active = false, bool $rich = false, bool $broken = false): string
{
    $tmp = tmpfile();
    $zip = new ZipArchive();
    $zip->open(stream_get_meta_data($tmp)['uri'], ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $entries = [
        'mimetype' => 'application/epub+zip',
        'META-INF/container.xml' => '<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="EPUB/package.opf" media-type="application/oebps-package+xml"/></rootfiles></container>',
        'EPUB/package.opf' => '<package xmlns="http://www.idpf.org/2007/opf" version="3.0"><manifest><item id="article" href="article.xhtml" media-type="application/xhtml+xml"/><item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/><item id="css" href="styles.css" media-type="text/css"/></manifest><spine><itemref idref="article"/></spine></package>',
        'EPUB/nav.xhtml' => '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>Contents</title></head><body><nav><ol><li><a href="article.xhtml#sec-one">One</a></li></ol></nav></body></html>',
        'EPUB/article.xhtml' => '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>Book</title></head><body><section id="sec-one"><p>Text</p></section>' . ($rich ? '<p><em>Emphasis</em><sup><a role="doc-noteref" href="#note-one">1</a></sup></p><table><tbody><tr><td>Data</td></tr></tbody></table><ol><li id="note-one">Note</li></ol>' : '') . ($broken ? '<a href="#missing">Broken</a>' : '') . ($active ? '<script>bad()</script>' : '') . '</body></html>',
        'EPUB/styles.css' => 'body{font-family:serif}',
    ];
    foreach ($entries as $name => $value) {
        $zip->addFromString($name, $value);
        $zip->setCompressionName($name, ZipArchive::CM_STORE);
    }
    $zip->close();
    $bytes = file_get_contents(stream_get_meta_data($tmp)['uri']);
    fclose($tmp);
    return $bytes;
}

$epub = epubFixture();
$epubBuild = buildManifest('epub', 'application/epub+zip', 'book.epub', $epub);
PublicationArtifactDocument::validateTransfer('epub', 'application/epub+zip', 'book.epub', base64_encode($epub), $epubBuild, 'manuscript-1');
$richEpub = epubFixture(false, true);
PublicationArtifactDocument::validateTransfer('epub', 'application/epub+zip', 'rich.epub', base64_encode($richEpub),
    buildManifest('epub', 'application/epub+zip', 'rich.epub', $richEpub), 'manuscript-1');
$brokenEpub = epubFixture(false, true, true);
expectInvalid(fn() => PublicationArtifactDocument::validateTransfer('epub', 'application/epub+zip', 'broken.epub', base64_encode($brokenEpub),
    buildManifest('epub', 'application/epub+zip', 'broken.epub', $brokenEpub), 'manuscript-1'), 'Broken internal EPUB link accepted');
$activeEpub = epubFixture(true);
expectInvalid(fn() => PublicationArtifactDocument::validateTransfer('epub', 'application/epub+zip', 'book.epub', base64_encode($activeEpub),
    buildManifest('epub', 'application/epub+zip', 'book.epub', $activeEpub), 'manuscript-1'), 'Active EPUB accepted');
expectInvalid(fn() => PublicationArtifactDocument::validateTransfer('epub', 'application/epub+zip', 'book.epub', base64_encode($pdf),
    buildManifest('epub', 'application/epub+zip', 'book.epub', $pdf), 'manuscript-1'), 'Non-EPUB accepted');
function chapterEpubFixture(string $fault = ''): string
{
    $tmp = tmpfile();
    $zip = new ZipArchive();
    $zip->open(stream_get_meta_data($tmp)['uri'], ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $xhtml = static fn(string $body): string => '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>Book</title></head><body>' . $body . '</body></html>';
    $entries = [
        'mimetype' => 'application/epub+zip',
        'META-INF/container.xml' => '<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="EPUB/package.opf" media-type="application/oebps-package+xml"/></rootfiles></container>',
        'EPUB/package.opf' => '<package xmlns="http://www.idpf.org/2007/opf" version="3.0"><manifest><item id="article" href="article.xhtml" media-type="application/xhtml+xml"/><item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/><item id="css" href="styles.css" media-type="text/css"/><item id="chapter-1" href="chapter-1.xhtml" media-type="application/xhtml+xml"/><item id="chapter-2" href="chapter-2.xhtml" media-type="application/xhtml+xml"/><item id="back" href="back.xhtml" media-type="application/xhtml+xml"/><item id="image-1" href="images/image-1.png" media-type="image/png" properties="cover-image"/></manifest><spine><itemref idref="article"/>' . ($fault === 'spine' ? '<itemref idref="chapter-2"/><itemref idref="chapter-1"/>' : '<itemref idref="chapter-1"/><itemref idref="chapter-2"/>') . '<itemref idref="back"/></spine></package>',
        'EPUB/nav.xhtml' => $xhtml('<nav><ol><li><a href="chapter-1.xhtml#sec-one">One</a></li><li><a href="chapter-2.xhtml#sec-two">Two</a></li></ol></nav>'),
        'EPUB/article.xhtml' => $xhtml('<h1>Book</h1><img src="images/image-1.png" alt="Cover"/>'),
        'EPUB/chapter-1.xhtml' => $xhtml('<section id="sec-one"><p id="ref-one">Text <a href="back.xhtml#note-one">1</a></p><p><a href="chapter-2.xhtml#sec-two">See chapter two</a></p></section>'),
        'EPUB/chapter-2.xhtml' => $xhtml('<section id="sec-two"><p>Second</p>' . ($fault === 'script' ? '<script>bad()</script>' : '') . '</section>'),
        'EPUB/back.xhtml' => $xhtml('<ol><li id="note-one">Note <a href="' . ($fault === 'wrong-document' ? 'chapter-2.xhtml#ref-one' : ($fault === 'traversal' ? '../chapter-1.xhtml#ref-one' : 'chapter-1.xhtml#ref-one')) . '">Back</a></li></ol>'),
        'EPUB/styles.css' => 'body{font-family:serif}',
        'EPUB/images/image-1.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII=', true),
    ];
    if ($fault === 'extra') $entries['EPUB/extra.xhtml'] = $xhtml('<p>Not manifested</p>');
    if ($fault === 'missing') unset($entries['EPUB/chapter-2.xhtml']);
    foreach ($entries as $name => $value) {
        $zip->addFromString($name, $value);
        $zip->setCompressionName($name, ZipArchive::CM_STORE);
    }
    $zip->close();
    $bytes = file_get_contents(stream_get_meta_data($tmp)['uri']);
    fclose($tmp);
    return $bytes;
}
$chapterEpub = chapterEpubFixture();
PublicationArtifactDocument::validateTransfer('epub', 'application/epub+zip', 'chapters.epub', base64_encode($chapterEpub),
    buildManifest('epub', 'application/epub+zip', 'chapters.epub', $chapterEpub), 'manuscript-1');
foreach (['spine', 'script', 'wrong-document', 'traversal', 'extra', 'missing'] as $fault) {
    $bad = chapterEpubFixture($fault);
    expectInvalid(fn() => PublicationArtifactDocument::validateTransfer('epub', 'application/epub+zip', 'chapters.epub', base64_encode($bad),
        buildManifest('epub', 'application/epub+zip', 'chapters.epub', $bad), 'manuscript-1'), 'Unsafe chapter EPUB accepted: ' . $fault);
}
echo "Publication artifact document checks passed\n";
