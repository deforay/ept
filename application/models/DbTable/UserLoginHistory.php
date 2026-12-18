<?php

class Application_Model_DbTable_UserLoginHistory extends Zend_Db_Table_Abstract
{
    protected $_name = 'user_login_history';
    protected $_primary = 'history_id';

    /**
     * Add a new login history record
     * @param array $data
     * @return int|false - Insert ID on success, false on failure
     */
    public function addLoginHistory($data)
    {
        try {
            // Set default timestamp if not provided
            if (!isset($data['login_attempted_datetime'])) {
                $data['login_attempted_datetime'] = Pt_Commons_DateUtility::getCurrentDateTime();
            }

            // Set IP address if not provided
            if (!isset($data['ip_address'])) {
                $data['ip_address'] = $this->getClientIpAddress();
            }

            // Set browser and OS info if not provided
            if (!isset($data['browser']) || !isset($data['operating_system'])) {
                $userAgentInfo = $this->parseUserAgent();
                if (!isset($data['browser'])) {
                    $data['browser'] = $userAgentInfo['browser'];
                }
                if (!isset($data['operating_system'])) {
                    $data['operating_system'] = $userAgentInfo['os'];
                }
            }

            // Hashed session id — written only if the column exists, so the
            // code stays safe on instances pre-7.4.7 migration.
            if (!array_key_exists('session_hash', $data) && $this->hasSessionHashColumn()) {
                $data['session_hash'] = Pt_Commons_General::sessionHash();
            }

            return $this->insert($data);
        } catch (Exception $e) {
            Pt_Commons_LoggerUtility::logError('Error adding login history: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => Pt_Commons_Redact::trace($e),
            ]);
            return false;
        }
    }

    /**
     * The sign-in lock of a login ID ($context participant or admin), read from its failed attempts in
     * this table. Kept in the database, not the session, so a client that drops its
     * cookie is still locked. Failures count from the last successful sign-in and
     * at most a day (plus one lock) back: older failures are forgotten, as the
     * session counter forgot them when the session ended.
     *
     * @return array{state: string, until: ?int, count: int}
     */
    public function participantLockState(string $loginId, int $maxTemp, int $maxPerm, int $banMinutes, string $context = 'participant'): array
    {
        $loginId = trim($loginId);
        $now = time();
        $since = date('Y-m-d H:i:s', $now - 86400 - max(0, $banMinutes) * 60);
        $db = $this->getAdapter();
        // Row IDs order the attempts, so a failure in the same second as a success
        // still counts.
        $lastSuccess = (int) $db->fetchOne(
            $db->select()->from($this->_name, [new Zend_Db_Expr('MAX(history_id)')])
                ->where('login_id = ?', $loginId)
                ->where('login_context = ?', $context)
                ->where('login_status = ?', 'success')
        );
        $failures = $db->fetchCol(
            $db->select()->from($this->_name, ['login_attempted_datetime'])
                ->where('login_id = ?', $loginId)
                ->where('login_context = ?', $context)
                ->where('login_status = ?', 'failed')
                ->where('history_id > ?', $lastSuccess)
                ->where('login_attempted_datetime >= ?', $since)
                ->order('history_id')
        );
        $times = array_values(array_filter(array_map(fn ($t) => strtotime((string) $t), $failures)));

        return self::lockStateFromFailures($times, $maxTemp, $maxPerm, $banMinutes, $now);
    }

    /**
     * The lock rule, as the session counter applied it. Failures count up in a
     * cycle. Reaching $maxTemp locks the login for $banMinutes from that failure,
     * and the next failure after the lock ends starts a new cycle. Reaching
     * $maxPerm within a cycle is a permanent lock. A limit of 0 never locks.
     *
     * @param int[] $failureTimes Unix times, oldest first
     * @return array{state: string, until: ?int, count: int}
     */
    public static function lockStateFromFailures(array $failureTimes, int $maxTemp, int $maxPerm, int $banMinutes, int $now): array
    {
        $count = 0;
        $until = null;
        foreach ($failureTimes as $time) {
            if ($until !== null && $time >= $until) {
                $count = 0;
                $until = null;
            }
            $count++;
            if ($maxPerm > 0 && $count >= $maxPerm) {
                return ['state' => 'permanent', 'until' => null, 'count' => $count];
            }
            if ($maxTemp > 0 && $count >= $maxTemp) {
                $until = $time + max(0, $banMinutes) * 60;
            }
        }
        if ($until !== null && $now < $until) {
            return ['state' => 'temporary', 'until' => $until, 'count' => $count];
        }

        return ['state' => 'open', 'until' => null, 'count' => $until === null ? $count : 0];
    }

    /**
     * Recent successful DM logins for a given primary email.
     * Used by the admin Reset-Password modal/email to show user-side activity
     * (e.g. "the user logged in 10 min ago, maybe they don't need a reset").
     */
    public function getRecentLoginsForEmail($email, $limit = 5)
    {
        $email = trim((string) $email);
        if ($email === '') {
            return [];
        }
        $limit = max(1, (int) $limit);
        try {
            $select = $this->getAdapter()->select()
                ->from(['ulh' => $this->_name], ['login_attempted_datetime', 'ip_address', 'browser', 'operating_system'])
                ->joinInner(['dm' => 'data_manager'], 'ulh.user_id = dm.dm_id', [])
                ->where('dm.primary_email = ?', $email)
                ->where('ulh.login_context = ?', 'participant')
                ->where('ulh.login_status = ?', 'success')
                ->order('ulh.login_attempted_datetime DESC')
                ->limit($limit);
            $rows = $this->getAdapter()->fetchAll($select);
            $out = [];
            foreach ($rows as $r) {
                $out[] = [
                    'when'    => $r['login_attempted_datetime'],
                    'ip'      => $r['ip_address'] ?? '',
                    'browser' => $r['browser'] ?? '',
                    'os'      => $r['operating_system'] ?? '',
                ];
            }
            return $out;
        } catch (Exception $e) {
            Pt_Commons_LoggerUtility::logError('Error fetching recent logins for email: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => Pt_Commons_Redact::trace($e),
            ]);
            return [];
        }
    }

    /**
     * Detect whether the 7.4.7 session_hash column has been applied — keeps
     * the writer safe on pre-migration installs.
     */
    /** Sets a recorded attempt's outcome, with the current session's hash */
    public function markOutcome(int $historyId, string $status, $userId): void
    {
        $data = ['login_status' => $status, 'user_id' => $userId];
        if ($this->hasSessionHashColumn()) {
            $data['session_hash'] = Pt_Commons_General::sessionHash();
        }
        $this->update($data, ['history_id = ?' => $historyId]);
    }

    private function hasSessionHashColumn(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $rows = $this->getAdapter()->fetchCol(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS '
                . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$this->_name, 'session_hash']
            );
            $cached = !empty($rows);
            return $cached;
        } catch (Exception $e) {
            // Do not poison the static cache on transient errors — a single
            // failed lookup used to silently drop session_hash for the rest
            // of the worker's life. Return false for this call only; retry next.
            Pt_Commons_LoggerUtility::logWarning('UserLoginHistory::hasSessionHashColumn lookup failed: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return false;
        }
    }

    /**
     * Get client IP address
     * @return string
     */
    private function getClientIpAddress()
    {
        $ipKeys = ['HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'];

        foreach ($ipKeys as $key) {
            if (array_key_exists($key, $_SERVER) === true) {
                foreach (explode(',', $_SERVER[$key]) as $ip) {
                    $ip = trim($ip);
                    if (
                        filter_var(
                            $ip,
                            FILTER_VALIDATE_IP,
                            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
                        ) !== false
                    ) {
                        return $ip;
                    }
                }
            }
        }

        return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    }

    /**
     * Parse user agent to extract browser and OS information
     * @return array
     */
    private function parseUserAgent()
    {
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $browser = 'Unknown Browser';
        $os = 'Unknown OS';

        // Browser detection
        if (strpos($userAgent, 'Chrome') !== false && strpos($userAgent, 'Edg') === false) {
            $browser = 'Chrome';
        } elseif (strpos($userAgent, 'Firefox') !== false) {
            $browser = 'Firefox';
        } elseif (strpos($userAgent, 'Safari') !== false && strpos($userAgent, 'Chrome') === false) {
            $browser = 'Safari';
        } elseif (strpos($userAgent, 'Edg') !== false) {
            $browser = 'Microsoft Edge';
        } elseif (strpos($userAgent, 'Opera') !== false || strpos($userAgent, 'OPR') !== false) {
            $browser = 'Opera';
        } elseif (strpos($userAgent, 'MSIE') !== false || strpos($userAgent, 'Trident') !== false) {
            $browser = 'Internet Explorer';
        }

        // OS detection
        if (strpos($userAgent, 'Windows NT 10.0') !== false) {
            $os = 'Windows 10';
        } elseif (strpos($userAgent, 'Windows NT 6.3') !== false) {
            $os = 'Windows 8.1';
        } elseif (strpos($userAgent, 'Windows NT 6.2') !== false) {
            $os = 'Windows 8';
        } elseif (strpos($userAgent, 'Windows NT 6.1') !== false) {
            $os = 'Windows 7';
        } elseif (strpos($userAgent, 'Windows') !== false) {
            $os = 'Windows';
        } elseif (strpos($userAgent, 'Mac OS X') !== false) {
            $os = 'macOS';
        } elseif (strpos($userAgent, 'Linux') !== false) {
            $os = 'Linux';
        } elseif (strpos($userAgent, 'Android') !== false) {
            $os = 'Android';
        } elseif (strpos($userAgent, 'iPhone') !== false || strpos($userAgent, 'iPad') !== false) {
            $os = 'iOS';
        }

        return [
            'browser' => $browser,
            'os' => $os,
        ];
    }
}
