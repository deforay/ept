<?php

/**
 * Writes the fatal error that ends a request or console run to the app log.
 *
 * PHP sends a fatal error (out of memory, out of time, an uncaught exception)
 * to its error output. On a server that is the web server's error log or the
 * cron mail, where nobody looks. This logs it as well, with the request ID,
 * when the request ends. PHP still handles it as before.
 *
 * Warnings are not logged. The web leaves them out (public/index.php), and
 * cron jobs that run every minute would fill the log with them.
 *
 * It needs only ROOT_PATH, so the entry points register it before Composer
 * loads, and it writes the line itself (writeLine), without Monolog.
 */
final class Pt_Commons_PhpErrors
{
    private const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    /** Room to write the log line after the request ran out of memory. */
    private const SHUTDOWN_MEMORY = 32 * 1024 * 1024;

    /**
     * Tests set this to see what would be logged.
     *
     * @var null|Closure(string, string, array<string, mixed>): void
     */
    public static ?Closure $sink = null;

    /**
     * Memory held back for logging after an out-of-memory error, freed first
     * at shutdown. Where max_memory_limit refuses a higher limit, steps of
     * mixed sizes left no room to log on some PHP builds, and 256 KB was
     * enough there. On others the leftover room is enough without it.
     */
    private const RESERVE_BYTES = 256 * 1024;

    private static bool $registered = false;

    private static ?string $reserve = null;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        // Loaded now. After an out-of-memory error, PHP has room to run the
        // shutdown function, but compiling a file can run out again. Then
        // the line is lost (tests/php-errors.php runs both cases).
        require_once __DIR__ . '/Redact.php';
        require_once __DIR__ . '/RequestId.php';
        require_once __DIR__ . '/CommitSha.php';
        self::$reserve = str_repeat("\0", self::RESERVE_BYTES);
        register_shutdown_function([self::class, 'atShutdown']);
    }

    /** Logs the fatal error that ended the request, if one did. */
    public static function atShutdown(): void
    {
        // First: even error_get_last() needs memory.
        if (self::$reserve !== null) {
            self::$reserve = null;
        }
        $error = error_get_last();
        if ($error === null || ($error['type'] & self::FATAL) === 0) {
            return;
        }
        try {
            // More room to write the line after running out of memory, where
            // max_memory_limit allows it.
            $limit = ini_get('memory_limit');
            if ($limit !== false && $limit !== '-1') {
                @ini_set('memory_limit', (string) (memory_get_usage(true) + self::SHUTDOWN_MEMORY));
            }
            $file = (string) $error['file'];
            $root = defined('ROOT_PATH') ? rtrim((string) ROOT_PATH, '/\\') . DIRECTORY_SEPARATOR : '';
            $context = [
                'file' => ($root !== '' && str_starts_with($file, $root)) ? substr($file, strlen($root)) : $file,
                'line' => (int) $error['line'],
            ];
            $message = 'PHP Fatal error: ' . self::summary((string) $error['message']);
            if (self::$sink !== null) {
                (self::$sink)('error', $message, $context);
                return;
            }
            self::writeLine($message, $context);
        } catch (Throwable) {
            // Logging must never add an error of its own to the one that ended the request.
        }
    }

    /**
     * The message without its stack traces. An uncaught exception's message
     * quotes each trace, and a wrapped exception adds a "Next" part for the
     * outer one, so every "Uncaught" and "Next" line is kept.
     */
    private static function summary(string $message): string
    {
        $parts = [];
        foreach (explode("\n", $message) as $i => $line) {
            if ($i === 0 || str_starts_with($line, 'Next ')) {
                $parts[] = $line;
            }
        }
        $summary = implode(' | ', $parts);
        // Bytes that are not UTF-8 would stop the Log Viewer from showing the
        // day's log. JSON replaces them and needs no extension.
        $clean = json_decode((string) json_encode($summary, JSON_INVALID_UTF8_SUBSTITUTE));
        return is_string($clean) ? $clean : '';
    }

    /**
     * Writes one line in Pt_Commons_LoggerUtility's format, to the same daily
     * file, so the Log Viewer reads it the same way. It does not go through
     * Monolog: loading Monolog, or the classes the logger reads the request
     * with, can run out of memory again or fail after a half-copied upgrade.
     * It uses only Redact, RequestId and CommitSha, loaded by register().
     *
     * @param array<string, mixed> $context
     */
    private static function writeLine(string $message, array $context): void
    {
        $context['request_id'] = Pt_Commons_RequestId::get();
        foreach (self::requestContext() as $key => $value) {
            $context[$key] ??= $value;
        }
        $line = '[' . date('Y-m-d\TH:i:s.uP') . '] app.ERROR: '
            . preg_replace('/[\x00-\x1F\x7F]+/', ' ', Pt_Commons_Redact::logText($message)) . ' '
            . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . " []\n";
        $folder = defined('ROOT_PATH') ? ROOT_PATH . '/logs' : '';
        if ($folder !== '' && !is_dir($folder)) {
            @mkdir($folder, 0775, true);
        }
        $written = $folder !== '' && @file_put_contents($folder . '/' . date('Y-m-d') . '-logfile.log', $line, FILE_APPEND | LOCK_EX) !== false;
        if (!$written) {
            // PHP's own error log has the error already. This adds the request ID.
            error_log('[ePT] ' . rtrim($line));
        }
    }

    /**
     * What the logger adds about the request, read without loading any class.
     *
     * @return array<string, string>
     */
    private static function requestContext(): array
    {
        $context = [];
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP', 'REMOTE_ADDR'] as $key) {
            if (!empty($_SERVER[$key])) {
                $context['ip'] = trim(explode(',', (string) $_SERVER[$key])[0]);
                break;
            }
        }
        if (PHP_SAPI !== 'cli' && session_id() !== '') {
            $context['session'] = substr(hash('sha256', session_id()), 0, 16);
        }
        if (!empty($_SERVER['REQUEST_METHOD']) && !empty($_SERVER['REQUEST_URI'])) {
            // A query string can carry a reset or sign-in token.
            $context['request'] = $_SERVER['REQUEST_METHOD'] . ' ' . Pt_Commons_Redact::url((string) $_SERVER['REQUEST_URI']);
        }
        if (!empty($_SESSION['administrators']['admin_id'])) {
            $context['user'] = 'admin:' . $_SESSION['administrators']['admin_id'];
        } elseif (!empty($_SESSION['datamanagers']['dm_id'])) {
            $context['user'] = 'dm:' . $_SESSION['datamanagers']['dm_id'];
        }
        $context['os'] = PHP_OS_FAMILY;
        if (!empty($_SERVER['HTTP_USER_AGENT'])) {
            $context['user_agent'] = Pt_Commons_Redact::logText((string) $_SERVER['HTTP_USER_AGENT']);
        }
        $commit = Pt_Commons_CommitSha::short();
        if ($commit !== null) {
            $context['commit'] = $commit;
        }
        return $context;
    }
}
