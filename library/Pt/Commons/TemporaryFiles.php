<?php

/**
 * Who may download a file from public/temporary.
 *
 * The exports in public/temporary hold participant lists, results and
 * passwords. Their names are times, which can be guessed. Apache used to
 * serve them to anyone. public/.htaccess now sends every /temporary/ address
 * to index.php, and TemporaryController serves a file only when isGranted()
 * says yes:
 *
 * - A signed-in admin may download any file.
 * - Anyone else may download only a file this browser session was given.
 *
 * A session is given a file when a response names it. Every export page asks
 * for the file over AJAX, gets its name back, then opens /temporary/<name>.
 * Pt_Commons_HttpResponse passes each response body to grantFromBody(), which
 * records the name when the body is the name alone or a JSON object whose
 * `file` or `fileName` holds it. A redirect does not pass through there, so an
 * action that redirects to /temporary/ calls grant() itself.
 *
 * A grant holds for GRANT_SECONDS, for the account signed in when it was made,
 * and for the file as it was then. Export names are times to the second, so
 * two people can write the same name. A file written again after the grant is
 * someone else's, and is refused.
 */
final class Pt_Commons_TemporaryFiles
{
    /** Files a session may hold. The oldest go first. */
    public const MAX_FILES = 200;

    /** How long a grant lasts. Exports are opened as soon as they are made. */
    public const GRANT_SECONDS = 3600;

    /** A longer body is a page, not a file name. */
    public const MAX_BODY_BYTES = 4096;

    private const JSON_KEYS = ['file', 'fileName'];

    /** The export folder. Tests point it at a scratch folder. */
    public static ?string $folder = null;

    /**
     * The path of an existing file under TEMP_UPLOAD_PATH, relative to it, or
     * null. Accepts the name alone, a sub-folder path, or a /temporary/ address.
     * Refuses a hidden file, a PHP file and anything outside the folder.
     */
    public static function resolve(string $name): ?string
    {
        $name = trim($name);
        if (str_starts_with($name, '/temporary/')) {
            $name = substr($name, strlen('/temporary/'));
        }
        $name = ltrim($name, '/');
        if ($name === '' || str_contains($name, "\0") || strlen($name) > 1024) {
            return null;
        }
        $base = realpath(self::$folder ?? TEMP_UPLOAD_PATH);
        if ($base === false) {
            return null;
        }
        $real = realpath($base . DIRECTORY_SEPARATOR . $name);
        if ($real === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_file($real)) {
            return null;
        }
        $relative = substr($real, strlen($base) + 1);
        foreach (explode(DIRECTORY_SEPARATOR, $relative) as $part) {
            if (str_starts_with($part, '.')) {
                return null;
            }
        }
        if (preg_match('/\.(php\d?|phtml|phar)$/i', $relative)) {
            return null;
        }

        return $relative;
    }

    /** Lets this session download the file a response named. */
    public static function grant(string $name): void
    {
        $relative = self::resolve($name);
        // An admin may have every file already
        if ($relative === null || session_status() !== PHP_SESSION_ACTIVE || self::isAdmin()) {
            return;
        }
        $files = $_SESSION[self::class] ?? [];
        if (!is_array($files)) {
            $files = [];
        }
        unset($files[$relative]);
        $files[$relative] = ['at' => time(), 'owner' => self::owner(), 'file' => self::fileStamp($relative)];
        $_SESSION[self::class] = array_slice($files, -self::MAX_FILES, null, true);
    }

    /** Grants the file a short response body names, if it names one. */
    public static function grantFromBody(string $body): void
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            return;
        }
        foreach (self::namesIn($body) as $name) {
            self::grant($name);
        }
    }

    /**
     * The file names a response body may carry: the trimmed body, and the
     * `file` and `fileName` strings of a JSON object.
     *
     * @return list<string>
     */
    public static function namesIn(string $body): array
    {
        $body = trim($body);
        if ($body === '') {
            return [];
        }
        if (!str_starts_with($body, '{')) {
            return [$body];
        }
        $json = json_decode($body, true);
        if (!is_array($json)) {
            return [];
        }
        $names = [];
        foreach (self::JSON_KEYS as $key) {
            if (isset($json[$key]) && is_string($json[$key]) && $json[$key] !== '') {
                $names[] = $json[$key];
            }
        }

        return $names;
    }

    /** Whether the current visitor may download this file (a resolve() result). */
    public static function isGranted(string $relative): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        if (self::isAdmin()) {
            return true;
        }
        $grant = $_SESSION[self::class][$relative] ?? null;

        return is_array($grant)
            && (int) ($grant['at'] ?? 0) >= time() - self::GRANT_SECONDS
            && ($grant['owner'] ?? null) === self::owner()
            && ($grant['file'] ?? null) === self::fileStamp($relative);
    }

    private static function isAdmin(): bool
    {
        return !empty($_SESSION['administrators']['admin_id']);
    }

    /** The data manager signed in to this session, or "guest" */
    private static function owner(): string
    {
        $dmId = (int) ($_SESSION['datamanagers']['dm_id'] ?? 0);

        return $dmId > 0 ? "dm:$dmId" : 'guest';
    }

    /** Changes when the file is written again with other content */
    private static function fileStamp(string $relative): string
    {
        $path = realpath(self::$folder ?? TEMP_UPLOAD_PATH) . DIRECTORY_SEPARATOR . $relative;
        clearstatcache(true, $path);
        // Two exports of one round in one second can match in size and time, so
        // the content decides. xxh128 reads a large file in well under a second.
        $hash = is_file($path) ? @hash_file('xxh128', $path) : false;

        return $hash === false ? '' : (string) filesize($path) . ':' . $hash;
    }
}
