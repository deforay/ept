<?php

use Application_Service_Common as Common;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Pt_Commons_ImportTemplate as ImportTemplate;
use Pt_Commons_MiscUtility as MiscUtility;

class Application_Model_DbTable_DataManagers extends Zend_Db_Table_Abstract
{
    protected $_name = 'data_manager';
    protected $_primary = ['dm_id'];

    /**
     * Any email change through this table also resets that address's delivery status.
     * A new password also ends the API sign-in made with the old one: the app signs in
     * again. A caller that keeps the token passes auth_token itself. Turning an
     * account off ends its API sign-in the same way.
     */
    public function update(array $data, $where)
    {
        if (array_key_exists('password', $data) && !array_key_exists('auth_token', $data)) {
            $data['auth_token'] = null;
        }
        if (array_key_exists('status', $data) && strtolower(trim((string) $data['status'])) !== 'active') {
            $data['auth_token'] = null;
        }
        return parent::update(Pt_Commons_MiscUtility::withEmailStatusReset($data, ['primary_email' => 'primary_email_status', 'secondary_email' => 'secondary_email_status'], $this->getAdapter()), $where);
    }

    public static function sameEmail($a, $b): bool
    {
        return strtolower(trim((string) $a)) === strtolower(trim((string) $b));
    }

    /**
     * new_email only means a change is awaiting verification when it differs from
     * primary_email. The profile-review flow used to copy the unchanged address into it,
     * which made the app send "change from X to X" verification mails.
     */
    public static function hasPendingEmailChange($row): bool
    {
        return !empty($row) && trim((string) ($row['new_email'] ?? '')) !== ''
            && !self::sameEmail($row['new_email'], $row['primary_email'] ?? '');
    }

    /**
     * Request-scoped memo caches for the PTCC bulk import. The participant table
     * is never mutated during an import, so these location lookups return the
     * same result for every row that shares a country/state/location and can be
     * safely reused instead of re-running the same DISTINCT/GROUP BY scans per row.
     */
    private array $ptccProvinceListCache = [];
    private array $ptccDistrictListCache = [];

    /** Labels the data manager form shows, for the audit log. */
    private const AUDIT_FIELD_LABELS = [
        'primary_email' => 'Login (Primary e-mail)',
        'password' => 'Password',
        'institute' => 'Institute',
        'first_name' => 'User First Name',
        'last_name' => 'User Last Name',
        'secondary_email' => 'Secondary e-mail Address',
        'mobile' => 'Cell Phone Number',
        'phone' => 'Phone Number',
        'qc_access' => 'QC Access',
        'enable_adding_test_response_date' => 'Enable Adding Response Date',
        'enable_choosing_mode_of_receipt' => 'Enable Choosing Mode of Receipt',
        'view_only_access' => 'Enable View-Only Access',
        'status' => 'Status',
        'country_id' => 'Country',
        'language' => 'Language',
    ];

    /**
     * Audit log entity for one data manager row.
     *
     * @return array{type: string, id: mixed, label: string}
     */
    public static function auditEntity($row): array
    {
        return ['type' => 'data-manager', 'id' => $row['dm_id'] ?? null, 'label' => trim((string) ($row['primary_email'] ?? ''))];
    }

    /**
     * The data manager's editable fields as the audit log compares them, or
     * null when the row cannot be read.
     *
     * @return array<string, mixed>|null
     */
    public function auditSnapshot(int $dmId): ?array
    {
        try {
            $db = $this->getAdapter();
            $row = $db->fetchRow($db->select()->from(['dm' => $this->_name])
                ->joinLeft(['c' => 'countries'], 'c.id = dm.country_id', ['country_name' => 'iso_name'])
                ->where('dm.dm_id = ?', $dmId));
            if (!$row) {
                return null;
            }
            $snapshot = ['data_manager_type' => $row['data_manager_type']];
            foreach (array_keys(self::AUDIT_FIELD_LABELS) as $field) {
                $snapshot[$field] = $row[$field] ?? null;
            }
            $snapshot['country_id'] = $row['country_name'] ?? $row['country_id'];
            $snapshot['areas'] = array_map(
                static fn ($area) => implode(' / ', array_filter([$area['iso_name'], $area['state'], $area['district']], static fn ($v) => (string) $v !== '')),
                $db->fetchAll($db->select()->from(['m' => 'ptcc_countries_map'], ['state', 'district'])
                    ->joinLeft(['c' => 'countries'], 'c.id = m.country_id', ['iso_name'])
                    ->where('m.ptcc_id = ?', $dmId)
                    ->order(['c.iso_name', 'm.state', 'm.district']))
            );
            return $snapshot;
        } catch (Throwable $e) {
            Pt_Commons_LoggerUtility::logWarning('Data manager audit snapshot failed: ' . $e->getMessage(), ['dm_id' => $dmId]);
            return null;
        }
    }

