<?php

/**
 * The git commit of the running code.
 *
 * Reads files only, with no database, cache or view, so the logger can use it
 * while any of those is broken. The answer is kept for the rest of the request.
 */
final class Pt_Commons_CommitSha
{
    private static ?string $root = null;
    private static bool $resolved = false;
    private static ?string $sha = null;

    /**
     * The full commit SHA, or null when no source has one. Sources, in order:
     *   1. The git metadata under ROOT_PATH, for dev checkouts and worktrees.
     *   2. VERSION.txt under ROOT_PATH, which setup.sh and upgrade.sh write at
     *      deploy time. Deployed instances never receive .git.
     */
    public static function current(): ?string
    {
        if (!self::$resolved) {
            $root = self::$root ?? ROOT_PATH;
            self::$sha = self::fromGit($root) ?? self::fromVersionFile($root);
            self::$resolved = true;
        }
        return self::$sha;
    }

    /** The first 7 characters of current(), as the footer shows it. */
    public static function short(): ?string
    {
        $sha = self::current();
        return $sha === null ? null : substr($sha, 0, 7);
    }

    /** Tests only: read from another root and forget the kept SHA. */
    public static function useRoot(?string $root): void
    {
        self::$root = $root;
        self::$resolved = false;
        self::$sha = null;
    }

    private static function fromGit(string $root): ?string
    {
        $gitDir = $root . DIRECTORY_SEPARATOR . '.git';
        // Branch refs live in the common git folder. Only a worktree splits it
        // from the folder that holds HEAD.
        $commonDir = $gitDir;
        if (is_file($gitDir)) {
            // In a worktree, .git is a file: "gitdir: <path to its git folder>".
            $pointer = trim((string) @file_get_contents($gitDir));
            if (strpos($pointer, 'gitdir:') !== 0) {
                return null;
            }
            $gitDir = self::resolvePath($root, trim(substr($pointer, 7)));
            $commonDir = $gitDir;
            $common = @file_get_contents($gitDir . DIRECTORY_SEPARATOR . 'commondir');
            if ($common !== false && trim($common) !== '') {
                $commonDir = self::resolvePath($gitDir, trim($common));
            }
        }
        if (!is_dir($gitDir)) {
            return null;
        }
        $head = @file_get_contents($gitDir . DIRECTORY_SEPARATOR . 'HEAD');
        if ($head === false) {
            return null;
        }
        $head = trim($head);
        // A detached HEAD holds the SHA itself.
        if (preg_match('/^[0-9a-f]{40}$/', $head)) {
            return $head;
        }
        // An attached HEAD names a branch: "ref: refs/heads/<branch>".
        if (strpos($head, 'ref:') !== 0) {
            return null;
        }
        return self::fromRef($commonDir, trim(substr($head, 4)));
    }

    /** $path as written in a git pointer file. A relative path starts at $base. */
    private static function resolvePath(string $base, string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
            return $path;
        }
        return $base . DIRECTORY_SEPARATOR . $path;
    }

    private static function fromRef(string $gitDir, string $ref): ?string
    {
        $loose = $gitDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $ref);
        if (is_readable($loose)) {
            $sha = trim((string) @file_get_contents($loose));
            if (preg_match('/^[0-9a-f]{40}$/', $sha)) {
                return $sha;
            }
        }

        // git gc moves refs into .git/packed-refs.
        $packed = $gitDir . DIRECTORY_SEPARATOR . 'packed-refs';
        if (!is_readable($packed)) {
            return null;
        }
        $handle = @fopen($packed, 'r');
        if ($handle === false) {
            return null;
        }
        $found = null;
        while (($line = fgets($handle)) !== false) {
            if ($line === '' || $line[0] === '#' || $line[0] === '^') {
                continue;
            }
            $parts = preg_split('/\s+/', trim($line));
            if (is_array($parts) && count($parts) === 2 && $parts[1] === $ref && preg_match('/^[0-9a-f]{40}$/', $parts[0])) {
                $found = $parts[0];
                break;
            }
        }
        fclose($handle);
        return $found;
    }

    private static function fromVersionFile(string $root): ?string
    {
        $versionFile = $root . DIRECTORY_SEPARATOR . 'VERSION.txt';
        if (!is_readable($versionFile)) {
            return null;
        }
        $handle = @fopen($versionFile, 'r');
        if ($handle === false) {
            return null;
        }
        $line = trim((string) fgets($handle, 64));
        fclose($handle);
        return preg_match('/^[0-9a-f]{7,40}$/', $line) ? $line : null;
    }
}
