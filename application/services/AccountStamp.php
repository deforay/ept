<?php

/**
 * Ends a signed-in session when its account changes: turned off, removed, or given
 * a new password elsewhere (an admin reset, a reset link, another browser). At
 * sign-in the session stores a stamp of the password hash. Each request compares it
 * with the account row. A user's own password change in this session stamps the
 * hash it wrote, so it does not sign them out.
 */
class Application_Service_AccountStamp
{
    /** The session copy: a hash of the stored password hash, not the hash itself */
    public static function stamp(?string $passwordHash): string
    {
        return hash('sha256', 'ept-account-stamp|' . (string) $passwordHash);
    }

    /** True when the data manager signed in to this session is off, gone or has a new password */
    public static function dataManagerRevoked(Zend_Session_Namespace $session): bool
    {
        return self::revoked($session, 'data_manager', 'dm_id', (int) ($session->dm_id ?? 0));
    }

    /** True when the administrator signed in to this session is off, gone or has a new password */
    public static function adminRevoked(Zend_Session_Namespace $session): bool
    {
        return self::revoked($session, 'system_admin', 'admin_id', (int) ($session->admin_id ?? 0));
    }

    /**
     * Spends the time of a password check, for a login ID with no account, so the
     * answer takes as long as for a real account and does not tell which IDs exist.
     */
    public static function verifyAgainstNothing(string $password): bool
    {
        // Hashing at the cost Common::passwordHash() uses takes as long as checking a
        // stored hash, and needs no hash kept in the code. The input is a hex digest,
        // which bcrypt always accepts: a raw password with a NUL byte would throw
        // here and not in a real check.
        password_hash(hash('sha256', $password), PASSWORD_BCRYPT, ['cost' => 14]);

        return false;
    }

    private static function revoked(Zend_Session_Namespace $session, string $table, string $key, int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        try {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $row = $db->fetchRow($db->select()->from($table, ['password', 'status'])->where("$key = ?", $id));
        } catch (Throwable $e) {
            // The database is unreachable: the request fails on its own, and a
            // passing outage should not sign everyone out.
            Pt_Commons_LoggerUtility::logWarning('Account check failed: ' . $e->getMessage());
            return false;
        }
        if (empty($row) || strtolower(trim((string) ($row['status'] ?? ''))) !== 'active') {
            return true;
        }
        // A session with no stamp (signed in before stamps existed) signs in again:
        // it cannot show that the password has not changed since.
        if (empty($session->credentialStamp)) {
            return true;
        }

        return !hash_equals((string) $session->credentialStamp, self::stamp((string) $row['password']));
    }
}
