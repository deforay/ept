<?php

/**
 * The copies of API requests and replies kept under uploads/track-api.
 *
 * Every method works only inside uploads/track-api and never follows a link
 * out of it. A folder that cannot be checked raises an exception, so a caller
 * never takes "cannot read" for "nothing there".
 */
final class Pt_Commons_ApiTrackingFiles
{
    public const array KINDS = ['requests', 'responses'];

    private const string SUFFIX = '.json.zip';

    /**
     * The request and reply folders that exist, as kind => path.
     *
     * @return array<string, string>
     * @throws RuntimeException when a folder cannot be checked or is a link
     */
    public static function folders(): array
    {
        $uploads = UPLOAD_PATH;
        if (!is_dir($uploads) || !is_readable($uploads) || !is_executable($uploads)) {
            throw new RuntimeException('uploads cannot be read, so uploads/track-api cannot be checked');
        }
        $root = $uploads . DIRECTORY_SEPARATOR . 'track-api';
        if (is_link($root)) {
            throw new RuntimeException('uploads/track-api is a link, left alone');
        }
        if (!file_exists($root)) {
            return [];
        }
        if (!is_dir($root) || !is_readable($root) || !is_executable($root)) {
            throw new RuntimeException('uploads/track-api cannot be read. Check its owner.');
        }
        $folders = [];
        foreach (self::KINDS as $kind) {
            $path = $root . DIRECTORY_SEPARATOR . $kind;
            if (is_link($path)) {
                throw new RuntimeException("uploads/track-api/$kind is a link, left alone");
            }
            if (!file_exists($path)) {
                continue;
            }
            if (!is_dir($path) || !is_readable($path) || !is_executable($path)) {
                throw new RuntimeException("uploads/track-api/$kind cannot be read. Check its owner.");
            }
            $folders[$kind] = $path;
        }
        return $folders;
    }

    /**
     * Call $fn for each copy in the folder, one at a time, so a folder with
     * millions of copies needs little memory.
     *
     * @param callable(string): void $fn
     */
    public static function each(string $folder, callable $fn): void
    {
        $handle = opendir($folder);
        if ($handle === false) {
            throw new RuntimeException(basename($folder) . ' cannot be read');
        }
        try {
            while (($name = readdir($handle)) !== false) {
                $path = $folder . DIRECTORY_SEPARATOR . $name;
                if (str_ends_with($name, self::SUFFIX) && is_file($path) && !is_link($path)) {
                    $fn($path);
                }
            }
        } finally {
            closedir($handle);
        }
    }

    /**
     * Hide secrets inside copies changed in the last $seconds. Catches copies
     * written by code from before redaction, such as a PHP worker that was not
     * yet reloaded after an upgrade.
     *
     * @return array{0: int, 1: int} copies rewritten, bytes of those copies
     */
    public static function redactRecent(int $seconds, bool $dryRun): array
    {
        $cutoff = time() - $seconds;
        $count = 0;
        $bytes = 0;
        foreach (self::folders() as $folder) {
            self::each($folder, static function (string $path) use ($cutoff, $dryRun, &$count, &$bytes): void {
                if ((int) @filemtime($path) < $cutoff) {
                    return;
                }
                $zip = new ZipArchive();
                if ($zip->open($path) !== true) {
                    return;
                }
                $entry = (string) $zip->getNameIndex(0);
                $content = $zip->getFromIndex(0);
                $zip->close();
                if (!is_string($content)) {
                    return;
                }
                // Compare decoded data, so a copy already redacted when written
                // is left as it is, whatever its JSON formatting.
                $data = json_decode($content, true);
                if (is_array($data)) {
                    $clean = Pt_Commons_Redact::value($data);
                    if ($clean === $data) {
                        return;
                    }
                    $redacted = (string) json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                } else {
                    $redacted = Pt_Commons_Redact::logText($content);
                    if ($redacted === $content) {
                        return;
                    }
                }
                $count++;
                $bytes += (int) @filesize($path);
                if ($dryRun) {
                    return;
                }
                $zip = new ZipArchive();
                if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                    throw new RuntimeException('cannot rewrite ' . basename($path));
                }
                $zip->addFromString($entry !== '' ? $entry : basename($path, '.zip'), $redacted);
                $zip->close();
            });
        }
        return [$count, $bytes];
    }

    /**
     * Delete copies older than $days, the same window the API history keeps.
     *
     * @return array{0: int, 1: int} copies deleted, bytes freed
     */
    public static function pruneOlderThan(int $days, bool $dryRun): array
    {
        $cutoff = time() - $days * 86400;
        $count = 0;
        $bytes = 0;
        foreach (self::folders() as $folder) {
            self::each($folder, static function (string $path) use ($cutoff, $dryRun, &$count, &$bytes): void {
                if ((int) @filemtime($path) >= $cutoff) {
                    return;
                }
                $size = (int) @filesize($path);
                if ($dryRun || @unlink($path)) {
                    $count++;
                    $bytes += $size;
                }
            });
        }
        return [$count, $bytes];
    }
}
