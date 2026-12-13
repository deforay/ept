<?php

declare(strict_types=1);

// Checks that Pt_Reports_BasePdf never lets TCPDF fetch a URL for an image,
// still draws local files and image data, and that TCPDF follows no redirects.
// TCPDF 6 follows redirects when it fetches a URL (GHSA-w76r-cf73-c2vx).
// Needs no database.
// Run: php tests/pdf-local-images.php

require_once __DIR__ . '/../constants.php';
require_once __DIR__ . '/../vendor/autoload.php';
set_include_path(__DIR__ . '/../library' . PATH_SEPARATOR . get_include_path());
require_once __DIR__ . '/../library/Pt/Commons/LoggerUtility.php';
require_once __DIR__ . '/../library/Pt/Reports/BasePdf.php';

const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

$failures = 0;

function check(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: $message\n");
    }
}

function pdfWithPage(): Pt_Reports_BasePdf
{
    $pdf = new Pt_Reports_BasePdf();
    $pdf->setCompression(false);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->AddPage();
    return $pdf;
}

function imageCount(string $pdf): int
{
    return preg_match_all('~/Subtype\s*/Image~', $pdf);
}

$svg = fn (string $address): string => '@<svg xmlns="http://www.w3.org/2000/svg"'
    . ' xmlns:xlink="http://www.w3.org/1999/xlink" width="10" height="10">'
    . '<image xlink:href="http://' . $address . '/image.png" x="0" y="0" width="10" height="10"/></svg>';

$remoteDraws = [
    'Image() with a URL' => fn (Pt_Reports_BasePdf $pdf, string $a) => $pdf->Image("http://$a/logo.png", 10, 10, 15),
    'Image() with an external stream' => fn (Pt_Reports_BasePdf $pdf, string $a) => $pdf->Image("*http://$a/logo.png", 10, 10, 15),
    'Image() with an FTP URL' => fn (Pt_Reports_BasePdf $pdf, string $a) => $pdf->Image("ftp://$a/logo.png", 10, 10, 15),
    'Image() with a scheme-relative URL' => fn (Pt_Reports_BasePdf $pdf, string $a) => $pdf->Image("//$a/logo.png", 10, 10, 15),
    'ImageSVG() with a URL' => fn (Pt_Reports_BasePdf $pdf, string $a) => $pdf->ImageSVG("http://$a/logo.svg", 10, 10),
    'ImageSVG() with SVG that references a URL' => fn (Pt_Reports_BasePdf $pdf, string $a) => $pdf->ImageSVG($svg($a)),
    'ImageEps() with a URL' => fn (Pt_Reports_BasePdf $pdf, string $a) => $pdf->ImageEps("http://$a/logo.eps", 10, 10),
];

foreach ($remoteDraws as $name => $draw) {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($server, false);
    $pdf = pdfWithPage();
    @$draw($pdf, $address);
    $connection = @stream_socket_accept($server, 0);
    fclose($server);
    check($connection === false, "$name: TCPDF tried to fetch the URL");
    check(imageCount($pdf->Output('', 'S')) === 0, "$name: an image was drawn");
}

// TCPDF reads an empty file as unreadable, then tries a URL on the SCRIPT_URI
// host. Its reader caches every file it tries, so an empty cache shows it never
// reached for the URL.
$empty = tempnam(sys_get_temp_dir(), 'ept-pdf-empty') . '.png';
file_put_contents($empty, '');
$pdf = pdfWithPage();
check($pdf->Image($empty, 10, 10, 15, 15) === false, 'an empty local file is refused');
$cache = new ReflectionProperty(TCPDF::class, 'fileContentCache');
check($cache->getValue($pdf) === [], 'an empty local file is not retried as a URL');
unlink($empty);

// TCPDF's own reader treats a file it cannot read, or a file whose content is
// "0", as missing. It then retries other paths: the file under DOCUMENT_ROOT,
// and the file as a URL on the SCRIPT_URI host (always port 80, so a test
// cannot listen for it). Both retries share one loop, so a reader that never
// reaches the DOCUMENT_ROOT copy never reaches the URL either.
$read = new ReflectionMethod(Pt_Reports_BasePdf::class, 'getCachedFileContents');
$parentRead = fn (string $file) => TCPDF_STATIC::fileGetContents($file);
$docRoot = sys_get_temp_dir() . '/ept-pdf-docroot-' . bin2hex(random_bytes(4));
$zero = tempnam(sys_get_temp_dir(), 'ept-pdf-zero') . '.png';
file_put_contents($zero, '0');
$unreadable = tempnam(sys_get_temp_dir(), 'ept-pdf-unreadable') . '.png';
file_put_contents($unreadable, base64_decode(PNG));
chmod($unreadable, 0);
foreach (['a file containing "0"' => $zero, 'an unreadable file' => $unreadable] as $name => $file) {
    $decoy = $docRoot . $file;
    is_dir(dirname($decoy)) || mkdir(dirname($decoy), 0777, true);
    file_put_contents($decoy, 'DECOY');
    $_SERVER['DOCUMENT_ROOT'] = $docRoot;
    check($parentRead($file) === 'DECOY', "$name: TCPDF's own reader no longer retries (the test needs updating)");
    check($read->invoke(pdfWithPage(), $file) !== 'DECOY', "$name: the reader retried another path");
    unset($_SERVER['DOCUMENT_ROOT']);
}
check($read->invoke(pdfWithPage(), $zero) === '0', 'a file containing "0" is read as it is');