    /**
     * Participant ids mapped to one data manager.
     *
     * @return list<int>
     */
    public function mappedParticipantIds(int $dmId): array
    {
        try {
            $db = $this->getAdapter();
            return array_map('intval', $db->fetchCol($db->select()->from('participant_manager_map', ['participant_id'])->where('dm_id = ?', $dmId)));
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Write one audit entry about a data manager. With $before, it lists what
     * changed. With $beforeLabs, it lists the labs mapped and unmapped. An
     * unmapped lab or a status change alters who can submit results, so the
     * entry is flagged.
     *
     * @param array<string, mixed>|null $before from auditSnapshot(), read before the save
     * @param list<int>|null $beforeLabs from mappedParticipantIds(), read before the save
     */
    public function auditDataManager(string $statement, int $dmId, ?array $before = null, ?array $beforeLabs = null, string $type = 'participants'): void
    {
        $after = $this->auditSnapshot($dmId);
        $email = trim((string) ($after['primary_email'] ?? $before['primary_email'] ?? ''));
        $extra = [
            'entity' => ['type' => 'data-manager', 'id' => $dmId, 'label' => $email],
            'importantFields' => ['status'],
            'reason' => 'Changes who can submit results for the mapped labs',
        ];
        if ($before !== null && $after !== null) {
            $extra['changes'] = Application_Model_DbTable_AuditLog::changes($before, $after, self::AUDIT_FIELD_LABELS);
        } elseif ($after !== null) {
            $extra['facts'] = array_filter([
                'Status' => $after['status'] ?? null,
                'Country' => $after['country_id'] ?? null,
            ], static fn ($v) => $v !== null && $v !== '');
        }
        if ($beforeLabs !== null) {
            $afterLabs = $this->mappedParticipantIds($dmId);
            $mapped = array_values(array_diff($afterLabs, $beforeLabs));
            $unmapped = array_values(array_diff($beforeLabs, $afterLabs));
            $names = Application_Model_DbTable_Participants::auditLabels(array_merge($mapped, $unmapped));
            $rows = [];
            foreach ($mapped as $id) {
                $rows[] = 'Mapped: ' . ($names[$id] ?? $id);
            }
            foreach ($unmapped as $id) {
                $rows[] = 'Unmapped: ' . ($names[$id] ?? $id);
            }
            $extra['facts'] = ($extra['facts'] ?? []) + [
                'Labs mapped' => count($mapped),
                'Labs unmapped' => count($unmapped),
                'Mapped Participants' => count($afterLabs),
            ];
            if ($rows !== []) {
                $extra['list'] = ['title' => 'Labs', 'rows' => $rows];
                if (isset($extra['changes']) && $extra['changes'] === []) {
                    // The labs changed, so the entry must not say nothing changed.
                    unset($extra['changes']);
                }
            }
            if ($unmapped !== []) {
                $extra['important'] = true;
            }
        }
        Application_Model_DbTable_AuditLog::record($statement . ($email !== '' ? ' - ' . $email : ''), $type, $extra);
    }

    public function addUser($params)
    {
        $authNameSpace = new Zend_Session_Namespace('administrators');
        $data = [
            'first_name' => $params['fname'],
            'last_name' => $params['lname'],
            'institute' => $params['institute'],
            'data_manager_type' => (isset($params['ptcc']) && !empty($params['ptcc']) && $params['ptcc'] == 'yes') ? 'ptcc' : 'manager',
            'country_id' => $params['countryId'], // for datamanaer add
            // 'country_id' => $params['country'][0],
            'phone' => $params['phone2'],
            'mobile' => $params['phone1'],
            'secondary_email' => $params['semail'],
            'primary_email' => $params['dmUserId'],
            'force_password_reset' => 1,
            'qc_access' => $params['qcAccess'],
            'enable_adding_test_response_date' => $params['receiptDateOption'],
            'enable_choosing_mode_of_receipt' => $params['modeOfReceiptOption'],
            'view_only_access' => $params['viewOnlyAccess'] ?? 'no',
            'status' => $params['status'],
            'created_by' => $authNameSpace->admin_id,
            'created_on' => new Zend_Db_Expr('now()'),
        ];
        if (isset($params['dmPassword']) && !empty($params['dmPassword'])) {
            $password = Common::passwordHash($params['dmPassword']);
            $data['password'] = $password;
        }
        $isPtcc = (isset($params['ptcc']) && $params['ptcc'] == 'yes') ? true : false;

        $dmId = $this->insert($data);
        if ($dmId === false || $dmId === 0) {
            return 0;
        }
        if ($dmId > 0) {
            $params['participantsList'] = isset($params['allparticipant']) ? Common::removeEmpty($this->decodeParticipantList($params['allparticipant'])) : [];
            $mapResult = $this->dmParticipantMap($params, $dmId, $isPtcc);
            // Surface mapping failures so the admin sees a notice on the
            // listing page instead of a silent "DM created, no mappings" state.
            if (!$isPtcc && is_array($mapResult) && isset($mapResult['ok']) && $mapResult['ok'] === false) {
                $alert = new Zend_Session_Namespace('alertSpace');
                // The layouts show ->message. This was set as ->alertMsg before, and never shown.
                $alert->message = Zend_Registry::get('translate')->_('Data Manager was created, but participant mapping was not saved. Open the Data Manager and map participants from there.');
                Pt_Commons_LoggerUtility::logError('addUser: participant mapping skipped', [
                    'dm_id' => $dmId,
                    'allparticipant_raw' => isset($params['allparticipant']) ? (is_string($params['allparticipant']) ? mb_substr($params['allparticipant'], 0, 200) : gettype($params['allparticipant'])) : 'missing',
                    'participants_count' => count($params['participantsList']),
                    'map_error' => $mapResult['error'] ?? 'unknown',
                ]);
            }

            $this->auditDataManager('Added a new data manager', (int) $dmId, null, []);
        }
        return $dmId;
    }

    public function getAllUsers($parameters)
    {

        $translator = Zend_Registry::get('translate');

        /* Array of database columns which should be read and sent back to DataTables. Use a space where
         * you want to insert a non-database field (for example a counter or static image)
         */
        // Index 0 is the bulk-select checkbox column — not searchable/sortable,
        // empty placeholder keeps DataTables column index in sync with $aColumns.
        // The admin Data Managers page asks for the compact layout: name, contact,
        // mapped participants and actions. The PTCC and participant-side lists keep
        // one column per field.
        $isPtccList = isset($parameters['ptcc']) && $parameters['ptcc'] == 1;
        $compact = !$isPtccList && !empty($parameters['compact']);
        // Each compact column searches every field it shows.
        if ($isPtccList) {
            $aColumns = ['', 'u.first_name', 'u.last_name', 'u.mobile', 'u.primary_email', 'u.status', 'c.iso_name', 'state', 'district', ''];
            $participantSearchIdx = 9;
        } elseif ($compact) {
            $aColumns = ['', 'u.first_name', 'u.primary_email', '', ''];
            $participantSearchIdx = 3;
        } else {
            $aColumns = ['', 'u.first_name', 'u.last_name', 'u.institute', 'u.mobile', 'u.primary_email', 'u.status', ''];
            $participantSearchIdx = 7;
        }

        // Blank values go last in either direction, so a sort by name opens on
        // named records rather than the few imported without one. Bare names
        // (state, district) are select aliases and stay as they are.
        $orderColumns = array_map(
            static fn (string $c): ?string => $c === '' ? null : (str_contains($c, '.') ? "(NULLIF(TRIM($c), '') IS NULL), $c" : $c),
            $aColumns
        );
        $globalColumns = $compact
            ? ['u.first_name', 'u.last_name', 'u.institute', 'u.mobile', 'u.primary_email', 'u.status']
            : $aColumns;
        // Per-column search. The participants column is searched separately after the query is built.
        $columnSearch = $aColumns;
        $columnSearch[$participantSearchIdx] = null;
        if ($compact) {
            $columnSearch[1] = ['u.first_name', 'u.last_name', 'u.institute', "CONCAT(u.first_name, ' ', u.last_name)"];
            $columnSearch[2] = ['u.primary_email', 'u.mobile'];
        }

        $sQuery = $this->getAdapter()->select()
            ->from(['u' => $this->_name], [new Zend_Db_Expr('SQL_CALC_FOUND_ROWS *')])
            ->group('u.dm_id');

        if (isset($parameters['ptcc']) && $parameters['ptcc'] == 1) {
            $sQuery = $sQuery->where("data_manager_type = 'ptcc'");
        } else {
            $sQuery = $sQuery->where("(data_manager_type like 'manager')");
        }
        $adminNameSpace = new Zend_Session_Namespace('administrators');
        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        if (!empty($authNameSpace->dm_id) && empty($adminNameSpace->admin_id)) {
            $sQuery = $sQuery
                ->where('u.dm_id IN (SELECT dm_id FROM participant_manager_map WHERE participant_id IN (SELECT participant_id FROM participant_manager_map WHERE dm_id = ?))', $authNameSpace->dm_id);
        }
        if (isset($parameters['ptcc']) && $parameters['ptcc'] == 1) {
            $sQuery = $sQuery->joinLeft(['pcm' => 'ptcc_countries_map'], 'pcm.ptcc_id=u.dm_id', [
                'state' => new Zend_Db_Expr("GROUP_CONCAT(DISTINCT pcm.state SEPARATOR ', ')"),
                'district' => new Zend_Db_Expr("GROUP_CONCAT(DISTINCT pcm.district SEPARATOR ', ')"),
            ]);
            $sQuery = $sQuery->joinLeft(['c' => 'countries'], 'c.id=pcm.country_id', ['c.iso_name']);
        }

        if (isset($parameters['statusFilter']) && $parameters['statusFilter'] != '') {
            $sQuery = $sQuery->where('u.status = ?', $parameters['statusFilter']);
        }
        if (isset($parameters['mappingFilter']) && $parameters['mappingFilter'] !== '') {
            if ($parameters['mappingFilter'] === 'unmapped') {
                // Inactive + unmapped DMs aren't interesting — only flag active ones
                $sQuery = $sQuery->where("u.status = 'active'")
                    ->where('NOT EXISTS (SELECT 1 FROM participant_manager_map pmm2 WHERE pmm2.dm_id = u.dm_id)');
            } elseif ($parameters['mappingFilter'] === 'mapped') {
                $sQuery = $sQuery->where('EXISTS (SELECT 1 FROM participant_manager_map pmm2 WHERE pmm2.dm_id = u.dm_id)');
            }
        }

        $db = $this->getAdapter();
        $globalWhere = Pt_Commons_DataTable::searchWhere($db, ['sSearch' => $parameters['sSearch'] ?? ''], $globalColumns);
        $columnWhere = Pt_Commons_DataTable::searchWhere($db, ['sSearch' => ''] + $parameters, $columnSearch);
        foreach ([$globalWhere, $columnWhere] as $where) {
            if ($where !== null) {
                $sQuery->where($where);
            }
        }
        // Apply participants filter via subquery using participant_manager_map
        if (isset($parameters['bSearchable_' . $participantSearchIdx]) && $parameters['bSearchable_' . $participantSearchIdx] == 'true' && ($parameters['sSearch_' . $participantSearchIdx] ?? '') != '') {
            $searchValue = Pt_Commons_DataTable::escapeLike((string) $parameters['sSearch_' . $participantSearchIdx]);

            // Subquery: get dm_ids linked to matching data managers
            $dmSubquery = $this->getAdapter()->select()
                ->from(['pmm' => 'participant_manager_map'], ['pmm.dm_id'])
                ->join(['p' => 'participant'], 'p.participant_id = pmm.participant_id', [])
                ->where(
                    "p.unique_identifier LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR CONCAT(p.first_name, ' ', p.last_name) LIKE ?",
                    '%' . $searchValue . '%'
                );

            $sQuery = $sQuery->where('u.dm_id IN (?)', new Zend_Db_Expr('(' . $dmSubquery->assemble() . ')'));
        }

        Pt_Commons_DataTable::applyOrder($sQuery, $parameters, $orderColumns);
        Pt_Commons_DataTable::applyPaging($sQuery, $parameters);

        $rResult = $this->getAdapter()->fetchAll($sQuery);

        /* Data set length after filtering */
        $iTotal = $iFilteredTotal = $this->getAdapter()->fetchOne('SELECT FOUND_ROWS()');

        /* Lightweight count of mapped participants per DM on this page — the full list
           is loaded on demand via AJAX when the user expands a row. */
        $participantCountByDm = [];
        $pageDmIds = array_column($rResult, 'dm_id');
        if (!empty($pageDmIds)) {
            $countSelect = $this->getAdapter()->select()
                ->from('participant_manager_map', ['dm_id', 'cnt' => new Zend_Db_Expr('COUNT(*)')])
                ->where('dm_id IN (?)', $pageDmIds)
                ->group('dm_id');
            foreach ($this->getAdapter()->fetchAll($countSelect) as $cntRow) {
                $participantCountByDm[$cntRow['dm_id']] = (int) $cntRow['cnt'];
            }
        }

        /* A manager imported without a name is identified by the participants they
           look after instead, so the row still says who it is. */
        $participantsByNamelessDm = [];
        $participantNamesByDm = [];
        $namelessDmIds = array_column(array_filter($rResult, fn ($r) => trim(($r['first_name'] ?? '') . ($r['last_name'] ?? '')) === ''), 'dm_id');
        // The compact layout also names the participants of a manager who looks
        // after one or two, so most rows need no click to see who they are.
        if ($compact) {
            foreach ($participantCountByDm as $countDmId => $countValue) {
                if ($countValue <= 2) {
                    $namelessDmIds[] = $countDmId;
                }
            }
            $namelessDmIds = array_values(array_unique($namelessDmIds));
        }
        if (!empty($namelessDmIds)) {
            $nameSelect = $this->getAdapter()->select()
                ->from(['pmm' => 'participant_manager_map'], ['dm_id'])
                ->join(['p' => 'participant'], 'p.participant_id = pmm.participant_id', [
                    // "Lab name (ID)", or just the ID when the lab has no name either.
                    // The compact layout leads with the ID, since many managers are
                    // named after their lab and a truncated name would repeat theirs.
                    'label' => new Zend_Db_Expr($compact
                        ? 'IF(' . Application_Model_DbTable_Participants::participantNameExpr('p') . " = '', p.unique_identifier, CONCAT(p.unique_identifier, ' · ', " . Application_Model_DbTable_Participants::participantNameExpr('p') . '))'
                        : 'IF(' . Application_Model_DbTable_Participants::participantNameExpr('p') . " = '', p.unique_identifier, CONCAT(" . Application_Model_DbTable_Participants::participantNameExpr('p') . ", ' (', p.unique_identifier, ')'))"),
                    'uid' => 'p.unique_identifier',
                    'pname' => new Zend_Db_Expr(Application_Model_DbTable_Participants::participantNameExpr('p')),
                ])
                ->where('pmm.dm_id IN (?)', $namelessDmIds)
                ->order('p.unique_identifier');
            foreach ($this->getAdapter()->fetchAll($nameSelect) as $nameRow) {
                // Escaped without re-encoding, since some names are stored already escaped
                $participantsByNamelessDm[$nameRow['dm_id']][] = htmlspecialchars(trim(preg_replace('/\s+/', ' ', (string) $nameRow['label'])), ENT_QUOTES, 'UTF-8', false);
                $participantNamesByDm[$nameRow['dm_id']][] = [(string) $nameRow['uid'], (string) $nameRow['pname']];
            }
        }
        // Coloured by how much it needs attention: a bounce is a real address that
        // failed, an invalid one is usually a made-up import address, and login-only
        // accounts are expected to have no mailbox.
        $undeliverableLabels = [
            'hard_bounce' => [$translator->_('Bounced'), 'is-danger'],
            'invalid_domain' => [$translator->_('Undeliverable'), 'is-warning'],
            'invalid_syntax' => [$translator->_('Undeliverable'), 'is-warning'],
            'login_only' => [$translator->_('Login only'), 'is-muted'],
        ];

        /*
         * Output
         */
        $output = [
            'sEcho' => (int) ($parameters['sEcho'] ?? 0),
            'iTotalRecords' => $iTotal,
            'iTotalDisplayRecords' => $iFilteredTotal,
            'aaData' => [],
        ];
        foreach ($rResult as $aRow) {
            $row = [];
            //if(isset($aRow['participant_id'])&& $aRow['participant_id']!=''){
            //$participantDetails='<a href="javascript:void(0);" onclick="layoutModal(\'/admin/participants/view-participants/id/'.$aRow['participant_id'].'\',\'980\',\'500\');" class="btn btn-primary btn-xs"><i class="icon-search"></i></a>';
            //}else{
            //$participantDetails='';
            //}
            $row[] = '<input type="checkbox" class="dm-select" value="' . (int) $aRow['dm_id']
                . '" data-email="' . htmlspecialchars((string) $aRow['primary_email'], ENT_QUOTES, 'UTF-8') . '" />';
            $isActive = strtolower($aRow['status'] ?? '') === 'active';
            $pCount = $participantCountByDm[$aRow['dm_id']] ?? 0;
            $labels = $participantsByNamelessDm[$aRow['dm_id']] ?? [];
            if ($compact) {
                $fullName = trim(($aRow['first_name'] ?? '') . ' ' . ($aRow['last_name'] ?? ''));
                $nameCell = $fullName === ''
                    ? '<span class="dm-noname">' . $translator->_('No name') . '</span>'
                    : htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8', false);
                if (!$isActive) {
                    $nameCell .= ' <span class="list-status-badge">' . $translator->_(ucwords($aRow['status'] ?? '')) . '</span>';
                }
                if (trim((string) ($aRow['institute'] ?? '')) !== '') {
                    $nameCell .= '<span class="list-cell-sub">' . htmlspecialchars((string) $aRow['institute'], ENT_QUOTES, 'UTF-8', false) . '</span>';
                }
                $row[] = $nameCell;

                // Escaped without re-encoding, since some values are stored already escaped
                $contactCell = htmlspecialchars((string) $aRow['primary_email'], ENT_QUOTES, 'UTF-8', false);
                if (trim((string) ($aRow['mobile'] ?? '')) !== '') {
                    $contactCell .= '<span class="list-cell-sub is-numeric">' . htmlspecialchars((string) $aRow['mobile'], ENT_QUOTES, 'UTF-8', false) . '</span>';
                }
                $emailStatus = $aRow['primary_email_status'] ?? '';
                if (isset($undeliverableLabels[$emailStatus])) {
                    [$flagText, $flagClass] = $undeliverableLabels[$emailStatus];
                    $contactCell .= ' <span class="dm-email-flag ' . $flagClass . '" title="' . htmlspecialchars($translator->_('ePT does not send email to this address.'), ENT_QUOTES, 'UTF-8') . '">' . $flagText . '</span>';
                }
                $row[] = $contactCell;

                if ($pCount === 0) {
                    // Only an active manager without participants needs attention
                    $row[] = '<em class="text-muted' . ($isActive ? ' unmapped-tag' : '') . '" style="font-size:11px;">' . $translator->_('None mapped') . '</em>';
                } else {
                    $chipLabel = $pCount === 1 ? $translator->_('1 participant') : sprintf($translator->_('%d participants'), $pCount);
                    $mapCell = '<a href="javascript:void(0);" class="btn btn-default btn-xs map-chip toggle-participant-row" data-dm-id="' . (int) $aRow['dm_id'] . '"><i class="icon-user"></i> ' . $chipLabel . ' <i class="icon-caret-down map-chip-caret"></i></a>';
                    // A manager named after its lab would see that name twice in the
                    // row, so a participant whose name is the manager's name, or its
                    // start ("Lab X" for manager "Lab X Pathology"), shows its ID only.
                    $norm = static fn (string $v): string => mb_strtolower(preg_replace('/\s+/', ' ', trim(html_entity_decode($v, ENT_QUOTES, 'UTF-8'))));
                    $sameName = static fn (string $a, string $b): bool => $norm($a) !== '' && str_starts_with($norm($b), $norm($a));
                    foreach ($pCount <= 2 ? $labels : [] as $i => $label) {
                        [$uid, $pName] = $participantNamesByDm[$aRow['dm_id']][$i] ?? ['', ''];
                        if ($uid !== '' && $sameName($pName, $fullName)) {
                            $label = htmlspecialchars($uid, ENT_QUOTES, 'UTF-8', false);
                        }
                        $mapCell .= '<span class="list-cell-sub">' . $label . '</span>';
                    }
                    $row[] = $mapCell;
                }
            } elseif (trim(($aRow['first_name'] ?? '') . ($aRow['last_name'] ?? '')) === '') {
                $more = count($labels) > 1 ? ' ' . sprintf($translator->_('+%d more'), count($labels) - 1) : '';
                $row[] = '<span class="dm-noname">' . $translator->_('No name') . '</span>'
                    . ($labels ? '<span class="dm-noname-hint">' . $labels[0] . $more . '</span>' : '');
            } else {
                $row[] = htmlspecialchars((string) $aRow['first_name'], ENT_QUOTES, 'UTF-8', false);
            }
            if (!$compact) {
                $row[] = htmlspecialchars((string) $aRow['last_name'], ENT_QUOTES, 'UTF-8', false);
                if (!isset($parameters['ptcc']) || $parameters['ptcc'] != 1) {
                    $row[] = self::escapeCell($aRow['institute']);
                }
                $row[] = self::escapeCell($aRow['mobile']);
                // Escaped without re-encoding, since some values are stored already escaped
                $emailCell = htmlspecialchars((string) $aRow['primary_email'], ENT_QUOTES, 'UTF-8', false);
                $emailStatus = $aRow['primary_email_status'] ?? '';
                if (isset($undeliverableLabels[$emailStatus])) {
                    [$flagText, $flagClass] = $undeliverableLabels[$emailStatus];
                    $emailCell .= ' <span class="dm-email-flag ' . $flagClass . '" title="' . htmlspecialchars($translator->_('ePT does not send email to this address.'), ENT_QUOTES, 'UTF-8') . '">' . $flagText . '</span>';
                }
                $row[] = $emailCell;
                //$row[] = '<a href="javascript:void(0);" onclick="layoutModal(\'/admin/participants/view-participants/id/' . $aRow['dm_id'] . '\',\'980\',\'500\');" >' . $aRow['participantCount'] . '</a>';
                $row[] = $translator->_(ucwords($aRow['status'] ?? ''));
                if (isset($parameters['ptcc']) && $parameters['ptcc'] == 1) {
                    $row[] = self::escapeCell(ucwords((string) ($aRow['iso_name'] ?? '')));
                    $row[] = self::escapeCell(ucwords((string) ($aRow['state'] ?? '')));
                    $row[] = self::escapeCell(ucwords((string) ($aRow['district'] ?? '')));
                }
                /* Mapped Participants column — compact toggle; the list loads on demand */
                if ($pCount === 0) {
                    // Only flag the row as "unmapped" if the DM is active —
                    // inactive + unmapped isn't actionable, so don't highlight it.
                    $unmappedClass = (strtolower($aRow['status'] ?? '') === 'active') ? ' unmapped-tag' : '';
                    $row[] = '<em class="text-muted' . $unmappedClass . '" style="font-size:11px;">' . $translator->_('None mapped') . '</em>';
                } else {
                    $pLabel = sprintf($translator->_('View (%d)'), $pCount);
                    $row[] = '<a href="javascript:void(0);" class="btn btn-primary btn-xs toggle-participant-row" data-dm-id="' . (int) $aRow['dm_id'] . '"><i class="icon-user"></i> ' . $pLabel . '</a>';
                }
            }

            $fromParticipant = isset($parameters['from']) && $parameters['from'] == 'participant';
            $isPtcc = isset($aRow['data_manager_type']) && $aRow['data_manager_type'] == 'ptcc';
            $urlPrefix = $fromParticipant ? '' : '/admin';
            $editUrl = '/admin/data-managers/edit/id/' . (int) $aRow['dm_id'] . ($isPtcc ? '/ptcc/1' : '');
            $resetUrl = $urlPrefix . '/data-managers/reset-password/id/' . (int) $aRow['dm_id'];
            $changeEmailUrl = $urlPrefix . '/data-managers/change-primary-email/id/' . (int) $aRow['dm_id'];

            // Six actions in one cell sprawled across the row. Grouped into pairs on
            // their own lines instead: the two that change the record (Edit, Map) above
            // the two that change credentials (Password, Email). Nothing is hidden —
            // shorter labels and a clearer icon per action do the compacting.
            // Each action keeps its own colour so the cell can be read at a glance:
            // amber edits the record, green opens the mapping modal, blue touches
            // credentials, red leaves the admin UI.
            $recordLine = '';
            $credentialLine = '';
            $extraLine = '';

            if (!$fromParticipant) {
                $recordLine .= '<a href="' . $editUrl . '" class="btn btn-warning btn-xs" title="' . $translator->_('Edit this data manager') . '"><i class="icon-pencil"></i> ' . $translator->_('Edit') . '</a>';
            }
            if (!$fromParticipant && !$isPtcc) {
                // icon-link, not icon-user: this associates participants with the
                // manager, and a person icon already means "the participant list".
                $recordLine .= '<a href="javascript:void(0);" class="btn btn-success btn-xs" title="' . $translator->_('Map participants to this data manager') . '" onclick="layoutModal(\'/admin/participants/participant-manager-map/id/' . (int) $aRow['dm_id'] . '/modal/1\',\'1150\',\'700\');"><i class="icon-link"></i> ' . $translator->_('Map') . '</a>';
            }

            $credentialLine .= '<a href="javascript:void(0);" class="btn btn-info btn-xs" title="' . $translator->_('Reset this user\'s password') . '" onclick="layoutModal(\'' . $resetUrl . '\',\'1000\',\'720\');"><i class="icon-key"></i> ' . $translator->_('Password') . '</a>';
            $credentialLine .= '<a href="javascript:void(0);" class="btn btn-default btn-xs" title="' . $translator->_('Change the primary email address') . '" onclick="layoutModal(\'' . $changeEmailUrl . '\',\'700\',\'520\');"><i class="icon-envelope"></i> ' . $translator->_('Email') . '</a>';

            // "View as Participant" — only rendered for admins with the
            // view-as-participant privilege. Opens in a new tab so the
            // admin's current admin-side workflow isn't disrupted. It leaves the
            // admin UI entirely and is audited, so it keeps its own red colour.
            if (!$fromParticipant) {
                $adminSession = new Zend_Session_Namespace('administrators');
                $adminPrivileges = array_map('trim', explode(',', (string) ($adminSession->privileges ?? '')));
                if (in_array('view-as-participant', $adminPrivileges, true) && strtolower($aRow['status'] ?? '') === 'active') {
                    $viewAsUrl = '/admin/impersonate/start?dm_id=' . (int) $aRow['dm_id'];
                    $extraLine .= '<a href="' . $viewAsUrl . '" target="_blank" rel="noopener" class="btn btn-danger btn-xs" title="' . $translator->_('Opens the participant UI as this user. Audited.') . '"><i class="icon-eye-open"></i> ' . $translator->_('View as') . '</a>';
                }
            }

            if ($compact) {
                // One line of quiet buttons. Only View as stays red, because it
                // leaves the admin UI and is audited.
                // Edit keeps its own soft amber (is-edit), so it stands apart from the rest
                // Edit stays a button. Map, Password, Email and View as go in a More
                // menu, so ten rows are not fifty buttons. The menu entries reuse each
                // link's markup, so their modal handlers still apply.
                $edit = str_replace('btn btn-warning btn-xs', 'btn btn-default btn-xs is-edit', $recordLine);
                $menuLinks = [];
                if (preg_match_all('/<a [^>]*>.*?<\/a>/', $edit . $credentialLine, $m)) {
                    foreach ($m[0] as $link) {
                        if (str_contains($link, 'is-edit')) {
                            continue;
                        }
                        $menuLinks[] = '<li>' . preg_replace('/ class="[^"]*"/', '', $link, 1) . '</li>';
                    }
                }
                $edit = preg_match('/<a [^>]*is-edit[^>]*>.*?<\/a>/', $edit, $em) ? $em[0] : '';
                if ($extraLine !== '') {
                    // View as leaves the admin UI and is audited: set apart, in red.
                    $menuLinks[] = '<li class="divider"></li>';
                    $menuLinks[] = '<li class="is-view-as">' . preg_replace('/ class="[^"]*"/', '', $extraLine, 1) . '</li>';
                }
                $more = $menuLinks === [] ? '' : '<div class="dropdown row-more">'
                    . '<a href="javascript:void(0);" class="btn btn-default btn-xs dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">'
                    . $translator->_('More') . ' <span class="caret"></span></a>'
                    . '<ul class="dropdown-menu">' . implode('', $menuLinks) . '</ul></div>';
                $row[] = '<div class="row-action-lines"><div class="row-action-line">' . $edit . $more . '</div></div>';
                $output['aaData'][] = $row;
                continue;
            }

            $actions = '';
            // Two lines, not three: View as rides with the record actions. Its red
            // still marks it as the one that leaves the admin UI.
            foreach ([$recordLine . $extraLine, $credentialLine] as $line) {
                if ($line !== '') {
                    $actions .= '<div class="row-action-line">' . $line . '</div>';
                }
            }
            // is-colored: these five actions are colour-coded, so this cell opts out
            // of the card treatment's quietening of the generic button colours.
            $row[] = '<div class="row-action-lines is-colored">' . $actions . '</div>';

            $output['aaData'][] = $row;
        }

        echo json_encode($output);
    }

    public function getUserDetails($userId)
    {
        if (isset($userId) && !empty($userId) && !is_numeric($userId)) {
            $sql = $this->select()->from('data_manager')->where('primary_email = ?', $userId);
            return $this->fetchRow($sql);
        } else {
            return false;
        }
    }

    public function fetchUserCuntryMap($userId, $type = null, $ptcc = false)
    {
        $sql = $this->getAdapter()->select()->from('ptcc_countries_map')->where('ptcc_id = ?', $userId);
        $response = $this->getAdapter()->fetchAll($sql);
        if ($type == 'implode') {
            $countryList = [];
            foreach ($response as $cu) {
                if ($ptcc) {
                    $countryList['country'][] = $cu['country_id'];
                    $countryList['state'][] = $cu['state'];
                    $countryList['district'][] = $cu['district'];
                } else {
                    $countryList[] = $cu['country_id'];
                }
            }
            return $countryList;
        }
        return $response;
    }

    public function getUserDetailsBySystemId($userSystemId)
    {
        $sql = $this->select()->from('data_manager')->where('dm_id = ?', $userSystemId);
        return $this->fetchRow($sql);
    }

    /**
     * Saves a data manager's own contact details from My Login Information. Only these
     * fields are written, for the dm_id the caller takes from the session. Login email,
     * password, status, access options and participant links are never changed here.
     */
    public function updateOwnInfo(int $dmId, array $params): int
    {
        $data = [
            'first_name' => trim((string) ($params['fname'] ?? '')) ?: null,
            'last_name' => trim((string) ($params['lname'] ?? '')) ?: null,
            'mobile' => trim((string) ($params['phone1'] ?? '')) ?: null,
            'phone' => trim((string) ($params['phone2'] ?? '')) ?: null,
            'secondary_email' => trim((string) ($params['semail'] ?? '')) ?: null,
            'updated_on' => new Zend_Db_Expr('now()'),
        ];
        $language = trim((string) ($params['language'] ?? ''));
        if ($language !== '') {
            $data['language'] = $language;
        }
        return $this->update($data, ['dm_id = ?' => $dmId]);
    }

    public function updateUser($params)
    {

        $authNameSpace = new Zend_Session_Namespace('administrators');
        $data = [
            'data_manager_type' => (isset($params['ptcc']) && !empty($params['ptcc']) && $params['ptcc'] == 'yes') ? 'ptcc' : 'manager',
            'country_id' => $params['countryId'],
            'first_name' => $params['fname'],
            'last_name' => $params['lname'],
            'phone' => $params['phone2'],
            'mobile' => $params['phone1'],
            'secondary_email' => $params['semail'],
            'updated_by' => $authNameSpace->admin_id,
            'updated_on' => new Zend_Db_Expr('now()'),
        ];

        if (
            isset($params['pemail']) && $params['pemail'] != '' &&
            isset($params['oldpemail']) && $params['oldpemail'] != '' &&
            !self::sameEmail($params['oldpemail'], $params['pemail'])
        ) {
            $data['new_email'] = $params['pemail'];
        }
        if (isset($params['pemail']) && $params['pemail'] != '') {
            $data['primary_email'] = $params['pemail'];
        }
        if (isset($params['oldpemail']) && $params['oldpemail'] != '') {
            $data['primary_email'] = $params['oldpemail'];
        }
        if (isset($params['institute']) && $params['institute'] != '') {
            $data['institute'] = $params['institute'];
        }
        if (isset($params['qcAccess']) && $params['qcAccess'] != '') {
            $data['qc_access'] = $params['qcAccess'];
        }
        if (isset($params['receiptDateOption']) && $params['receiptDateOption'] != '') {
            $data['enable_adding_test_response_date'] = $params['receiptDateOption'];
        }
        if (isset($params['modeOfReceiptOption']) && $params['modeOfReceiptOption'] != '') {
            $data['enable_choosing_mode_of_receipt'] = $params['modeOfReceiptOption'];
        }
        if (isset($params['viewOnlyAccess']) && $params['viewOnlyAccess'] != '') {
            $data['view_only_access'] = $params['viewOnlyAccess'];
        }
        if (isset($params['dmPassword']) && !empty($params['dmPassword'])) {
            $password = Common::passwordHash($params['dmPassword']);
            $data['password'] = $password;
            $data['force_password_reset'] = 1;
        }
        if (isset($params['status']) && $params['status'] != '') {
            $data['status'] = $params['status'];
        }
        if (isset($params['language']) && $params['language'] != '') {
            $data['language'] = $params['language'];
        }

        $isPtcc = (isset($params['ptcc']) && $params['ptcc'] == 'yes') ? true : false;

        $dmId = (int) $params['userSystemId'];
        if ($dmId !== false && $dmId > 0) {
            $auditBefore = $this->auditSnapshot($dmId);
            $auditBeforeLabs = $this->mappedParticipantIds($dmId);
            $this->update($data, ['dm_id = ?' => $dmId]);
            $params['participantsList'] = isset($params['allparticipant']) ? Common::removeEmpty($this->decodeParticipantList($params['allparticipant'])) : [];
            $this->dmParticipantMap($params, $dmId, $isPtcc);

            $this->auditDataManager('Updated data manager', $dmId, $auditBefore, $auditBeforeLabs);
        }
        return $dmId;
    }

    /**
     * Memoized wrapper around Common::getParticipantsProvinceList. The province
     * list for a country is identical for every PTCC row in a bulk import, so we
     * cache it to avoid re-running the DISTINCT/GROUP BY scan per row.
     */
    private function getProvinceListCached($country)
    {
        $key = (string) $country;
        if (!array_key_exists($key, $this->ptccProvinceListCache)) {
            $common = new Application_Service_Common();
            $this->ptccProvinceListCache[$key] = $common->getParticipantsProvinceList($country, 'list');
        }
        return $this->ptccProvinceListCache[$key];
    }

    /** Memoized wrapper around Common::getParticipantsDistrictList; see getProvinceListCached. */
    private function getDistrictListCached($state)
    {
        $key = (string) $state;
        if (!array_key_exists($key, $this->ptccDistrictListCache)) {
            $common = new Application_Service_Common();
            $this->ptccDistrictListCache[$key] = $common->getParticipantsDistrictList($state, 'list');
        }
        return $this->ptccDistrictListCache[$key];
    }

    public function mapPtccLocations($params, $dmId)
    {
        $db = Zend_Db_Table_Abstract::getAdapter();
        // Each picked province goes under the country it belongs to, and each
        // picked district under its province. A country or province with
        // nothing narrower picked inside it is covered whole.
        $provinces = (array) ($params['province'] ?? []);
        $districts = (array) ($params['district'] ?? []);
        foreach ((array) $params['country'] as $country) {
            $countryProvinces = array_values(array_intersect($provinces, (array) $this->getProvinceListCached($country)));
            if ($countryProvinces === []) {
                $db->insert('ptcc_countries_map', ['ptcc_id' => $dmId, 'country_id' => $country]);
                continue;
            }
            foreach ($countryProvinces as $state) {
                $stateDistricts = array_values(array_intersect($districts, (array) $this->getDistrictListCached($state)));
                if ($stateDistricts === []) {
                    $db->insert('ptcc_countries_map', ['ptcc_id' => $dmId, 'country_id' => $country, 'state' => $state]);
                    continue;
                }
                foreach ($stateDistricts as $district) {
                    $db->insert('ptcc_countries_map', ['ptcc_id' => $dmId, 'country_id' => $country, 'state' => $state, 'district' => $district]);
                }
            }
        }
    }
    public function updateForceProfileCheckByEmail($email, $result = '')
    {
        $decodedEmail = base64_decode($email);
        $row = $this->fetchRow(
            $this->select()
                ->where('new_email = ?', $decodedEmail)
                ->where('new_email IS NOT NULL')
        );
        $newEmail = null;
        if (is_array($result) && !empty($result['new_email'])) {
            $newEmail = $result['new_email'];
        } elseif ($row && !empty($row['new_email'])) {
            $newEmail = $row['new_email'];
        }
        if ($newEmail !== null) {
            return $this->update(
                ['force_profile_check' => 'no', 'primary_email' => $newEmail, 'new_email' => null],
                ['new_email = ?' => $decodedEmail]
            );
        }
        return $this->update(
            ['force_profile_check' => 'no'],
            ['primary_email = ?' => $decodedEmail]
        );
    }

    public function resetpasswordForEmail($email)
    {

        $sql = $this->select()->from('data_manager')
            ->where('primary_email = ?', $email);
        return $this->fetchRow($sql);
    }

    public function getAllDataManagers($ptcc)
    {
        $sql = $this->select()->order('first_name');
        if (!$ptcc) {
            $sql = $sql->where("data_manager_type = 'manager'");
        }
        return $this->fetchAll($sql);
    }

    public function updatePasswordFromAdmin($email, $newpassword, $forcePasswordReset = false)
    {
        $newpassword = Common::passwordHash($newpassword);
        $noOfRows = $this->update(
            ['password' => $newpassword, 'force_password_reset' => $forcePasswordReset ? 1 : 0],
            ['primary_email = ?' => $email]
        );
        return $noOfRows == 1;
    }

    public function updatePassword($oldpassword, $newpassword)
    {
        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        $email = $authNameSpace->email;
        $result = $this->fethDataByCredentials(trim($email), trim($oldpassword));
        $passwordVerify = true;
        if (isset($result) && !empty($result)) {
            $passwordVerify = password_verify((string) $oldpassword, (string) $result['password']);
        }
        if ($passwordVerify) {
            $newpassword = Common::passwordHash($newpassword);
            // Only while the password just checked is still the stored one, so a
            // reset in between is not overwritten.
            $noOfRows = $this->update(
                ['password' => $newpassword, 'force_password_reset' => 0],
                ['primary_email = ?' => $email, 'password = ?' => (string) $result['password']]
            );
            if ($noOfRows != null && $noOfRows == 1) {
                $authNameSpace->forcePasswordReset = 0;
                // The user's own change keeps this session signed in.
                $authNameSpace->credentialStamp = Application_Service_AccountStamp::stamp($newpassword);
                return true;
            } else {
                return false;
            }
        }
    }

    public function updateLastLogin($dmId)
    {

        $noOfRows = $this->update(['last_login' => new Zend_Db_Expr('now()')], ['dm_id = ?' => $dmId]);
        return $noOfRows == 1;
    }

    public function fetchParticipantDatamanagerSearch($searchParams)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()
            ->from(['u' => $this->_name]);
        //$searchParams = explode(" ", $searchParams);
        //foreach($searchParams as $s){
        if (isset($searchParams) && !empty($searchParams)) {
            $sql = $sql->where('primary_email LIKE ? OR first_name LIKE ? OR last_name LIKE ? OR institute LIKE ?', '%' . $searchParams . '%');
        }
        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        if (isset($searchParams['from']) && $searchParams['from'] == 'participant' && $authNameSpace->ptcc == 1) {
            $sql = $sql->joinLeft(['pmm' => 'participant_manager_map'], 'pmm.dm_id=u.dm_id', ['pmm.dm_id'])
                ->where('pmm.dm_id = ?', $authNameSpace->dm_id);
        } else {
            $sql = $sql->where("data_manager_type != 'ptcc'");
        }
        //}

        return $db->fetchAll($sql);
    }

    public function saveNewPassword($params)
    {
        $password = Common::passwordHash($params['password']);
        $data = [
            'password' => $password,
            'password_reset_token' => null,
            'password_reset_expires_at' => null,
        ];
        if (!empty($params['dm_id'])) {
            $where = ['dm_id = ?' => (int) $params['dm_id']];
        } else {
            $where = ['primary_email = ?' => $params['registeredEmail']];
        }
        $noOfRows = $this->update($data, $where);
        return $noOfRows === 1;
    }

    public function issuePasswordResetToken($email)
    {
        // Login refuses inactive accounts, so a reset link would only lead to
        // a new password that still cannot sign in.
        $row = $this->fetchRow(
            $this->select()->from('data_manager')
                ->where('primary_email = ?', $email)
                ->where('status = ?', 'active')
        );
        if (!$row) {
            return false;
        }
        $token = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', strtotime('+24 hours'));
        $this->update(
            ['password_reset_token' => $token, 'password_reset_expires_at' => $expiresAt],
            ['dm_id = ?' => (int) $row['dm_id']]
        );
        $row['password_reset_token'] = $token;
        $row['password_reset_expires_at'] = $expiresAt;
        return $row;
    }

    public function fetchByPasswordResetToken($token)
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $sql = $this->select()
            ->from('data_manager')
            ->where('password_reset_token = ?', $token)
            ->where('password_reset_expires_at > ?', date('Y-m-d H:i:s'))
            // A link sent before the account was made inactive stops working
            ->where('status = ?', 'active');
        $row = $this->fetchRow($sql);
        return $row ?: null;
    }

