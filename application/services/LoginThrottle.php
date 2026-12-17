<?php

/**
 * The participant sign-in lock, shared by the web sign-in and the API. Each attempt
 * is recorded in user_login_history before the password is checked, and the lock is
 * read from those rows. A client that drops its cookie is still locked, and a
 * failed write refuses the attempt instead of letting it through uncounted.
 */
class Application_Service_LoginThrottle
{
    private Application_Model_DbTable_UserLoginHistory $history;
    private bool $enabled;
    private int $maxTemp;
    private int $maxPerm;
    private int $banMinutes;
    private ?string $heldLock = null;
    private string $context;

    /**
     * $context is participant or admin. Administrators have no ban column, so an
     * admin login ID is only ever locked for the ban time, never permanently.
     */
    public function __construct(string $context = 'participant')
    {
        $this->context = $context === 'admin' ? 'admin' : 'participant';
        $config = new Application_Model_DbTable_GlobalConfig();
        $this->enabled = $config->getValue('enable_login_attempt_ban') === 'yes';
        $this->banMinutes = (int) $config->getValue('temporary_login_ban_time');
        $this->maxTemp = (int) $config->getValue('max_attempts_for_temp_ban');
        $this->maxPerm = $this->context === 'admin' ? 0 : (int) $config->getValue('max_attempts_for_perm_ban');
        $this->history = new Application_Model_DbTable_UserLoginHistory();
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function banMinutes(): int
    {
        return $this->banMinutes;
    }

    /**
     * Holds a MySQL named lock for the login ID until release() or the end of the
     * request, so parallel guesses are checked and counted one at a time. False when
     * the lock is on and MySQL did not grant it: the caller refuses the attempt.
     * Other databases (the SQLite tests) have no named locks, and go on without one.
     */
    public function hold(string $loginId): bool
    {
        if (!$this->enabled || $this->heldLock !== null) {
            return true;
        }
        $adapter = $this->history->getAdapter();
        if (!$adapter instanceof Zend_Db_Adapter_Pdo_Mysql && !$adapter instanceof Zend_Db_Adapter_Mysqli) {
            return true;
        }
        try {
            // Named from the login ID's collation weight in user_login_history, so
            // every spelling MySQL treats as the same login ID shares one lock.
            $collation = (string) $adapter->fetchOne(
                "SELECT COLLATION_NAME FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_login_history' AND COLUMN_NAME = 'login_id'"
            );
            if (!preg_match('/^utf8mb4_[a-z0-9_]+$/', $collation)) {
                $collation = 'utf8mb4_general_ci';
            }
            $name = (string) $adapter->fetchOne(
                "SELECT CONCAT('ept-login-', ?, '-', SHA1(WEIGHT_STRING(CONVERT(? USING utf8mb4) COLLATE $collation)))",
                [$this->context, trim($loginId)]
            );
            $granted = $name !== '' && (string) $adapter->fetchOne('SELECT GET_LOCK(?, 10)', [$name]) === '1';
        } catch (Throwable $e) {
            $name = '';
            $granted = false;
        }
        $this->heldLock = $granted ? $name : null;

        return $granted;
    }

    public function release(): void
    {
        if ($this->heldLock === null) {
            return;
        }
        try {
            $this->history->getAdapter()->fetchOne('SELECT RELEASE_LOCK(?)', [$this->heldLock]);
        } catch (Throwable $e) {
        }
        $this->heldLock = null;
    }

    /** @return array{state: string, until: ?int, count: int} */
    public function lockState(string $loginId): array
    {
        if (!$this->enabled) {
            return ['state' => 'open', 'until' => null, 'count' => 0];
        }

        return $this->history->participantLockState($loginId, $this->maxTemp, $this->maxPerm, $this->banMinutes, $this->context);
    }

    /**
     * Records the attempt as failed before the password is checked, and returns its
     * row ID. Null when the row could not be written: with the lock on, the caller
     * refuses the attempt, because an unrecorded guess is never counted.
     */
    public function recordAttempt(string $loginId): ?int
    {
        $id = $this->history->addLoginHistory([
            'user_id' => null,
            'login_context' => $this->context,
            'login_status' => 'failed',
            'login_id' => trim($loginId),
        ]);

        return $id === false || $id === null ? null : (int) $id;
    }

    /**
     * Sets the outcome of a recorded attempt: success, inactive for a disabled
     * account, or unverified for a pending email change. Only failed attempts count
     * towards the lock, and only a success ends the count. Call it for a success
     * after the session ID is regenerated, so the row carries the signed-in session.
     */
    public function markAttempt(?int $historyId, string $status, $userId): void
    {
        if ($historyId === null) {
            return;
        }
        $this->history->markOutcome($historyId, $status, $userId);
    }
}