// Every file TCPDF reads goes through the reader, not only images. A remote
// path given to it directly is refused, so nothing connects.
foreach ([
    'a URL' => fn (string $a) => "http://$a/style.css",
    'a "//host" path' => fn (string $a) => "//$a/style.css",
    'a "*" external stream' => fn (string $a) => "*http://$a/style.css",
] as $name => $path) {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $result = @$read->invoke(pdfWithPage(), $path(stream_socket_get_name($server, false)));
    $connection = @stream_socket_accept($server, 0);
    fclose($server);
    check($result === false, "the reader returned content for $name");
    check($connection === false, "the reader fetched $name");
}
chmod($unreadable, 0600);
unlink($zero);
unlink($unreadable);
exec('rm -rf ' . escapeshellarg($docRoot));

// TCPDF checks an attachment path, and an annotation's icon, with curl
// before any reader runs. A remote one is refused before TCPDF sees it.
$attachments = [
    'Annotation() with a remote attachment' => fn (Pt_Reports_BasePdf $pdf, string $a) => $pdf->Annotation(10, 10, 5, 5, 'file', ['Subtype' => 'FileAttachment', 'FS' => "http://$a/report.pdf"]),
    'Annotation() with a remote sound' => fn (Pt_Reports_BasePdf $pdf, string $a) => $pdf->Annotation(10, 10, 5, 5, 'sound', ['Subtype' => 'Sound', 'FS' => "http://$a/sound.wav"]),
    'Annotation() with a remote icon' => fn (Pt_Reports_BasePdf $pdf, string $a) => $pdf->Annotation(10, 10, 5, 5, 'icon', ['Subtype' => 'Widget', 'mk' => ['i' => "http://$a/icon.png"]]),
    'EmbedFile() with a remote file' => fn (Pt_Reports_BasePdf $pdf, string $a) => $pdf->EmbedFile(['Subtype' => 'FileAttachment', 'FS' => "http://$a/report.pdf"]),
];
foreach ($attachments as $name => $attach) {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $pdf = pdfWithPage();
    @$attach($pdf, stream_socket_get_name($server, false));
    $output = $pdf->Output('', 'S');
    $connection = @stream_socket_accept($server, 0);
    fclose($server);
    check($connection === false, "$name: TCPDF fetched the URL");
    check(!str_contains($output, '/EmbeddedFile'), "$name: a file was embedded");
    if ($connection !== false) {
        // Each fetch waits for TCPDF's 30-second curl timeout
        break;
    }
}
$attachment = tempnam(sys_get_temp_dir(), 'ept-pdf-attachment') . '.txt';
file_put_contents($attachment, 'local attachment');
$pdf = pdfWithPage();
$pdf->EmbedFile(['Subtype' => 'FileAttachment', 'FS' => $attachment]);
check(str_contains($pdf->Output('', 'S'), '/EmbeddedFile'), 'a local attachment is still embedded');
unlink($attachment);

$local = tempnam(sys_get_temp_dir(), 'ept-pdf-local') . '.png';
file_put_contents($local, base64_decode(PNG));
// Each source gets its own PDF: TCPDF stores an identical image only once.
foreach (['a local file' => $local, 'image data' => '@' . base64_decode(PNG)] as $name => $source) {
    $pdf = pdfWithPage();
    $pdf->Image($source, 10, 10, 15);
    check(imageCount($pdf->Output('', 'S')) > 0, "$name is still drawn");
}
unlink($local);

check(defined('K_CURLOPTS'), 'K_CURLOPTS is defined');
check((K_CURLOPTS[CURLOPT_FOLLOWLOCATION] ?? null) === false, 'TCPDF follows no redirects');
check((K_CURLOPTS[CURLOPT_MAXREDIRS] ?? null) === 0, 'TCPDF allows no redirects');

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed\n");
    exit(1);
}
echo "pdf-local-images: all checks passed\n";