    /**
     * Records a pending login email change and returns the one-time token for
     * the confirmation link. Only the token's hash is stored. A new request
     * replaces the previous token, so only the latest link works.
     */
    public function issueEmailChangeToken(int $dmId, string $newEmail): string
    {
        $token = bin2hex(random_bytes(32));
        $this->update([
            'new_email' => $newEmail,
            'email_change_token_hash' => hash('sha256', $token),
            'email_change_expires_at' => date('Y-m-d H:i:s', strtotime('+7 days')),
        ], ['dm_id = ?' => $dmId]);
        return $token;
    }

    /**
     * Applies the pending login email change that a confirmation link points
     * to. Returns the new login email, or null when the token is unknown,
     * expired or used, or when another data manager has taken the address
     * since the change was requested.
     */
    public function confirmEmailChangeToken(string $token): ?string
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $row = $this->fetchRow(
            $this->select()
                ->where('email_change_token_hash = ?', hash('sha256', $token))
                ->where('email_change_expires_at > ?', date('Y-m-d H:i:s'))
        );
        if (!self::hasPendingEmailChange($row)) {
            return null;
        }
        $newEmail = trim((string) $row['new_email']);
        $clash = $this->fetchRow(
            $this->select()
                ->where('dm_id <> ?', (int) $row['dm_id'])
                ->where('LOWER(primary_email) = ?', strtolower($newEmail))
        );
        if ($clash) {
            return null;
        }
        $this->update([
            'primary_email' => $newEmail,
            'new_email' => null,
            'email_change_token_hash' => null,
            'email_change_expires_at' => null,
            'force_profile_check' => 'no',
            'updated_on' => new Zend_Db_Expr('now()'),
        ], ['dm_id = ?' => (int) $row['dm_id']]);
        return $newEmail;
    }

    public function changeForceProfileCheckByEmail($params)
    {
        $dmId = (int) base64_decode((string) $params['dmId']);
        $data = ['force_profile_check' => 'no', 'last_date_for_email_reset' => date('Y-m-d', strtotime('+30 days'))];
        $current = $this->fetchRow(['dm_id = ?' => $dmId]);
        if ($current && !self::sameEmail($current['primary_email'], $params['registeredEmail'])) {
            $data['new_email'] = $params['registeredEmail'];
        }
        return $this->update($data, ['dm_id = ?' => $dmId]);
    }

    public function loginDatamanagerByAPI($params)
    {
        $apiService = new Application_Service_ApiServices();
        $transactionId = Pt_Commons_General::generateULID();
        $payload = [];

        $config = Pt_Commons_SchemeConfig::get('dts');
        $covid19Config = Pt_Commons_SchemeConfig::get('covid19');

        if (!isset($params['userId']) && !isset($params['key'])) {
            return [
                'status' => 'fail',
                'message' => 'Please enter valid login credentials',
            ];
        }

        // The same sign-in lock as the web sign-in, on the same attempt rows, so the
        // API is no way around it.
        // One login ID, checked and used as a string. Any other JSON value is refused.
        if (!is_string($params['userId'] ?? null) || !is_string($params['key'] ?? null)) {
            return [
                'status' => 'fail',
                'message' => 'Please enter valid login credentials',
            ];
        }
        $loginId = trim($params['userId']);
        $throttle = new Application_Service_LoginThrottle();
        if (!$throttle->hold($loginId)) {
            return [
                'status' => 'fail',
                'message' => 'Something went wrong please try again later',
            ];
        }
        $account = $this->fetchDataManagerByEmail($loginId);
        $lock = $throttle->lockState($loginId);
        if (
            ($account && ($account['login_ban'] ?? '') === 'yes')
            || $lock['state'] === 'temporary'
            || ($lock['state'] === 'permanent' && !$account)
        ) {
            $throttle->release();
            return [
                'status' => 'fail',
                'message' => 'Your account is locked. Please try again later or contact the PT Administrator for support.',
            ];
        }
        $attemptId = $throttle->recordAttempt($loginId);
        if ($attemptId === null && $throttle->enabled()) {
            $throttle->release();
            return [
                'status' => 'fail',
                'message' => 'Something went wrong please try again later',
            ];
        }

        // A pending email change counts only when no account has this address as
        // its primary email: the primary account comes first.
        $result = $account ? null : $this->fetchRow(
            $this->select()
                ->where('new_email != primary_email')
                ->where('new_email = ?', $loginId)
        );

        // A banned account is refused before its password is checked, so the answer
        // does not tell whether the password was right.
        if ($result && ($result['login_ban'] ?? '') === 'yes') {
            $throttle->release();
            return [
                'status' => 'fail',
                'message' => 'Your account is locked. Please try again later or contact the PT Administrator for support.',
            ];
        }
        $passwordVerify = true;
        if (isset($result) && !empty($result)) {
            $passwordVerify = password_verify((string) $params['key'], (string) $result['password']);
        }
        if ($result && $passwordVerify) {
            // The password matched, but the sign-in waits for the email change.
            $throttle->markAttempt($attemptId, 'unverified', $result['dm_id']);
            $throttle->release();
            $resultData['resendMail'] = '/api/participant/resend?id=' . base64_encode($result['new_email'] . '##' . $result['primary_email']);
            $payload = [
                'status' => 'fail',
                'message' => 'Please verify the change of your primary email from ' . $result['primary_email'] . ' to ' . $result['new_email'] . ' by clicking on verification link sent to <b>' . $result['new_email'] . '</b>',
                'data' => $resultData,
            ];
            $apiService->addApiTracking($transactionId, $result['dm_id'], 1, 'login', 'common', $_SERVER['REQUEST_URI'], $params, $payload, 'json');
            return $payload;
        }
        /* Check the login credential */
        $result = $this->fetchDataManagerByEmail($loginId);
        $passwordVerify = true;
        if (isset($result) && !empty($result)) {
            $passwordVerify = password_verify((string) $params['key'], (string) $result['password']);
        }
        if (!$result || !$passwordVerify) {
            if ($throttle->enabled() && $throttle->lockState($loginId)['state'] === 'permanent' && $account) {
                $this->setLoginAtempBan($account['primary_email']);
            }
            $throttle->release();
            $payload = [
                'status' => 'fail',
                'message' => 'Please enter valid login credentials',
            ];
            $apiService->addApiTracking($transactionId, $result['dm_id'], 1, 'login', 'common', $_SERVER['REQUEST_URI'], $params, $payload, 'json');
            return $payload;
        }
        /* Check the status for data manager */
        if (isset($result['status']) && $result['status'] != 'active') {
            $throttle->markAttempt($attemptId, 'inactive', $result['dm_id']);
            $throttle->release();
            $payload = [
                'status' => 'fail',
                'message' => 'Please enter valid login credentials',
            ];
            $apiService->addApiTracking($transactionId, $result['dm_id'], 1, 'login', 'common', $_SERVER['REQUEST_URI'], $params, $payload, 'json');
            return $payload;
        }
        $throttle->markAttempt($attemptId, 'success', $result['dm_id']);
        $throttle->release();

        /* Update the new auth token */
        $params['authToken'] = Common::generateRandomString(32);
        $params['download_link'] = Common::generateRandomString(32);

        // Only while the password just checked is still the stored one: a reset
        // in between must not be undone by this sign-in's new token.
        $tokenSet = $this->update(
            ['auth_token' => $params['authToken'], 'download_link' => $params['download_link'] ?? null, 'last_login' => new Zend_Db_Expr('now()'), 'api_token_generated_datetime' => new Zend_Db_Expr('now()')],
            ['dm_id = ?' => $result['dm_id'], 'password = ?' => (string) $result['password']]
        );
        if ($tokenSet < 1) {
            return [
                'status' => 'fail',
                'message' => 'Please enter valid login credentials',
            ];
        }
        $aResult = $this->fetchAuthToken($params);

        /* Validate new auth token and app-version */
        if (!$aResult) {
            $payload = [
                'status' => 'auth-fail',
                'message' => 'Please enter valid login credentials',
            ];
            $apiService->addApiTracking($transactionId, $result['dm_id'], 1, 'login', 'common', $_SERVER['REQUEST_URI'], $params, $payload, 'json');
            return $payload;
        }

        /* Check last login before 6 month */
        $lastLogin = date('Ymd', strtotime($result['last_login']));
        $current = date('Ymd', strtotime(' -6 months'));
        if (($current > $lastLogin)) {
            $aResult['force_profile_check'] = 'yes';
        }
        // To get the API version from system config model
        $systemDb = new Application_Model_DbTable_SystemConfig();
        $apiVersion = $systemDb->getValueByName('api_version')['value'];
        /* Create a new response to the API service */
        $resultData = [
            'id' => $result['dm_id'],
            'authToken' => $params['authToken'],
            'viewOnlyAccess' => (isset($aResult['view_only_access']) && $aResult['view_only_access'] != '') ? $aResult['view_only_access'] : 'no',
            'qcAccess' => (isset($aResult['qc_access']) && $aResult['qc_access'] != '') ? $aResult['qc_access'] : 'no',
            'enableAddingTestResponseDate' => (isset($aResult['enable_adding_test_response_date']) && $aResult['enable_adding_test_response_date'] != '') ? $aResult['enable_adding_test_response_date'] : 'no',
            'enableChoosingModeOfReceipt' => (isset($aResult['enable_choosing_mode_of_receipt']) && $aResult['enable_choosing_mode_of_receipt'] != '') ? $aResult['enable_choosing_mode_of_receipt'] : 'no',
            'forcePasswordReset' => (isset($aResult['force_password_reset']) && $aResult['force_password_reset'] != '' && $aResult['force_password_reset'] == 1) ? 'yes' : 'no',
            'forceProfileCheck' => (isset($aResult['force_profile_check']) && $aResult['force_profile_check'] != '') ? $aResult['force_profile_check'] : 'no',
            'dtsOptionalTest3' => (isset($config['dtsOptionalTest3']) && $config['dtsOptionalTest3'] != '') ? $config['dtsOptionalTest3'] : 'no',
            'displaySampleConditionFields' => (isset($config['displaySampleConditionFields']) && $config['displaySampleConditionFields'] != '') ? $config['displaySampleConditionFields'] : 'no',
            'allowRepeatTests' => (isset($config['allowRepeatTests']) && $config['allowRepeatTests'] != '') ? $config['allowRepeatTests'] : 'no',
            'covid19MaximumTestAllowed' => (isset($covid19Config['covid19MaximumTestAllowed']) && $covid19Config['covid19MaximumTestAllowed'] != '') ? $covid19Config['covid19MaximumTestAllowed'] : '1',
            'name' => $result['first_name'] . ' ' . $result['last_name'],
            'phone' => $result['phone'],
            'appVersion' => $apiVersion ?? null,
            'pushStatus' => null,
            'profileInfo' => $aResult['profileInfo'],
            'resendMail' => '',
        ];

        /* Finalizing the response data and return */
        if (empty($resultData) || trim($resultData['authToken']) == '') {
            $payload = [
                'status' => 'fail',
                'message' => 'Something went wrong please try again later',
            ];
        } else {
            $row = $this->fetchRow(
                $this->select()
                    ->where('auth_token = ?', $params['authToken'])
                    ->where('new_email IS NOT NULL')
            );
            if (!self::hasPendingEmailChange($row)) {
                $payload = [
                    'status' => 'success',
                    'data' => $resultData,
                ];
            } else {
                $resultData['resendMail'] = '/api/participant/resend?id=' . base64_encode($row['new_email'] . '##' . $row['primary_email']);
                $payload = ['status' => 'success', 'message' => 'Please verify your primary email change to “' . $row['new_email'] . '”', 'data' => $resultData];
            }
        }
        $apiService->addApiTracking($transactionId, $result['dm_id'], 1, 'login', 'common', $_SERVER['REQUEST_URI'], $params, $payload, 'json');
        return $payload;
    }

    public function fetchLoggedInDetails($params)
    {
        /* Check the app versions */
        /* if (!isset($params['appVersion'])) {
            return array('status' => 'version-failed', 'message' => 'App version is not updated. Kindly go to the play store and update the app');
        } */
        if (!isset($params['authToken'])) {
            return ['status' => 'auth-fail', 'message' => 'Please check your credentials and try to log in again'];
        }

        /* Check the login credential */
        $result = $this->fetchDataManagerByAuthToken($params['authToken']);

        $aResult = $this->fetchAuthToken($params);
        /* App version check */
        /* if ($aResult == 'app-version-failed') {
            return array('status' => 'version-failed', 'message' => 'App version is not updated. Kindly go to the play store and update the app');
        } */
        /* Validate new auth token and app-version */
        if (!$aResult) {
            return ['status' => 'auth-fail', 'message' => 'Please check your credentials and try to log in again'];
        }

        $covid19Config = Pt_Commons_SchemeConfig::get('covid19');
        $config = Pt_Commons_SchemeConfig::get('dts');
        /* Create a new response to the API service */
        $resultData = [
            'id' => $result['dm_id'],
            'authToken' => $params['authToken'],
            'viewOnlyAccess' => (isset($aResult['view_only_access']) && $aResult['view_only_access'] == 'yes') ? true : false,
            'qcAccess' => (isset($aResult['qc_access']) && $aResult['qc_access'] == 'yes') ? true : false,
            'enableAddingTestResponseDate' => (isset($aResult['enable_adding_test_response_date']) && $aResult['enable_adding_test_response_date'] == 'yes') ? true : false,
            'enableChoosingModeOfReceipt' => (isset($aResult['enable_choosing_mode_of_receipt']) && $aResult['enable_choosing_mode_of_receipt'] == 'yes') ? true : false,
            'forcePasswordReset' => (isset($aResult['force_password_reset']) && $aResult['force_password_reset'] != '' && $aResult['force_password_reset'] == 1) ? true : false,
            'forceProfileCheck' => (isset($aResult['force_profile_check']) && $aResult['force_profile_check'] == 'yes') ? true : false,
            'dtsOptionalTest3' => (isset($config['dtsOptionalTest3']) && $config['dtsOptionalTest3'] == 'yes') ? true : false,
            'displaySampleConditionFields' => (isset($config['displaySampleConditionFields']) && $config['displaySampleConditionFields'] == 'yes') ? true : false,
            'allowRepeatTests' => (isset($config['allowRepeatTests']) && $config['allowRepeatTests'] == 'yes') ? true : false,
            'dtsSchemeType' => (isset($config['dtsSchemeType']) && $config['dtsSchemeType'] != '') ? $config['dtsSchemeType'] : 'standard',
            'covid19MaximumTestAllowed' => (isset($covid19Config['covid19MaximumTestAllowed']) && $covid19Config['covid19MaximumTestAllowed'] != '') ? $covid19Config['covid19MaximumTestAllowed'] : '1',
            'name' => $result['first_name'] . ' ' . $result['last_name'],
            'phone' => $result['phone'],
            'appVersion' => $aResult['app_version'],
            'pushStatus' => null,
            'profileInfo' => $aResult['profileInfo'],
            'resendMail' => null,
        ];

        /* Finalizing the response data and return */
        if (!isset($resultData) || trim($resultData['authToken']) == '') {
            return ['status' => 'fail', 'message' => 'Something went wrong please try again later'];
        } else {
            $row = $this->fetchRow(['auth_token = ?' => $params['authToken'], 'new_email IS NOT NULL']);
            if (!self::hasPendingEmailChange($row)) {
                return ['status' => 'success', 'data' => $resultData];
            } else {
                $resultData['resendMail'] = '/api/participant/resend?id=' . base64_encode($row['new_email'] . '##' . $row['primary_email']);
                return ['status' => 'success', 'message' => 'Please verify your primary email change to “' . $row['new_email'] . '”', 'data' => $resultData];
            }
        }
    }

    public function fetchAuthToken($params)
    {
        // $configDb = new Application_Model_DbTable_SystemConfig();
        // $appVersion = $configDb->getValue($params['appVersion']);
        /* Check the app versions */
        /*if (!$appVersion) {
            return 'app-version-failed';
        } */
        /* Check the token  */
        $db = Zend_Db_Table_Abstract::getAdapter();
        $sQuery = $db->select()->from(['dm' => 'data_manager'], ['dm.dm_id', 'api_token_generated_datetime', 'view_only_access', 'qc_access', 'enable_adding_test_response_date', 'enable_choosing_mode_of_receipt', 'force_password_reset', 'force_profile_check', 'new_email'])
            ->join(['pmm' => 'participant_manager_map'], 'pmm.dm_id=dm.dm_id')
            ->join(['p' => 'participant'], 'p.participant_id=pmm.participant_id', ['p.unique_identifier', 'p.first_name', 'p.last_name', 'p.state'])
            ->where('dm.auth_token=?', $params['authToken'])
            // A turned-off account's token no longer signs in.
            ->where("dm.status = 'active'");
        $aResult = $db->fetchRow($sQuery);
        if (!isset($aResult['dm_id'])) {
            return false;
        }
        /* Return the response data */
        return [
            'dm_id' => $aResult['dm_id'],
            'view_only_access' => $aResult['view_only_access'],
            'qc_access' => $aResult['qc_access'],
            'enable_adding_test_response_date' => $aResult['enable_adding_test_response_date'],
            'enable_choosing_mode_of_receipt' => $aResult['enable_choosing_mode_of_receipt'],
            'participant_id' => $aResult['participant_id'],
            'unique_identifier' => $aResult['unique_identifier'],
            'first_name' => $aResult['first_name'],
            'last_name' => $aResult['last_name'],
            'state' => $aResult['state'],
            'force_password_reset' => $aResult['force_password_reset'],
            'force_profile_check' => (isset($aResult['force_profile_check']) && $aResult['force_profile_check'] != '') ? $aResult['force_profile_check'] : null,
            'app_version' => (isset($params['value']) && $params['value'] != '') ? $params['value'] : null,
            'profileInfo' => $this->checkTokenExpired($params['authToken']),
        ];
    }

    public function checkTokenExpired($authToken)
    {
        /* Check If token got expired and need to update the new one */
        $db = Zend_Db_Table_Abstract::getAdapter();
        $sql = $db->select()->from(['dm' => 'data_manager'], ['dm.dm_id', 'status', 'api_token_generated_datetime', 'view_only_access', 'qc_access', 'enable_adding_test_response_date', 'enable_choosing_mode_of_receipt', 'force_password_reset', 'force_profile_check', 'new_email'])
            ->join(['pmm' => 'participant_manager_map'], 'pmm.dm_id=dm.dm_id')
            ->join(['p' => 'participant'], 'p.participant_id=pmm.participant_id', ['p.unique_identifier', 'p.first_name', 'p.last_name', 'p.state'])
            ->where('dm.auth_token=?', $authToken);
        $result = $db->fetchRow($sql);
        $response['token-updated'] = false;
        $response['force-logout'] = false;
        $response['newAuthToken'] = null;
        if (($result['api_token_generated_datetime'] < date('Y-m-d H:i:s', strtotime('-365 days'))) || $result['status'] == 'inactive') {
            if ($result['status'] == 'inactive') {
                $response['force-logout'] = true;
            } else {
                $response['force-logout'] = false;
            }

            // A turned-off account gets no new token: its token is cleared.
            $response['newAuthToken'] = $result['status'] == 'inactive' ? null : Common::generateRandomString(6);
            // Only while the old token is still current, so a password reset that
            // cleared it in between stays in force.
            $id = $this->update(['auth_token' => $response['newAuthToken'], 'api_token_generated_datetime' => new Zend_Db_Expr('now()')], ['dm_id = ?' => $result['dm_id'], 'auth_token = ?' => $authToken]);
            if ($id > 0) {
                $response['token-updated'] = true;
            } else {
                $response['token-updated'] = false;
            }
        } else {
        }
        return $response;
    }

    public function changePasswordDatamanagerByAPI($params)
    {
        /* Check the app versions */
        /* if (!isset($params['appVersion'])) {
            return array('status' => 'version-failed', 'message' => 'App version is not updated. Kindly go to the play store and update the app');
        } */
        /* App version check */
        $aResult = $this->fetchAuthToken($params);
        /* if ($aResult == 'app-version-failed') {
            return array('status' => 'version-failed', 'message' => 'App version is not updated. Kindly go to the play store and update the app');
        } */
        if (!$aResult) {
            return ['status' => 'auth-fail', 'message' => 'Something went wrong. Please log in again'];
        }

        $oldPassResult = $this->fetchDataManagerByAuthToken($params['authToken']);
        $passwordVerify = true;
        if (isset($oldPassResult) && !empty($oldPassResult)) {
            $passwordVerify = password_verify((string) $params['oldPassword'], (string) $oldPassResult['password']);
        }
        if (!$oldPassResult || !$passwordVerify) {
            return ['status' => 'fail', 'message' => 'Your old password is incorrect', 'profileInfo' => $aResult['profileInfo']];
        }
        /* Update the new password to the server. The app that changed it keeps its token. */
        $newpassword = Common::passwordHash($params['password']);
        $update = $this->update(['password' => $newpassword, 'auth_token' => $params['authToken']], ['dm_id = ?' => (int) $aResult['dm_id'], 'auth_token = ?' => $params['authToken'], 'password = ?' => (string) $oldPassResult['password']]);
        if ($update < 1) {
            return ['status' => 'fail', 'message' => 'You have entered old password', 'profileInfo' => $aResult['profileInfo']];
        }
        $this->update(['updated_on' => new Zend_Db_Expr('now()')], ['dm_id = ?' => $aResult['dm_id']]);
        return ['status' => 'success', 'message' => 'Password Updated Successfully', 'profileInfo' => $aResult['profileInfo']];
    }

    public function setForgetPasswordDatamanagerAPI($params)
    {
        /* Check the app versions */
        /* if (!isset($params['appVersion'])) {
            return array('status' => 'version-failed', 'message' => 'App version is not updated. Kindly go to the play store and update the app');
        } */
        /* App version check */
        $aResult = $this->fetchDataManagerByEmail($params['email']);
        if (!$aResult) {
            return ['status' => 'fail', 'message' => 'Your email id is not registered. Please check again.'];
        }
        /* Update the new password to the server */
        /* $update = $this->update(array('password' => $params['password']), array('dm_id = ?' => $aResult['dm_id']));
        if($update < 1){
            return array('status' =>'fail','message'=>'You have entered old password');
        }
        $this->update(array('updated_on'=>new Zend_Db_Expr('now()')), array('dm_id = ?' => $aResult['dm_id']));
        return array('status' =>'success','message'=>'Password Updated Successfully'); */
        $email = $params['email'];
        $row = $this->fetchDataManagerByEmail($email);
        $conf = new Zend_Config_Ini(APPLICATION_PATH . '/configs/application.ini', APPLICATION_ENV);

        $eptDomain = rtrim($conf->domain, '/');

        if ($row && strtolower((string) ($row['status'] ?? '')) !== 'active') {
            return ['status' => 'fail', 'message' => 'Your account is inactive. Please contact your PT provider.'];
        }
        if ($row) {
            $common = new Application_Service_Common();
            $issued = $this->issuePasswordResetToken($email);
            if (!$issued) {
                return ['status' => 'fail', 'message' => 'Something went wrong please try again later.'];
            }
            $resetUrl = $eptDomain . '/auth/new-password/token/' . $issued->password_reset_token;
            $mail = Application_Service_DataManagers::passwordResetLinkEmail(trim($row['first_name'] . ' ' . $row['last_name']), (string) $email, $resetUrl);
            $fromMail = Common::getConfig('admin_email');
            $fromName = Common::getConfig('admin-name');
            $check = $common->insertTempMail($email, null, null, $mail['subject'], $mail['html'], $fromMail, $fromName);
            if (!$check) {
                return ['status' => 'fail', 'message' => 'Something went wrong please try again later.'];
            }
            return ['status' => 'success', 'message' => 'Your password has been reset. Please check your registered mail id for the instructions.'];
        } else {
            return ['status' => 'fail', 'message' => 'You have entered primary email not found'];
        }
    }

    public function fetchAuthTokenByToken($params)
    {
        return $this->fetchDataManagerByAuthToken($params['authToken']);
    }

    public function fetchProfileCheckDetailsAPI($params)
    {
        /* Check the app versions & parameters */
        /* if (!isset($params['appVersion'])) {
            return array('status' => 'version-failed', 'message' => 'App version is not updated. Kindly go to the play store and update the app');
        } */
        if (!isset($params['authToken'])) {
            return ['status' => 'auth-fail', 'message' => 'Something went wrong. Please log in again'];
        }

        /* Validate new auth token and app-version */
        $aResult = $this->fetchAuthToken($params);
        /* if ($aResult == 'app-version-failed') {
            return array('status' => 'version-failed', 'message' => 'App version is not updated. Kindly go to the play store and update the app');
        } */
        if (!$aResult) {
            return ['status' => 'auth-fail', 'message' => 'Something went wrong. Please log in again'];
        }

        $result = $this->fetchDataManagerByAuthToken($params['authToken']);
        if (isset($result) && trim($result['dm_id'] != '')) {

            $sql = $this->getAdapter()->select()->from(['dm' => 'data_manager'], [''])
                ->join(['pmm' => 'participant_manager_map'], 'pmm.dm_id=dm.dm_id')
                ->join(['p' => 'participant'], 'p.participant_id=pmm.participant_id', ['*'])
                ->where('dm.auth_token=?', $params['authToken']);
            $mappedParticipants = $this->getAdapter()->fetchAll($sql);

            $response['status'] = 'success';
            $response['data'] = [
                'dmId' => $result['dm_id'],
                'primaryEmail' => $result['primary_email'],
                'firstName' => $result['first_name'],
                'lastName' => $result['last_name'],
                'secondaryEmail' => $result['secondary_email'],
                'mobile' => $result['mobile'],
                'phone' => $result['phone'],
                'profileInfo' => $aResult['profileInfo'],
                'mappedParticipants' => $mappedParticipants,
            ];
            $this->update(['force_profile_check' => 'no'], ['dm_id = ?' => (int) $result['dm_id']]);
        } else {
            $response['status'] = 'fail';
            $response['message'] = 'No participant found.';
            $response['profileInfo'] = $aResult['profileInfo'];
        }
        return $response;
    }

    public function saveProfileDetailsByAPI($params)
    {
        /* Check the app versions & parameters */
        /* if (!isset($params['appVersion'])) {
            return array('status' => 'version-failed', 'message' => 'App version is not updated. Kindly go to the play store and update the app');
        } */
        if (!isset($params['authToken'])) {
            return ['status' => 'auth-fail', 'message' => 'Something went wrong. Please log in again'];
        }

        /* Validate new auth token and app-version */
        $aResult = $this->fetchAuthToken($params);
        /* if ($aResult == 'app-version-failed') {
            return array('status' => 'version-failed', 'message' => 'App version is not updated. Kindly go to the play store and update the app');
        } */
        if (!$aResult) {
            return ['status' => 'auth-fail', 'message' => 'Something went wrong. Please log in again'];
        }
        /* started save profile details */

        /* check old data */
        $selectOld = $this->select()->where('auth_token = ?', $params['authToken']);
        $fetchOldMail = $this->fetchRow($selectOld);
        $updateData = [
            'first_name' => $params['firstName'],
            'last_name' => $params['lastName'],
            'secondary_email' => $params['secondaryEmail'],
            'mobile' => $params['mobile'],
            'phone' => $params['phone'],
        ];
        $forceLogin = false;
        if (!self::sameEmail($fetchOldMail['primary_email'], $params['primaryEmail'])) {
            $common = new Application_Service_Common();
            $token = $this->issueEmailChangeToken((int) $fetchOldMail['dm_id'], (string) $params['primaryEmail']);
            $mail = Application_Service_DataManagers::loginEmailChangeEmail(trim($fetchOldMail['first_name'] . ' ' . $fetchOldMail['last_name']), (string) $fetchOldMail['primary_email'], (string) $params['primaryEmail'], $token);
            $fromMail = $common->getConfig('admin_email');
            $fromName = $common->getConfig('admin-name');
            $common->insertTempMail($params['primaryEmail'], null, null, $mail['subject'], $mail['html'], $fromMail, $fromName);
            // $response['status'] = 'force-login';
            $forceLogin = true;
            $updateData['new_email'] = $params['primaryEmail'];
            // $this->setStatusByEmail('inactive', $fetchOldMail['primary_email']);
        }
        $response['status'] = 'success';

        $update = $this->update($updateData, ['dm_id = ?' => $fetchOldMail['dm_id']]);
        if ($update > 0) {
            if (!$forceLogin) {
                $response['message'] = 'Profile saved successfully.';
            } else {
                $response['message'] = 'Please check your email ' . $params['primaryEmail'] . '. Once you verify, you can use ' . $params['primaryEmail'] . ' to login to ePT.';
            }
        } else {
            $response['status'] = 'fail';
            $response['message'] = 'Not found any update.';
        }
        $response['profileInfo'] = $aResult['profileInfo'];
        return $response;
    }

    public function setStatusByEmail($status, $email)
    {
        return $this->update(['status' => $status], ['primary_email = ?' => $email]);
    }

    /**
     * Admin-driven primary email change. No verification email is sent — the
     * admin has already confirmed the change in the UI. Clears any in-flight
     * pending email/profile-check flags so the new address is immediately the
     * one the user logs in with.
     *
     * Returns ['ok' => bool, 'message' => string, 'old' => string|null].
     */
    public function changePrimaryEmailById($dmId, $newEmail)
    {
        $dmId = (int) $dmId;
        $newEmail = strtolower(trim((string) $newEmail));
        if ($dmId <= 0 || $newEmail === '') {
            return ['ok' => false, 'message' => 'Invalid request.', 'old' => null];
        }

        $current = $this->fetchRow($this->select()->where('dm_id = ?', $dmId));
        if (!$current) {
            return ['ok' => false, 'message' => 'Data manager not found.', 'old' => null];
        }
        $oldEmail = $current['primary_email'];
        if (strtolower((string) $oldEmail) === $newEmail) {
            return ['ok' => false, 'message' => 'New email is the same as the current email.', 'old' => $oldEmail];
        }

        // Reject if any other DM already uses this email (primary or pending).
        $clash = $this->fetchRow(
            $this->select()
                ->where('dm_id <> ?', $dmId)
                ->where('LOWER(primary_email) = ? OR LOWER(new_email) = ?', $newEmail)
        );
        if ($clash) {
            return ['ok' => false, 'message' => 'This email is already in use by another data manager.', 'old' => $oldEmail];
        }

        $authNameSpace = new Zend_Session_Namespace('administrators');
        $auditBefore = $this->auditSnapshot($dmId);
        $rows = $this->update(
            [
                'primary_email' => $newEmail,
                'new_email' => null,
                'force_profile_check' => 'no',
                'updated_by' => $authNameSpace->admin_id ?? null,
                'updated_on' => new Zend_Db_Expr('now()'),
            ],
            ['dm_id = ?' => $dmId]
        );
        if ($rows > 0) {
            $this->auditDataManager('Updated data manager login email', $dmId, $auditBefore);
        }
        return ['ok' => $rows > 0, 'message' => $rows > 0 ? 'Primary email updated.' : 'Update failed.', 'old' => $oldEmail];
    }

    public function addQuickDm($params, $participantId)
    {
        $authNameSpace = new Zend_Session_Namespace('administrators');
        $password = Common::passwordHash($params['dmPassword']);
        $newDmId = $this->insert([
            'primary_email' => $params['pemail'],
            'password' => $password,
            'data_manager_type' => 'manager',
            'first_name' => $params['pfname'],
            'last_name' => $params['plname'],
            'institute' => $params['instituteName'],
            'phone' => $params['pphone2'],
            'country_id' => $params['country'],
            'mobile' => $params['pphone1'],
            'force_password_reset' => 1,
            'status' => 'active',
            'created_on' => new Zend_Db_Expr('now()'),
            'created_by' => $authNameSpace->admin_id,
        ]);
        if ($newDmId) {
            $db = Zend_Db_Table_Abstract::getAdapter();
            $db->insert('participant_manager_map', ['dm_id' => $newDmId, 'participant_id' => $participantId]);
        }
    }
    public function mapDataManagerToParticipant($dmId, $participants)
    {
        // Ensure $participants is an array
        if (!is_array($participants)) {
            $participants = [$participants];
        }

        // Get the db adapter
        $db = Zend_Db_Table::getDefaultAdapter();

        // Get the unmapped participants
        $select = $db->select()
            ->from('participant_manager_map', 'participant_id')
            ->where('participant_id NOT IN (?)', $participants);
        $unmappedParticipants = $db->fetchCol($select);

        // Prepare the data for insertion
        $data = [];
        foreach ($unmappedParticipants as $participantId) {
            $data[] = [
                'dm_id' => $dmId,
                'participant_id' => $participantId,
            ];
        }

        // Insert all rows in a single query
        if (!empty($data)) {
            $common = new Application_Service_Common();
            return $common->insertMultiple('participant_manager_map', $data, true);
        } else {
            return false;
        }
    }

    /**
     * Maps each PTCC to the labs in its countries, provinces or districts
     * (ptcc_countries_map), the same rule saving a PTCC applies. Labs added,
     * moved or imported later are picked up here; labs no longer in a PTCC's
     * areas are unmapped. Only active PTCCs: an inactive one cannot log in or
     * be emailed, and saving it when it is reactivated maps it. A PTCC with no
     * areas is left alone, since its labs were mapped by hand.
     *
     * With $participantIds, only those labs are checked: what adding,
     * editing or importing a lab needs. With $ptccIds, only those PTCCs:
     * what saving a PTCC needs.
     *
     * @param int[]|null $participantIds
     * @param int[]|null $ptccIds
     * @return array{added: int, removed: int}
     */
    public function syncPtccParticipants(?array $participantIds = null, ?array $ptccIds = null): array
    {
        $db = $this->getAdapter();
        $filter = '';
        foreach (['p.participant_id' => $participantIds, 'dm.dm_id' => $ptccIds] as $column => $ids) {
            if ($ids === null) {
                continue;
            }
            $ids = array_values(array_unique(array_map('intval', $ids)));
            if ($ids === []) {
                return ['added' => 0, 'removed' => 0];
            }
            $filter .= $db->quoteInto(" AND $column IN (?)", $ids);
        }

        // A lab is in an area when its country matches and, where the area
        // names a province or district, those match too. A broader area row is
        // ignored when the same PTCC has narrower rows inside it: older saves
        // wrote a whole-province row beside the districts picked in it (and a
        // whole-country row beside its provinces), which would otherwise widen
        // the PTCC to everything there.
        $inArea = "p.country = pcm.country_id
            AND (pcm.state IS NULL OR pcm.state = '' OR p.state = pcm.state)
            AND (pcm.district IS NULL OR pcm.district = '' OR p.district = pcm.district)
            AND NOT EXISTS (SELECT 1 FROM ptcc_countries_map n
                WHERE n.ptcc_id = pcm.ptcc_id AND n.country_id = pcm.country_id
                AND (
                    ((pcm.state IS NULL OR pcm.state = '') AND n.state IS NOT NULL AND n.state <> '')
                    OR ((pcm.district IS NULL OR pcm.district = '') AND pcm.state IS NOT NULL AND pcm.state <> ''
                        AND n.state = pcm.state AND n.district IS NOT NULL AND n.district <> '')
                ))";

        $added = $db->query("INSERT IGNORE INTO participant_manager_map (dm_id, participant_id)
            SELECT DISTINCT pcm.ptcc_id, p.participant_id
            FROM ptcc_countries_map pcm
            JOIN data_manager dm ON dm.dm_id = pcm.ptcc_id AND dm.data_manager_type = 'ptcc' AND dm.status = 'active'
            JOIN participant p ON $inArea
            WHERE NOT EXISTS (SELECT 1 FROM participant_manager_map x
                WHERE x.dm_id = pcm.ptcc_id AND x.participant_id = p.participant_id)" . $filter)->rowCount();

        $removed = $db->query("DELETE pmm FROM participant_manager_map pmm
            JOIN data_manager dm ON dm.dm_id = pmm.dm_id AND dm.data_manager_type = 'ptcc' AND dm.status = 'active'
            JOIN participant p ON p.participant_id = pmm.participant_id
            WHERE EXISTS (SELECT 1 FROM ptcc_countries_map a WHERE a.ptcc_id = pmm.dm_id)
            AND NOT EXISTS (SELECT 1 FROM ptcc_countries_map pcm
                WHERE pcm.ptcc_id = pmm.dm_id AND $inArea)" . $filter)->rowCount();

        return ['added' => (int) $added, 'removed' => (int) $removed];
    }

    public function fetchRelaventPtcc($field, $value)
    {
        // Get the db adapter
        $db = Zend_Db_Table::getDefaultAdapter();
        $select = $db->select()
            ->from('ptcc_countries_map', 'ptcc_id')
            ->group('ptcc_id');
        if (is_array($field)) {
            foreach ($field as $key => $f) {
                $select = $select->orWhere($f . ' LIKE ?', $value[$key]);
            }
        } else {
            $select = $select->orWhere($field . ' LIKE ?', $value);
        }
        return $db->fetchCol($select);
    }

    public function mapDataManagerToParticipants($dmIds, $participant, $locations)
    {
        // Ensure $participants is an array
        if (!is_array($dmIds)) {
            $dmIds = [$dmIds];
        }

        // Get the db adapter
        $db = Zend_Db_Table::getDefaultAdapter();

        // Get the mapped participants
        $select = $db->select()
            ->from('participant_manager_map', 'dm_id')
            ->where('dm_id IN (?)', implode(',', $dmIds))
            ->where('participant_id IN (?)', $participant);
        $mappedParticipants = $db->fetchCol($select);

        // Remove the duplications
        if (isset($mappedParticipants) && !empty($mappedParticipants) && count($mappedParticipants) > 0) {
            $dmIds = array_diff($dmIds, $mappedParticipants);
        }
        // Map the unmapped participants
        if (isset($dmIds) && !empty($dmIds) && count($dmIds) > 0) {
            foreach ($dmIds as $dm) {
                $data = [
                    'dm_id' => $dm,
                    'participant_id' => $participant,
                ];
                $db->insert('participant_manager_map', $data);
            }
        }
    }

    /**
     * With $dryRun the import runs inside its transaction and is rolled back, so the
     * review screen shows exactly what confirming would do.
     */
    public function processBulkImport($fileName, $allFakeEmail = false, $params = null, $type = 'ptcc', bool $dryRun = false)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        try {
            $response = ['data' => [], 'error-data' => []];
            $alertMsg = new Zend_Session_Namespace('alertSpace');

            // Reject the upload up front if its column headers don't match the template.
            $mismatches = ImportTemplate::validate(ImportTemplate::PTCC, $fileName);
            if (!empty($mismatches)) {
                return [
                    'data' => [],
                    'error-data' => [],
                    'validation_error' => true,
                    'mismatches' => $mismatches,
                ];
            }

            $objPHPExcel = IOFactory::load($fileName);
            $sheetData = $objPHPExcel->getActiveSheet()->toArray(null, true, true, true);
            $authNameSpace = new Zend_Session_Namespace('administrators');
            $count = count($sheetData);
            $importedCount = 0;

            // Pre-load cached data to reduce database queries
            $countryCache = $this->buildCountryCache();
            $duplicateChecks = $this->batchCheckDataManagerDuplicates($sheetData);

            // bcrypt (cost 14) costs ~0.3-0.8s per call; nearly every row uses the
            // same default password, so memoize by plaintext to hash each distinct
            // password only once instead of once per row.
            $passwordHashCache = [];

            $countryNamesById = $db->fetchPairs($db->select()->from('countries', ['id', 'iso_name']));

            // Single transaction for entire operation
            $db->beginTransaction();

            // Deactivate existing PTCCs inside the transaction, so a dry run (or a failed
            // import) rolls it back. Remember who was active to report who stays off.
            $deactivateExisting = isset($params['deactivateExistingPTCC']) && $params['deactivateExistingPTCC'] == 'yes';
            $previouslyActive = [];
            if ($deactivateExisting) {
                $previouslyActive = $db->fetchAll(
                    $db->select()
                        ->from('data_manager', ['primary_email', 'first_name', 'last_name'])
                        ->where("data_manager_type = 'ptcc'")
                        ->where("status = 'active'")
                );
                $db->update('data_manager', ['status' => 'inactive'], "data_manager_type = 'ptcc'");
            }
            $previouslyActiveEmails = [];
            foreach ($previouslyActive as $ptcc) {
                $previouslyActiveEmails[strtolower(trim((string) $ptcc['primary_email']))] = true;
            }

            for ($i = 2; $i <= $count; ++$i) {
                $lastInsertedId = 0;
                // Strips no-break/zero-width characters as well as trimming; see
                // MiscUtility::normalizeImportText.
                $sheetData[$i] = MiscUtility::normalizeImportRow($sheetData[$i]);

                if (
                    empty($sheetData[$i]['B']) &&
                    empty($sheetData[$i]['C']) &&
                    empty($sheetData[$i]['D']) &&
                    empty($sheetData[$i]['H']) &&
                    empty($sheetData[$i]['I']) &&
                    empty($sheetData[$i]['J']) &&
                    empty($sheetData[$i]['K'])
                ) {
                    continue;
                }

                $sheetData[$i]['B'] = filter_var(trim($sheetData[$i]['B']), FILTER_SANITIZE_EMAIL);
                $sheetData[$i]['K'] = Common::removeEmpty(explode(',', (string) $sheetData[$i]['K'])) ?? [];
                $sheetData[$i]['L'] = Common::removeEmpty(explode(',', (string) $sheetData[$i]['L'])) ?? [];

                $originalEmail = null;
                if (!empty($sheetData[$i]['B']) && filter_var($sheetData[$i]['B'], FILTER_VALIDATE_EMAIL)) {
                    $originalEmail = MiscUtility::sanitizeAndValidateEmail($sheetData[$i]['B']);
                }

                if (empty($originalEmail) || $allFakeEmail) {
                    $originalEmail = $sheetData[$i]['B'] = MiscUtility::generateFakeEmailId($sheetData[$i]['C'], $sheetData[$i]['D'] . ' ' . $sheetData[$i]['E']);
                }

                $originalEmail ??= MiscUtility::sanitizeAndValidateEmail($sheetData[$i]['B']);
                $emailIsGenerated = MiscUtility::isGeneratedEmail($originalEmail);

                // Stored as 'yes' or 'no' in every language. Some readers test == 'no', so
                // any other stored value hides "Delete Response" without any error. A blank
                // cell means no, as the edit form shows it. Any other value is refused.
                $rawViewOnly = trim((string) $sheetData[$i]['I']);
                $viewOnlyAccess = $rawViewOnly === '' ? 'no' : ImportTemplate::normalizeYesNo($rawViewOnly);
                if ($viewOnlyAccess === null) {
                    $response['error-data'][] = [
                        's_no'          => $sheetData[$i]['A'] ?: ($i - 1),
                        'primary_email' => $originalEmail,
                        'name'          => trim($sheetData[$i]['C'] . ' ' . $sheetData[$i]['D']),
                        'institute'     => $sheetData[$i]['E'],
                        'country'       => trim((string) $sheetData[$i]['J']),
                        'error'         => 'Skipped: Enable View-Only Access must be yes or no, not "' . $rawViewOnly . '"',
                    ];
                    continue;
                }

                // Use cached country lookup instead of individual query
                $countryId = $this->getCountryIdFromCache($sheetData[$i]['J'], $countryCache);

                // A PTCC is a country coordinator — the single-add form requires a country,
                // so bulk import must too. A blank or unrecognised country would otherwise
                // insert a PTCC with country_id = NULL that maps zero participants while still
                // reporting "saved" — a silent failure. Skip the row and surface the reason.
                if (empty($countryId)) {
                    $rawCountry = trim((string) $sheetData[$i]['J']);
                    $response['error-data'][] = [
                        's_no'          => $sheetData[$i]['A'] ?: ($i - 1),
                        'primary_email' => $originalEmail,
                        'name'          => trim($sheetData[$i]['C'] . ' ' . $sheetData[$i]['D']),
                        'institute'     => $sheetData[$i]['E'],
                        'country'       => $rawCountry,
                        'error'         => $rawCountry === ''
                            ? 'Skipped — country is required but was blank'
                            : 'Skipped — country "' . $rawCountry . '" was not recognised',
                    ];
                    continue;
                }

                $plainPassword = (!isset($sheetData[$i]['M']) || empty($sheetData[$i]['M'])) ? DEFAULT_PASSWORD : trim($sheetData[$i]['M']);
                if (!isset($passwordHashCache[$plainPassword])) {
                    $passwordHashCache[$plainPassword] = $plainPassword === DEFAULT_PASSWORD
                        ? Common::defaultPasswordHash()
                        : Common::passwordHash($plainPassword);
                }
                $password = $passwordHashCache[$plainPassword];

                $dataManagerData = [
                    'first_name' => ($sheetData[$i]['C']),
                    'last_name' => ($sheetData[$i]['D']),
                    'institute' => ($sheetData[$i]['E']),
                    // G is the cell phone and H the landline. This import used to read only
                    // H as the mobile, and the template's sample row put the number in H.
                    // If G is blank, H stays the mobile, so those files keep their number.
                    'mobile' => trim((string) $sheetData[$i]['G']) !== '' ? $sheetData[$i]['G'] : $sheetData[$i]['H'],
                    'secondary_email' => MiscUtility::sanitizeAndValidateEmail($sheetData[$i]['F']),
                    'view_only_access' => $viewOnlyAccess,
                    'country_id' => $countryId,
                    'primary_email' => MiscUtility::sanitizeAndValidateEmail($originalEmail),
                    'password' => $password,
                    'created_by' => $authNameSpace->admin_id,
                    'created_on' => new Zend_Db_Expr('now()'),
                    'data_manager_type' => $type ?? 'ptcc',
                    'status' => 'active',
                ];
                // Written only when H is the landline: H is filled and G holds the mobile.
                // If G is blank, H already went to mobile above. Writing it to phone too
                // would overwrite a landline entered in the form.
                if (trim((string) $sheetData[$i]['G']) !== '' && trim((string) $sheetData[$i]['H']) !== '') {
                    $dataManagerData['phone'] = $sheetData[$i]['H'];
                }

                // Use cached duplicate check instead of individual query. Lowercase the key to
                // match how the cache is built (see batchCheckDataManagerDuplicates).
                $dmresult = $duplicateChecks['dataManagers'][strtolower(trim((string) $originalEmail))] ?? null;

                // Per-row summary base for the post-import statistics page.
                $summaryRow = [
                    's_no'          => $sheetData[$i]['A'] ?: ($i - 1),
                    'primary_email' => $dataManagerData['primary_email'],
                    'name'          => trim($sheetData[$i]['C'] . ' ' . $sheetData[$i]['D']),
                    'institute'     => $sheetData[$i]['E'],
                    'country'       => $sheetData[$i]['J'],
                ];

                $action = null;
                if (empty($dmresult)) {
                    $db->insert('data_manager', $dataManagerData + ['primary_email_status' => $emailIsGenerated ? 'login_only' : 'unknown']);
                    $lastInsertedId = $db->lastInsertId();
                    if ($lastInsertedId > 0) {
                        $importedCount++;
                        $action = 'inserted';
                    }
                } elseif (isset($params['bulkUploadDuplicateSkip']) && $params['bulkUploadDuplicateSkip'] == 'update-on-primary-email-match') {
                    $summaryRow['changes'] = $this->diffDataManager((int) $dmresult['dm_id'], $dataManagerData, $countryNamesById);
                    // "Deactivate existing" already flipped this row off a moment ago in the
                    // same transaction; it was active before, so that's not a real change.
                    if (isset($summaryRow['changes']['status'], $previouslyActiveEmails[strtolower(trim((string) $originalEmail))])) {
                        unset($summaryRow['changes']['status']);
                    }
                    // Same address, so a checked/bounce status stays; only a generated one is re-stamped.
                    $db->update('data_manager', $dataManagerData + ($emailIsGenerated ? ['primary_email_status' => 'login_only'] : []), ['primary_email = ?' => $originalEmail]);
                    $lastInsertedId = $dmresult['dm_id'];
                    $importedCount++;
                    $action = 'updated';
                } else {
                    $response['error-data'][] = $summaryRow + ['error' => 'Skipped — a PTCC with this primary email already exists'];
                    // Leave the existing PTCC untouched. Do NOT fall through to the mapping
                    // block below — it would delete and rewrite this PTCC's participant and
                    // location maps from the sheet even though we just reported it "skipped".
                    continue;
                }

                // PTCC manager location-wise mapping. K (province) and L (district) were
                // already split into arrays at the top of the loop; re-exploding them here
                // ran explode() on an array — a TypeError under PHP 8 that aborted the whole
                // import for any row carrying province/district data.
                $mappedCount = null;
                // A PTCC always resolves to a valid country by this point — rows with a
                // blank/unrecognised country were skipped above — so the mapping block always
                // runs. (The former guard on J/K/$countryId was always true: $countryId is
                // guaranteed non-empty here, which made the whole || condition constant.)
                if (isset($lastInsertedId) && !empty($lastInsertedId)) {
                    $params['district'] = $sheetData[$i]['L'];
                    $params['province'] = $sheetData[$i]['K'];
                    $params['country'] = $countryId;
                    $mapResult = $this->dmParticipantMap($params, $lastInsertedId, true);
                    // dmParticipantMap swallows DB errors and returns ok=false. Left
                    // unchecked, the outer transaction would still commit this PTCC and the
                    // row would be reported "saved" with broken/no mappings. Escalate so the
                    // whole batch rolls back — consistent with other hard import errors.
                    if (is_array($mapResult) && ($mapResult['ok'] ?? false) === false) {
                        throw new RuntimeException('PTCC participant mapping failed for ' . $originalEmail
                            . ' (trace ' . ($mapResult['trace_id'] ?? 'n/a') . ')');
                    }
                    $mappedCount = is_array($mapResult) ? (int) ($mapResult['count'] ?? 0) : null;
                }

                // Record the row only after mapping succeeded, carrying the participant count
                // so the results page can show what actually mapped — this path used to report
                // "saved" while silently mapping nothing.
                if ($action !== null) {
                    $summaryRow['action'] = $action;
                    if ($mappedCount !== null) {
                        $summaryRow['mapped'] = $mappedCount;
                    }
                    $response['data'][] = $summaryRow;
                }
            }

            // PTCCs switched off by "deactivate existing" and not brought back by the file
            if ($deactivateExisting) {
                $inFile = [];
                foreach ($response['data'] as $saved) {
                    $inFile[strtolower(trim((string) $saved['primary_email']))] = true;
                }
                $response['deactivated'] = [];
                foreach ($previouslyActive as $ptcc) {
                    if (!isset($inFile[strtolower(trim((string) $ptcc['primary_email']))])) {
                        $response['deactivated'][] = [
                            'primary_email' => $ptcc['primary_email'],
                            'name' => trim($ptcc['first_name'] . ' ' . $ptcc['last_name']),
                        ];
                    }
                }
            }

            if ($dryRun) {
                $db->rollBack();
                return $response;
            }

            // Commit the entire transaction at once
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }

        $managerLabel = ($type === 'ptcc') ? 'PTCCs' : 'data managers';
        $this->auditBulkImport("Bulk imported {$importedCount} {$managerLabel}", $response);

        $alertMsg->message = Zend_Registry::get('translate')->_('Your file was imported successfully');
        return $response;
    }

    /**
     * Before/after of a PTCC update for the review screen. The password is left out:
     * an update always rewrites it, which the review states once for all rows.
     */
    /**
     * One audit entry for a data manager import: counts and the accounts
     * added, updated or deactivated. An import that deactivates an account
     * or changes an account's status is flagged, because it changes who can
     * log in.
     *
     * @param array<string, mixed> $response the import summary
     */
    private function auditBulkImport(string $statement, array $response): void
    {
        $added = 0;
        $updated = 0;
        $statusChanged = false;
        $rows = [];
        foreach ((array) ($response['data'] ?? []) as $saved) {
            $email = (string) ($saved['primary_email'] ?? '');
            if (($saved['action'] ?? '') === 'updated') {
                $updated++;
                $fields = array_keys((array) ($saved['changes'] ?? []));
                $statusChanged = $statusChanged || in_array('status', $fields, true);
                $rows[] = 'Updated: ' . $email . ($fields !== [] ? ' (' . implode(', ', array_map([Application_Model_DbTable_AuditLog::class, 'humanize'], $fields)) . ')' : '');
            } else {
                $added++;
                $rows[] = 'Added: ' . $email;
            }
        }
        $deactivated = (array) ($response['deactivated'] ?? []);
        foreach ($deactivated as $ptcc) {
            $rows[] = 'Deactivated: ' . ($ptcc['primary_email'] ?? '');
        }
        $extra = [
            'facts' => [
                'Added' => $added,
                'Updated' => $updated,
                'Skipped' => count((array) ($response['error-data'] ?? [])),
                'Deactivated' => count($deactivated),
            ],
            'list' => ['title' => 'Accounts', 'rows' => $rows],
        ];
        if ($deactivated !== [] || $statusChanged) {
            $extra['important'] = true;
            $extra['reason'] = 'Changes which accounts can log in';
        }
        Application_Model_DbTable_AuditLog::record($statement, 'data-managers', $extra);
    }

    private function diffDataManager(int $dmId, array $newData, array $countryNamesById): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $existing = $db->fetchRow($db->select()->from('data_manager')->where('dm_id = ?', $dmId));
        if (empty($existing)) {
            return [];
        }
        $changes = [];
        foreach (['first_name', 'last_name', 'institute', 'mobile', 'phone', 'secondary_email', 'view_only_access', 'country_id', 'status'] as $field) {
            if (!array_key_exists($field, $newData)) {
                continue;
            }
            $old = trim((string) ($existing[$field] ?? ''));
            $new = trim((string) $newData[$field]);
            if ($old === $new) {
                continue;
            }
            if ($field === 'country_id') {
                $old = $countryNamesById[$old] ?? $old;
                $new = $countryNamesById[$new] ?? $new;
            }
            $changes[$field] = ['from' => $old, 'to' => $new];
        }
        return $changes;
    }

    // Helper methods for optimization
    private function buildCountryCache()
    {
        // Country name/alias resolution is shared with the participant importer via
        // MiscUtility so both agree on what a country cell means (e.g. "USAPI"). Previously
        // this cache had no alias pass, so colloquial/lab names silently resolved to null.
        return MiscUtility::buildCountryCache();
    }

    private function batchCheckDataManagerDuplicates($sheetData)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $emails = [];

        for ($i = 2; $i <= count($sheetData); $i++) {
            $email = filter_var(trim($sheetData[$i]['B'] ?? ''), FILTER_SANITIZE_EMAIL);
            if ($email && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emails[] = MiscUtility::sanitizeAndValidateEmail($email);
            } else {
                // Handle fake email generation case
                if (!empty($sheetData[$i]['C'])) {
                    $fakeEmail = MiscUtility::generateFakeEmailId($sheetData[$i]['C'], ($sheetData[$i]['D'] ?? '') . ' ' . ($sheetData[$i]['E'] ?? ''));
                    if ($fakeEmail) {
                        $emails[] = $fakeEmail;
                    }
                }
            }
        }

        $existingDataManagers = [];
        if (!empty($emails)) {
            $sql = $db->select()
                ->from('data_manager', ['primary_email', 'dm_id'])
                ->where('primary_email IN (?)', $emails);
            $results = $db->fetchAll($sql);
            foreach ($results as $row) {
                // Key on the lowercased email: inserts store primary_email lowercased, but a
                // fake/mixed-case sheet value looks up lowercased too — keying on the raw DB
                // value made those rows miss, take the insert path, and hit the unique key.
                $existingDataManagers[strtolower(trim((string) $row['primary_email']))] = $row;
            }
        }

        return [
            'dataManagers' => $existingDataManagers,
        ];
    }

    private function getCountryIdFromCache($countryInput, $countryCache)
    {
        $countryId = null; // Default country ID if not found

        if (!empty($countryInput)) {
            $key = mb_strtolower(trim($countryInput));
            $countryId = $countryCache[$key] ?? null;
        }

        return $countryId;
    }

    public function exportPTCCDetails($params)
    {

        $type = $params['type'] ?? 'normal';
        // active_list      = active PTCC only, no credentials
        // active_credentials = active PTCC only, with a deterministic password reset
        $activeOnly = in_array($type, ['active_list', 'active_credentials'], true);
        $withPassword = ($type === 'active_credentials');
        $resetCount = 0;
        $resetLogins = [];

        try {
            $excel = new Spreadsheet();

            $output = [];
            $sheet = $excel->getActiveSheet();

            $colNo = 0;
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $ptccQuery = $this->getAdapter()->select()
                ->from(['u' => $this->_name], [new Zend_Db_Expr('SQL_CALC_FOUND_ROWS *')])
                ->joinLeft(['pcm' => 'ptcc_countries_map'], 'pcm.ptcc_id=u.dm_id', [
                    'state' => new Zend_Db_Expr("GROUP_CONCAT(DISTINCT pcm.state SEPARATOR ', ')"),
                    'district' => new Zend_Db_Expr("GROUP_CONCAT(DISTINCT pcm.district SEPARATOR ', ')"),
                ])->joinLeft(['c' => 'countries'], 'c.id=pcm.country_id', ['c.iso_name'])
                ->joinLeft(['pmm' => 'participant_manager_map'], 'pmm.dm_id=u.dm_id', [])
                ->where("data_manager_type = 'ptcc'")
                ->group('u.dm_id');
            if ($activeOnly) {
                $ptccQuery = $ptccQuery->where("u.status = 'active'");
            }
            if ($type == 'mapped') {
                $ptccQuery = $ptccQuery->joinLeft(['p' => 'participant'], 'pmm.participant_id=p.participant_id', ['unique_identifier', 'labName' => 'lab_name', 'pmobile' => 'mobile', 'email']);
                $ptccQuery = $ptccQuery->group('p.participant_id');
            }
            $totalResult = $db->fetchAll($ptccQuery);

            // Assemble headings after the query so State / District are dropped
            // entirely when no PTCC has any value for them (no dead columns).
            $hasState = false;
            $hasDistrict = false;
            foreach ($totalResult as $r) {
                if (trim((string) ($r['state'] ?? '')) !== '') {
                    $hasState = true;
                }
                if (trim((string) ($r['district'] ?? '')) !== '') {
                    $hasDistrict = true;
                }
                if ($hasState && $hasDistrict) {
                    break;
                }
            }

            $headings = ['PTCC Name', 'Cell/Mobile', 'Primary Email', 'Status', 'Country'];
            if ($hasState) {
                $headings[] = 'State';
            }
            if ($hasDistrict) {
                $headings[] = 'District';
            }
            if ($type == 'mapped') {
                $headings[] = 'Participant ID';
                $headings[] = 'Lab Name/Participant Name';
                $headings[] = 'Cell/Mobile';
                $headings[] = 'Email';
            }
            if ($withPassword) {
                $headings[] = 'Login';
                $headings[] = 'Password';
            }

            foreach ($headings as $value) {
                $sheet->getCell(Coordinate::stringFromColumnIndex($colNo + 1) . 1)
                    ->setValueExplicit(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
                $sheet->getStyle(Coordinate::stringFromColumnIndex($colNo + 1) . 1, null, null)->getFont()->setBold(true);
                $colNo++;
            }
            if (isset($totalResult) && !empty($totalResult)) {
                foreach ($totalResult as $aRow) {
                    $row = [];
                    $row[] = ucwords($aRow['first_name'] . ' ' . $aRow['last_name']) ?? null;
                    $row[] = $aRow['mobile'] ?? null;
                    $row[] = $aRow['primary_email'] ?? null;
                    $row[] = ucwords($aRow['status'] ?? '');
                    $row[] = ucwords($aRow['iso_name'] ?? '');
                    if ($hasState) {
                        $row[] = ucwords($aRow['state'] ?? '');
                    }
                    if ($hasDistrict) {
                        $row[] = ucwords($aRow['district'] ?? '');
                    }
                    if ($type == 'mapped') {
                        $row[] = $aRow['unique_identifier'] ?? null;
                        $row[] = ucwords($aRow['labName'] ?? '');
                        $row[] = $aRow['pmobile'] ?? null;
                        $row[] = $aRow['email'] ?? null;
                    }
                    if ($withPassword) {
                        // Login is the PTCC's primary email; the password is the same
                        // deterministic HMAC value the TB forms use, written back to the
                        // DB so the exported credential is the one that actually works.
                        $login = trim((string) ($aRow['primary_email'] ?? ''));
                        $password = '';
                        if ($login !== '') {
                            $password = MiscUtility::generateTempPassword($login);
                            if ($this->updatePasswordFromAdmin($login, $password, true)) {
                                $resetCount++;
                                $resetLogins[] = $login;
                            }
                        }
                        $row[] = $login;
                        $row[] = $password;
                    }
                    $output[] = $row;
                }
            } else {
                $row = [];
                $row[] = 'No result found';
                $output[] = $row;
            }

            foreach ($output as $rowNo => $rowData) {
                $colNo = 0;
                foreach ($rowData as $value) {
                    if (!isset($value)) {
                        $value = '';
                    }
                    $sheet->getCell(Coordinate::stringFromColumnIndex($colNo + 1) . $rowNo + 2)
                        ->setValueExplicit(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
                    if ($colNo == (sizeof($headings) - 1)) {
                        $sheet->getColumnDimensionByColumn($colNo)->setWidth(100);
                        $sheet->getStyle(Coordinate::stringFromColumnIndex($colNo + 1) . $rowNo + 2, null, null)->getAlignment()->setWrapText(true);
                    }
                    $colNo++;
                }
            }
            foreach (range('A', 'Z') as $columnID) {
                $sheet->getColumnDimension($columnID)->setAutoSize(true);
            }
            $tempUploadFolder = realpath(TEMP_UPLOAD_PATH);
            if (!file_exists($tempUploadFolder) && !is_dir($tempUploadFolder)) {
                mkdir($tempUploadFolder);
            }

            // One audit entry for the whole bulk reset, not one per PTCC. Passwords
            // are already reset by this point, so a non-critical audit hiccup must
            // never sink the export — keep it isolated.
            if ($withPassword && $resetCount > 0) {
                try {
                    (new Application_Model_DbTable_AuditLog())
                        ->addNewAuditLog("Bulk deterministic password reset for {$resetCount} active PTCC via credentials export", 'password-reset', null, [
                            'facts' => ['Passwords reset' => $resetCount],
                            'list' => ['title' => 'PTCC logins reset', 'rows' => array_values(array_unique($resetLogins))],
                        ]);
                } catch (Throwable $auditEx) {
                    Pt_Commons_LoggerUtility::logError('PTCC credentials export: audit log failed: ' . $auditEx->getMessage());
                }
            }

            $writer = IOFactory::createWriter($excel, 'Xlsx');
            $namePart = $withPassword ? 'ACTIVE-CREDENTIALS' : ($activeOnly ? 'ACTIVE-LIST' : 'MANAGER-LIST');
            $filename = 'PTCC-' . $namePart . '-' . date('d-M-Y-H-i-s') . '.xlsx';
            $writer->save($tempUploadFolder . DIRECTORY_SEPARATOR . $filename);
            return $filename;
        } catch (Exception $exc) {
            Pt_Commons_LoggerUtility::logError('Failed to generate PTCC manager list report (Excel): ' . $exc->getMessage(), [
                'file' => $exc->getFile(),
                'line' => $exc->getLine(),
                'trace' => $exc->getTraceAsString(),
            ]);

            return '';
        }
    }

    public function dmParticipantMap($params, $dmId, bool $isPtcc = false, bool $participantSide = false)
    {
        $db = Zend_Db_Table_Abstract::getAdapter();
        if (!isset($dmId) || empty($dmId)) {
            return false;
        }
        $common = new Application_Service_Common();
        $inTx = false;
        try {
            if (!$isPtcc) {

                if ($participantSide) {
                    $params['participantsList'] = (array) $params['participantsList'];
                    $ids = array_values(array_filter(array_map('intval', $params['participantsList'])));
                    if (empty($ids)) {
                        return ['ok' => true, 'count' => 0, 'skipped' => true];
                    }
                    $db->beginTransaction();
                    $inTx = true;
                    $db->delete('participant_manager_map', ['participant_id IN(' . implode(',', $ids) . ')']);
                    $data = [];
                    foreach ($dmId as $dm) {
                        $data[] = [
                            'participant_id' => $ids[0],
                            'dm_id' => (int) $dm,
                        ];
                    }
                } else {

                    $ids = array_values(array_filter(array_map('intval', (array) $params['participantsList'])));
                    $allowEmpty = !empty($params['allowEmptyMapping']);
                    if (empty($ids) && !$allowEmpty) {
                        // refuse to wipe — caller must opt in via allowEmptyMapping
                        return ['ok' => false, 'count' => 0, 'error' => 'empty_selection'];
                    }
                    $db->beginTransaction();
                    $inTx = true;
                    // The pickers that send this list only load active participants, so a
                    // link to an inactive or pending one was never on screen to keep.
                    // Only active links are replaced. The others survive the save.
                    $onlyActive = "participant_id IN (SELECT participant_id FROM participant WHERE status = 'active')";
                    if (!empty($ids)) {
                        $db->delete('participant_manager_map', ['participant_id NOT IN(' . implode(',', $ids) . ')', 'dm_id = ' . (int) $dmId, $onlyActive]);
                    } else {
                        // explicit clear-all
                        $db->delete('participant_manager_map', ['dm_id = ' . (int) $dmId, $onlyActive]);
                    }
                    $data = [];
                    foreach ($ids as $p) {
                        $data[] = [
                            'participant_id' => $p,
                            'dm_id' => (int) $dmId,
                        ];
                    }
                }
                if (!empty($data)) {
                    $common->insertMultiple('participant_manager_map', $data, true);
                }
                $db->commit();
                $inTx = false;
                return ['ok' => true, 'count' => count($ids)];
            } elseif ($isPtcc) {
                $params['district'] = isset($params['district']) ? $common->removeEmpty((array) $params['district']) : [];
                $params['province'] = isset($params['province']) ? $common->removeEmpty((array) $params['province']) : [];
                $params['country'] = isset($params['country']) ? $common->removeEmpty((array) $params['country']) : [];
                // Save the PTCC's areas, then map its labs by the same rule the
                // lab-side sync and the daily job use, so all three agree
                $count = 0;
                if (!empty($params['district']) || !empty($params['province']) || !empty($params['country'])) {
                    $db->delete('ptcc_countries_map', ['ptcc_id = ?' => $dmId]);
                    $this->mapPtccLocations($params, $dmId);
                    $this->syncPtccParticipants(null, [(int) $dmId]);
                    $count = (int) $db->fetchOne('SELECT COUNT(*) FROM participant_manager_map WHERE dm_id = ?', [(int) $dmId]);
                }
                // Report how many participants this PTCC was mapped to so callers can surface
                // it (0 is legitimate — a valid location with no participants yet — not an error).
                return ['ok' => true, 'count' => $count];
            }
        } catch (Throwable $e) {
            if ($inTx) {
                try {
                    $db->rollBack();
                } catch (Exception $ignored) {
                }
            }
            $traceId = 'pmm-' . bin2hex(random_bytes(4));
            Pt_Commons_LoggerUtility::logError('dmParticipantMap failed', [
                'trace_id' => $traceId,
                'dm_id' => $dmId,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return ['ok' => false, 'count' => 0, 'error' => 'save_failed', 'trace_id' => $traceId];
        }
    }

    public function setLoginAtempBan($email)
    {
        return $this->update(
            ['login_ban' => 'yes'],
            ['primary_email = ?' => $email]
        );
    }

    public function fethDataByCredentials($email, $password)
    {
        // Authentication should only look up by identity; the password check happens via password_verify().
        return $this->fetchDataManagerByEmail($email);
    }

    private function fetchDataManagerByEmail($email)
    {
        return $this->fetchRow(
            $this->select()
                ->from('data_manager')
                ->where('primary_email = ?', $email)
        );
    }

    private function fetchDataManagerByAuthToken($authToken)
    {
        return $this->fetchRow(
            $this->select()
                ->from('data_manager')
                ->where('auth_token = ?', $authToken)
        );
    }

    public function fetchDataManaersByParticipantId($participantId)
    {
        $query = $this->getAdapter()->select()
            ->from(['pmm' => 'participant_manager_map'], [])
            ->joinLeft(['dm' => 'data_manager'], 'pmm.dm_id=dm.dm_id', ['dm_id', 'first_name', 'last_name', 'institute', 'primary_email'])
            ->where('pmm.participant_id = ?', $participantId);
        return $this->getAdapter()->fetchAll($query);
    }

    private function decodeParticipantList($value): array
    {
        // Front-end sends the selected participant ids as a single
        // JSON-encoded hidden input to dodge PHP's max_input_vars cap.
        // Tolerate the legacy array form too.
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = Pt_Commons_JsonUtility::safeDecode($value);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return [];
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
