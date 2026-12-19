<?php

/**
 * One short ID for the current web request or console run.
 *
 * Every app log line carries it, the audit log stores it, and the error page
 * shows it. A user who reports an error quotes the ID, and one search finds
 * every log line of that request. Sixteen hex characters from random_bytes.
 */
final class Pt_Commons_RequestId
{
    private static ?string $id = null;

    public static function get(): string
    {
        return self::$id ??= bin2hex(random_bytes(8));
    }
}
