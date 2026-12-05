<?php

/**
 * The one way an uploaded file is accepted and stored.
 *
 * Every upload, whatever form it comes from and wherever it lands, goes
 * through the same steps:
 *
 *   1. It must be a real, complete upload (UPLOAD_ERR_OK, is_uploaded_file).
 *   2. Its extension must be one the caller allows (see the kind constants).
 *   3. Its content, as finfo reads it, must fit that extension. Markup and
 *      scripts (HTML, SVG, XML, JavaScript, PHP, shell) are refused for every
 *      kind, and an image must also open as an image of the same type.
 *   4. It is stored under a name the server chooses: random by default, or a
 *      fixed base name the caller gives. The extension always comes from the
 *      checked list, never from the uploaded file's name.
 *
 * Usage:
 *
 *   $file = Pt_Commons_Upload::fromFiles('logo');            // one file
 *   $file = Pt_Commons_Upload::fromFiles('attachment', $i);  // one of many
 *   $name = Pt_Commons_Upload::store($file, $folder, Pt_Commons_Upload::IMAGES, null, $error);
 *   if ($name === null) { ...show $error... }
 *
 * Files that must not be reachable from the web (imports, attachments) belong
 * in privateFolder(), not under public/.
 */
final class Pt_Commons_Upload
{
    public const IMAGES = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    public const PDF = ['pdf'];
    public const SPREADSHEETS = ['xls', 'xlsx', 'csv'];
    public const DOCUMENTS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'odt', 'ods', 'ppt', 'pptx'];

    // What finfo may report for each extension. Office files appear under
    // several names depending on the libmagic version, so each lists them all.
    private const OOXML = ['application/zip', 'application/octet-stream'];
    private const OLE = ['application/CDFV2', 'application/x-ole-storage', 'application/octet-stream'];
    private const MIME_TYPES = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'pdf' => ['application/pdf'],
        'txt' => ['text/plain'],
        'csv' => ['text/plain', 'text/csv', 'application/csv', 'text/x-csv'],
        'doc' => ['application/msword', ...self::OLE],
        'xls' => ['application/vnd.ms-excel', ...self::OLE],
        'ppt' => ['application/vnd.ms-powerpoint', ...self::OLE],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', ...self::OOXML],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', ...self::OOXML],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', ...self::OOXML],
        'odt' => ['application/vnd.oasis.opendocument.text', ...self::OOXML],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet', ...self::OOXML],
        'zip' => ['application/zip', 'application/x-zip-compressed'],
        'json' => ['application/json', 'text/plain'],
    ];

    // Content that could run in a browser or on the server. Never accepted.
    private const NEVER = [
        'text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml',
        'text/javascript', 'application/javascript', 'text/x-php', 'application/x-php',
        'application/x-httpd-php', 'text/x-shellscript', 'text/x-python', 'text/x-perl',
    ];

    private const IMAGE_TYPES = [
        'jpg' => IMAGETYPE_JPEG,
        'jpeg' => IMAGETYPE_JPEG,
        'png' => IMAGETYPE_PNG,
        'gif' => IMAGETYPE_GIF,
        'webp' => IMAGETYPE_WEBP,
    ];

    /**
     * One file from $_FILES as a flat array, or null when the field is empty.
     * $index picks one file of a multi-file field (name="x[]"). $subKey reaches
     * one level deeper, for fields named like x[files][].
     */
    public static function fromFiles(string $field, int|string|null $index = null, ?string $subKey = null): ?array
    {
        $raw = $_FILES[$field] ?? null;
        if (!is_array($raw)) {
            return null;
        }
        $file = [];
        foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $key) {
            $value = $raw[$key] ?? null;
            if ($subKey !== null) {
                $value = is_array($value) ? ($value[$subKey] ?? null) : null;
            }
            if ($index !== null) {
                $value = is_array($value) ? ($value[$index] ?? null) : null;
            }
            $file[$key] = $value;
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || (string) ($file['name'] ?? '') === '') {
            return null;
        }
        return $file;
    }

    /**
     * Why a file would be refused, translated and ready to show, or null when
     * the file is acceptable.
     */
    public static function check(?array $file, array $allowedExtensions): ?string
    {
        if ($file === null || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            return Pt_Commons_TranslateUtility::safeTranslate('The file did not upload completely. Please try again.');
        }
        $extension = self::extension((string) $file['name']);
        if (!in_array($extension, $allowedExtensions, true) || !isset(self::MIME_TYPES[$extension])) {
            return Pt_Commons_TranslateUtility::safeTranslate('This file type is not allowed.');
        }
        return self::contentProblem((string) $file['tmp_name'], $extension, $allowedExtensions);
    }

    /**
     * Check and store a file. Returns the stored file name (no folder), or null
     * with the reason in $error. $baseName fixes the name without extension,
     * for files that are always replaced in place, such as a site logo.
     */
    public static function store(?array $file, string $folder, array $allowedExtensions, ?string $baseName = null, ?string &$error = null): ?string
    {
        $error = self::check($file, $allowedExtensions);
        if ($error !== null) {
            return null;
        }
        if (!is_dir($folder) && !mkdir($folder, 0755, true) && !is_dir($folder)) {
            $error = Pt_Commons_TranslateUtility::safeTranslate('The file could not be saved on the server.');
            return null;
        }
        $extension = self::knownExtension(self::extension((string) $file['name']));
        if (isset(self::IMAGE_TYPES[$extension])) {
            $extension = self::realImageExtension((string) $file['tmp_name']) ?? $extension;
        }
        $baseName = $baseName !== null ? preg_replace('/[^A-Za-z0-9_-]/', '-', $baseName) : '';
        $storedName = ($baseName !== '' ? $baseName : bin2hex(random_bytes(10))) . '.' . $extension;
        $target = rtrim($folder, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $storedName;
        $source = self::uploadedTempPath((string) $file['tmp_name']);
        if ($source === null || !move_uploaded_file($source, $target)) {
            $error = Pt_Commons_TranslateUtility::safeTranslate('The file could not be saved on the server.');
            return null;
        }
        return $storedName;
    }

    /**
     * Store an import spreadsheet (XLS, XLSX or CSV) in the private imports
     * folder and return its full path, or null with the reason in $error.
     * Imports hold contact details, so the caller deletes the file once it is
     * read, and any file left by an abandoned preview is removed after a day.
     */
    public static function storeImport(string $field = 'fileName', ?string &$error = null): ?string
    {
        $folder = self::privateFolder('imports');
        foreach (glob($folder . DIRECTORY_SEPARATOR . '*') ?: [] as $old) {
            if (is_file($old) && filemtime($old) < time() - 86400) {
                @unlink($old);
            }
        }
        $name = self::store(self::fromFiles($field), $folder, self::SPREADSHEETS, null, $error);
        return $name === null ? null : $folder . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * A folder outside the web root for uploads nobody should be able to
     * fetch by URL, such as imports and message attachments.
     */
    public static function privateFolder(string $name): string
    {
        return DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . preg_replace('/[^A-Za-z0-9_-]/', '-', $name);
    }

    public static function extension(string $fileName): string
    {
        return strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    }

    /**
     * The extension as written in MIME_TYPES, so the stored name never carries
     * text from the uploaded file's name. check() has already refused any
     * extension that is not listed.
     */
    private static function knownExtension(string $extension): string
    {
        foreach (array_keys(self::MIME_TYPES) as $known) {
            if ($known === $extension) {
                return $known;
            }
        }
        return 'bin';
    }

    /**
     * The upload's temporary file, rebuilt from PHP's upload folder and the
     * temporary name's letters and digits, so nothing from the request names
     * the file that is moved. Null if that is not the file PHP received.
     */
    private static function uploadedTempPath(string $tmpName): ?string
    {
        $configured = (string) (ini_get('upload_tmp_dir') ?: sys_get_temp_dir());
        $folder = rtrim(realpath($configured) ?: $configured, DIRECTORY_SEPARATOR);
        $path = $folder . DIRECTORY_SEPARATOR . preg_replace('/[^A-Za-z0-9]/', '', basename($tmpName));
        return $path === $tmpName && is_uploaded_file($path) ? $path : null;
    }

    private static function contentProblem(string $path, string $extension, array $allowedExtensions = []): ?string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if ($mime === false || in_array($mime, self::NEVER, true)) {
            return Pt_Commons_TranslateUtility::safeTranslate('The file content does not match its type. Please upload the original file.');
        }
        // An image saved from the web often carries the wrong extension. Any
        // real image of an allowed type is fine; store() names it by its type.
        if (isset(self::IMAGE_TYPES[$extension])) {
            $real = self::realImageExtension($path);
            return $real !== null && in_array($real, $allowedExtensions ?: [$extension], true)
                ? null
                : Pt_Commons_TranslateUtility::safeTranslate('The file content does not match its type. Please upload the original file.');
        }
        if (!in_array($mime, self::MIME_TYPES[$extension], true)) {
            return Pt_Commons_TranslateUtility::safeTranslate('The file content does not match its type. Please upload the original file.');
        }
        return null;
    }

    /** The extension that matches an image's real type, or null if it is not an allowed image. */
    private static function realImageExtension(string $path): ?string
    {
        $info = @getimagesize($path);
        if ($info === false) {
            return null;
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        foreach (self::IMAGE_TYPES as $ext => $type) {
            if ($type === $info[2] && in_array($mime, self::MIME_TYPES[$ext], true)) {
                return $ext === 'jpeg' ? 'jpg' : $ext;
            }
        }
        return null;
    }
}
