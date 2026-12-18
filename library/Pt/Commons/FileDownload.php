<?php

/**
 * Sends a file to the browser and ends the request. Used by /dl/ and
 * /temporary/.
 *
 * The file goes straight out with readfile() and no output buffer, so a large
 * ZIP never sits in PHP's memory. The request ends after it: anything Zend
 * added afterwards would be appended to the download.
 *
 * The Content-Type comes from the file's extension, never from its content,
 * and only PDFs and images open in the browser. Everything else is saved as a
 * file. Many of these files come from users, so HTML hidden inside an allowed
 * type (a .txt or .csv holding a <script>) must never be rendered on this site.
 */
final class Pt_Commons_FileDownload
{
    public const INLINE_TYPES = [
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
    ];

    public const ATTACHMENT_TYPES = [
        'csv' => 'text/csv',
        'txt' => 'text/plain',
        'zip' => 'application/zip',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
    ];

    /** The headers for a file, by its extension. @return list<string> */
    public static function headers(string $file): array
    {
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $inline = isset(self::INLINE_TYPES[$extension]);
        $type = self::INLINE_TYPES[$extension] ?? self::ATTACHMENT_TYPES[$extension] ?? 'application/octet-stream';
        $name = basename($file);
        $asciiName = str_replace(['"', '\\', "\r", "\n"], '', $name);

        $headers = [
            'Content-Type: ' . $type,
            'Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
                . '; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($name),
            'X-Content-Type-Options: nosniff',
        ];
        // Chrome refuses to show a PDF under a sandbox policy, so PDFs rely on the
        // fixed type and nosniff above. Every other response is sandboxed as well.
        if ($extension !== 'pdf') {
            $headers[] = 'Content-Security-Policy: sandbox';
        }
        $headers[] = 'Expires: 0';
        $headers[] = 'Cache-Control: must-revalidate, post-check=0, pre-check=0';
        $headers[] = 'Pragma: public';
        $headers[] = 'Content-Length: ' . filesize($file);

        return $headers;
    }

    public static function send(string $file): never
    {
        if (Zend_Session::isStarted()) {
            Zend_Session::writeClose();
        }
        // A buffer that refuses to close ends the loop rather than spinning
        while (ob_get_level() > 0 && ob_end_clean()) {
        }
        foreach (self::headers($file) as $header) {
            header($header);
        }
        readfile($file);
        exit;
    }
}
