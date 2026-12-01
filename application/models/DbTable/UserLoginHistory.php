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
                'trace' => $e->getTraceAsString(),
            ]);
            return false;
        }
    }

    /**
     * Get login history for a specific data manager
     * @param string $userId
     * @param int $limit
     * @return array
     */
    public function getLoginHistoryByDmId($userId, $limit = 50)
    {
        try {
            $select = $this->select()
                ->where('user_id = ?', $userId)
                ->order('login_attempted_datetime DESC')
                ->limit($limit);

            return $this->fetchAll($select)->toArray();
        } catch (Exception $e) {
            Pt_Commons_LoggerUtility::logError('Error fetching login history: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            return [];
        }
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
                'trace' => $e->getTraceAsString(),
            ]);
            return [];
        }
    }

    /**
     * Get login history for a specific login ID
     * @param string $loginId
     * @param int $limit
     * @return array
     */
    public function getLoginHistoryByLoginId($loginId, $limit = 50)
    {
        try {
            $select = $this->select()
                ->where('login_id = ?', $loginId)
                ->order('login_attempted_datetime DESC')
                ->limit($limit);

            return $this->fetchAll($select)->toArray();
        } catch (Exception $e) {
            Pt_Commons_LoggerUtility::logError('Error fetching login history by login ID: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            return [];
        }
    }

    /**
     * Get login history for DataTables display
     * @param array $parameters - DataTables parameters
     * @return void - Outputs JSON directly
     */
    public function getAllLoginHistory($parameters)
    {
        /* Array of database columns which should be read and sent back to DataTables */
        $aColumns = [
            'login_id',
            'login_attempted_datetime',
            'login_status',
            'ip_address',
            'browser',
            'operating_system',
            'first_name',
            'primary_email',
        ];

        /* Indexed column (used for fast and accurate table cardinality) */
        $sIndexColumn = $this->_primary;

        $sLimit = '';
        if (isset($parameters['iDisplayStart']) && $parameters['iDisplayLength'] != '-1') {
            $sOffset = $parameters['iDisplayStart'];
            $sLimit = $parameters['iDisplayLength'];
        }

        $sOrder = '';
        if (isset($parameters['iSortCol_0'])) {
            $sOrder = '';
            for ($i = 0; $i < intval($parameters['iSortingCols']); $i++) {
                if ($parameters['bSortable_' . intval($parameters['iSortCol_' . $i])] == 'true') {
                    $colIdx = intval($parameters['iSortCol_' . $i]);
                    if (!isset($aColumns[$colIdx])) {
                        continue;
                    }
                    $sOrder .= $aColumns[$colIdx] . '
                     ' . Pt_Commons_General::sanitizeSortDirection($parameters['sSortDir_' . $i]) . ', ';
                }
            }
            $sOrder = substr_replace($sOrder, '', -2);
        }

        /*
         * Filtering
         */
        $sWhere = '';
        if (isset($parameters['sSearch']) && $parameters['sSearch'] != '') {
            $searchArray = explode(' ', $parameters['sSearch']);
            $sWhereSub = '';
            foreach ($searchArray as $search) {
                if ($sWhereSub == '') {
                    $sWhereSub .= '(';
                } else {
                    $sWhereSub .= ' AND (';
                }
                $colSize = count($aColumns);

                for ($i = 0; $i < $colSize; $i++) {
                    if ($i < $colSize - 1) {
                        $sWhereSub .= $aColumns[$i] . ' LIKE ' . Pt_Commons_General::sqlLikeContains($search) . ' OR ';
                    } else {
                        $sWhereSub .= $aColumns[$i] . ' LIKE ' . Pt_Commons_General::sqlLikeContains($search) . ' ';
                    }
                }
                $sWhereSub .= ')';
            }
            $sWhere .= $sWhereSub;
        }

        /* Individual column filtering */
        for ($i = 0; $i < count($aColumns); $i++) {
            if (isset($parameters['bSearchable_' . $i]) && $parameters['bSearchable_' . $i] == 'true' && $parameters['sSearch_' . $i] != '') {
                if ($sWhere == '') {
                    $sWhere .= $aColumns[$i] . ' LIKE ' . Pt_Commons_General::sqlLikeContains($parameters['sSearch_' . $i]) . ' ';
                } else {
                    $sWhere .= ' AND ' . $aColumns[$i] . ' LIKE ' . Pt_Commons_General::sqlLikeContains($parameters['sSearch_' . $i]) . ' ';
                }
            }
        }

        // Join with data_manager table to get user details
        $sQuery = $this->getAdapter()->select()
            ->from(['dlh' => $this->_name])
            ->joinLeft(
                ['dm' => 'data_manager'],
                'dlh.user_id = dm.dm_id',
                ['first_name', 'last_name', 'primary_email']
            );

        if (isset($sWhere) && $sWhere != '') {
            $sQuery = $sQuery->where($sWhere);
        }

        if (!empty($sOrder)) {
            $sQuery = $sQuery->order($sOrder);
        } else {
            $sQuery = $sQuery->order('dlh.login_attempted_datetime DESC');
        }

        if (isset($sLimit) && isset($sOffset)) {
            $sQuery = $sQuery->limit($sLimit, $sOffset);
        }

        $rResult = $this->getAdapter()->fetchAll($sQuery);

        /* Data set length after filtering */
        $sQuery = $sQuery->reset(Zend_Db_Select::LIMIT_COUNT);
        $sQuery = $sQuery->reset(Zend_Db_Select::LIMIT_OFFSET);
        $aResultFilterTotal = $this->getAdapter()->fetchAll($sQuery);
        $iFilteredTotal = count($aResultFilterTotal);

        /* Total data set length */
        $sQuery = $this->getAdapter()->select()->from($this->_name, new Zend_Db_Expr("COUNT('" . $sIndexColumn . "')"));
        $aResultTotal = $this->getAdapter()->fetchCol($sQuery);
        $iTotal = $aResultTotal[0];

        /*
         * Output
         */
        $output = [
            'sEcho' => intval($parameters['sEcho']),
            'iTotalRecords' => $iTotal,
            'iTotalDisplayRecords' => $iFilteredTotal,
            'aaData' => [],
        ];

        foreach ($rResult as $aRow) {
            $row = [];
            $row[] = self::escapeCell($aRow['login_id']);
            $row[] = date('Y-m-d H:i:s', strtotime($aRow['login_attempted_datetime']));
            $row[] = $this->getStatusBadge($aRow['login_status']);
            $row[] = self::escapeCell($aRow['ip_address']);
            $row[] = self::escapeCell($aRow['browser']);
            $row[] = self::escapeCell($aRow['operating_system']);
            $row[] = self::escapeCell($aRow['first_name'] . ' ' . $aRow['last_name']);
            $row[] = self::escapeCell($aRow['primary_email']);
            $row[] = '<a href="/admin/login-history/view/' . $aRow['history_id'] . '" class="btn btn-info btn-xs" style="margin-right: 2px;"><i class="icon-eye"></i> View Details</a>';

            $output['aaData'][] = $row;
        }

        echo json_encode($output);
    }
    /**
     * Get unique IP addresses for a user (security monitoring)
     * @param string $userId
     * @param int $days
     * @return array
     */
    public function getUniqueIpAddresses($userId, $days = 30)
    {
        try {
            $fromDate = date('Y-m-d H:i:s', strtotime("-{$days} days"));

            $select = $this->getAdapter()->select()
                ->from($this->_name, ['ip_address', 'COUNT(*) as login_count'])
                ->where('user_id = ?', $userId)
                ->where('login_attempted_datetime >= ?', $fromDate)
                ->group('ip_address')
                ->order('login_count DESC');

            return $this->getAdapter()->fetchAll($select);
        } catch (Exception $e) {
            Pt_Commons_LoggerUtility::logError('Error fetching unique IP addresses: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            return [];
        }
    }

    /**
     * Get daily login statistics for dashboard/reports
     * @param int $days - Number of days to look back
     * @return array
     */
    public function getDailyLoginStats($days = 30)
    {
        try {
            $fromDate = date('Y-m-d', strtotime("-{$days} days"));

            $select = $this->getAdapter()->select()
                ->from($this->_name, [
                    'login_date' => 'DATE(login_attempted_datetime)',
                    'total_attempts' => 'COUNT(*)',
                    'successful_logins' => 'SUM(CASE WHEN login_status = "success" THEN 1 ELSE 0 END)',
                    'failed_logins' => 'SUM(CASE WHEN login_status = "failed" THEN 1 ELSE 0 END)',
                    'unique_users' => 'COUNT(DISTINCT dm_id)',
                ])
                ->where('DATE(login_attempted_datetime) >= ?', $fromDate)
                ->group(new Zend_Db_Expr('DATE(login_attempted_datetime)'))
                ->order('login_date DESC');

            return $this->getAdapter()->fetchAll($select);
        } catch (Exception $e) {
            Pt_Commons_LoggerUtility::logError('Error fetching daily login stats: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            return [];
        }
    }

    /**
     * Clean old login history records
     * @param int $days - Keep records for this many days
     * @return int - Number of records deleted
     */
    public function cleanOldRecords($days = 365)
    {
        try {
            $cutoffDate = date('Y-m-d H:i:s', strtotime("-{$days} days"));
            $where = $this->getAdapter()->quoteInto('login_attempted_datetime < ?', $cutoffDate);
            return $this->delete($where);
        } catch (Exception $e) {
            Pt_Commons_LoggerUtility::logError('Error cleaning old records: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            return 0;
        }
    }

    /**
     * Detect whether the 7.4.7 session_hash column has been applied — keeps
     * the writer safe on pre-migration installs.
     */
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

    /**
     * Get status badge HTML for display
     * @param string $status
     * @return string
     */
    private function getStatusBadge($status)
    {
        switch (strtolower($status)) {
            case 'success':
                return '<span class="badge badge-success">Success</span>';
            case 'failed':
            case 'failure':
                return '<span class="badge badge-danger">Failed</span>';
            case 'banned':
            case 'locked':
                return '<span class="badge badge-warning">Banned/Locked</span>';
            default:
                return '<span class="badge badge-secondary">' . self::escapeCell(ucfirst((string) $status)) . '</span>';
        }
    }

    /**
     * Escape a plain-text value for a DataTables cell, which the grid renders as HTML.
     * Values already escaped when stored are not escaped twice.
     */
    private static function escapeCell($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8', false);
    }
}
