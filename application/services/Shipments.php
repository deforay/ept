<?php

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

class Application_Service_Shipments
{
    protected $tempUploadDirectory;
    protected $translator;
    public function __construct()
    {
        $this->tempUploadDirectory = realpath(TEMP_UPLOAD_PATH);

        $this->translator = Zend_Registry::get('translate');
    }

    /**
     * Canonical home of a shipment's TB-forms bundle: downloads/tb-forms/, which
     * nothing prunes. It used to live in public/temporary, which housekeeping
     * clears at 7 days — a leftover copy found there is migrated in.
     *
     * @return string|null Path to the zip, or null when no bundle exists.
     */
    public static function resolveTbFormsZip(string $shipmentCode): ?string
    {
        $zipName = $shipmentCode . '-TB-FORMS.zip';
        $canonical = DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'tb-forms' . DIRECTORY_SEPARATOR . $zipName;
        if (file_exists($canonical)) {
            return $canonical;
        }
        $legacy = TEMP_UPLOAD_PATH . DIRECTORY_SEPARATOR . $zipName;
        if (file_exists($legacy)) {
            if (!is_dir(dirname($canonical))) {
                @mkdir(dirname($canonical), 0777, true);
            }
            if (@rename($legacy, $canonical)) {
                return $canonical;
            }
            return $legacy; // move failed — keep serving the copy we have
        }
        return null;
    }

    /**
     * A single participant's TB form file name, as written by generateFormPDF()
     * and as stored inside the shipment bundle zip.
     */
    public static function tbFormFileName(string $shipmentCode, string $uniqueIdentifier): string
    {
        return 'TB-FORM-' . $shipmentCode . '-' . $uniqueIdentifier . '.pdf';
    }

    /**
     * Durable home of one participant's TB form: downloads/<unique_identifier>/,
     * the same ownership-gated folder the participant's other files live in.
     */
    public static function tbFormParticipantPath(string $shipmentCode, string $uniqueIdentifier): string
    {
        return DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . $uniqueIdentifier
            . DIRECTORY_SEPARATOR . self::tbFormFileName($shipmentCode, $uniqueIdentifier);
    }

    /**
     * Find a participant's TB form. generateFormPDF() writes it to
     * downloads/<unique_identifier>/ as it goes, so that is where it normally
     * lives; the generation staging folder is only a fallback for a run that
     * happened before that, and housekeeping prunes it at 7 days anyway
     * (bin/housekeeping.php). Forms generated before this landed are placed in
     * the durable folder once by bin/dev/backfill-tb-forms.php.
     *
     * @return string|null Absolute path to the PDF, or null when none exists.
     */
    public static function resolveTbFormForParticipant(string $shipmentCode, string $uniqueIdentifier): ?string
    {
        // Both values become path segments, so a separator or traversal in either
        // would step outside the participant's folder.
        if (
            $shipmentCode === '' || $uniqueIdentifier === ''
            || $shipmentCode !== basename($shipmentCode) || $uniqueIdentifier !== basename($uniqueIdentifier)
            || str_contains($shipmentCode, '\\') || str_contains($uniqueIdentifier, '\\')
        ) {
            return null;
        }

        $durable = self::tbFormParticipantPath($shipmentCode, $uniqueIdentifier);
        if (is_file($durable)) {
            return $durable;
        }

        $staging = TEMP_UPLOAD_PATH . DIRECTORY_SEPARATOR . $shipmentCode
            . DIRECTORY_SEPARATOR . self::tbFormFileName($shipmentCode, $uniqueIdentifier);
        if (is_file($staging)) {
            if (!is_dir(dirname($durable))) {
                @mkdir(dirname($durable), 0777, true);
            }
            return @copy($staging, $durable) ? $durable : $staging;
        }

        return null;
    }

    /**
     * Why a "could not test" response cannot be saved, or null when it can. The
     * response forms check the same rules: a lab that could not test must pick a
     * reason, and the "Other" reason needs a comment. Only TB saves drafts, so
     * only the TB save passes $allowDraft. Every other scheme ignores isDraft.
     *
     * @param array<string, mixed> $params the posted response form
     * @param bool $allowDraft true when the scheme saves drafts, so a draft is not checked
     * @return string|null the message to show, untranslated
     */
    public static function notTestedReasonProblem(array $params, bool $allowDraft = false): ?string
    {
        if (($params['isPtTestNotPerformed'] ?? '') !== 'yes') {
            return null;
        }
        if ($allowDraft && ($params['isDraft'] ?? '') === 'yes') {
            return null;
        }
        $reason = trim((string) ($params['ptNotTestedReason'] ?? ''));
        if (!ctype_digit($reason) || (int) $reason <= 0) {
            return Pt_Commons_TranslateUtility::markForTranslation('Please select the reason for not testing the PT panel.');
        }
        if ((int) $reason === Application_Model_DbTable_ResponseNotTestedReasons::OTHER_REASON_ID
            && trim((string) ($params['ptNotTestedComments'] ?? '')) === '') {
            return Pt_Commons_TranslateUtility::markForTranslation('Please explain in the comments why the PT panel was not tested.');
        }
        return null;
    }

    /**
     * Response status for a submission the participant is saving.
     *
     * A lab that comes back to say it could not test — no kits, nobody trained — has taken
     * part, but it has not submitted results. Storing that as 'nottested' keeps the two apart
     * at the source, instead of leaving every report, grid and dashboard to re-derive it from
     * is_pt_test_not_performed. Recomputed on each save, so a lab that later returns and enters
     * results goes back to 'responded'.
     */
    private static function responseStatusForSubmission(array $params): string
    {
        return (($params['isPtTestNotPerformed'] ?? '') === 'yes') ? 'nottested' : 'responded';
    }

    /**
     * Stamp shipment_participant_map.started_at the first time a participant opens the
     * response form. This is the "started the test" moment the late-submission check
     * compares against - the participant may open the form before the deadline and only
     * finish (confirm) after it.
     *
     * Set once and never overwritten. No-op for admin-side access, for closed/finalized
     * shipments (a start recorded after the shipment shut can never make a submission
     * "late") and for view-only data managers - all covered by isShipmentEditable().
     */
    public function recordResponseStart($shipmentId, $participantId): void
    {
        $shipmentId = (int) $shipmentId;
        $participantId = (int) $participantId;
        if ($shipmentId <= 0 || $participantId <= 0) {
            return;
        }
        if (!$this->isShipmentEditable($shipmentId, $participantId)) {
            return;
        }
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $db->update(
            'shipment_participant_map',
            // PHP clock, not MySQL now(): responseInstant() reads it in the app timezone.
            ['started_at' => Pt_Commons_DateUtility::getCurrentDateTime()],
            $db->quoteInto('shipment_id = ?', $shipmentId)
                . ' AND ' . $db->quoteInto('participant_id = ?', $participantId)
                . ' AND started_at IS NULL'
        );
    }

    /**
     * True when a participant may still save a response even though the shipment has
     * auto-closed at its deadline - a grace window for "started before the deadline,
     * finishing just after it".
     *
     * All must hold: the late_submission_grace_minutes config is > 0; the caller is not a
     * view-only data manager; the shipment is not finalized or cancelled; the participant's
     * started_at is on/before the deadline; and now is strictly after the deadline but
     * within the grace window. The strict "after the deadline" lower bound means a shipment
     * a coordinator closed early is never reopened by this.
     */
    public function isWithinLateSubmissionGrace($shipmentId, $participantId): bool
    {
        $graceMinutes = (int) (Application_Service_Common::getConfig('late_submission_grace_minutes') ?: 0);
        if ($graceMinutes <= 0) {
            return false;
        }

        $dm = new Zend_Session_Namespace('datamanagers');
        if (($dm->view_only_access ?? '') === 'yes') {
            return false;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $shipment = $db->fetchRow(
            $db->select()->from('shipment', ['status', 'cancelled_at', 'response_deadline'])
                ->where('shipment_id = ?', (int) $shipmentId)
        );
        if (!$shipment || $shipment['status'] === 'finalized' || !empty($shipment['cancelled_at'])) {
            return false;
        }

        $startedAt = $db->fetchOne(
            $db->select()->from('shipment_participant_map', 'started_at')
                ->where('shipment_id = ?', (int) $shipmentId)
                ->where('participant_id = ?', (int) $participantId)
        );
        if (empty($startedAt) || strncmp((string) $startedAt, '0000', 4) === 0) {
            return false;
        }

        $cutoff = Pt_Commons_DateUtility::shipmentCutoff($shipment['response_deadline']);
        $startInstant = Pt_Commons_DateUtility::responseInstant($startedAt);
        if (!$cutoff || !$startInstant || $startInstant > $cutoff) {
            return false;
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $graceEnd = $cutoff->modify('+' . $graceMinutes . ' minutes');
        return $now > $cutoff && $now <= $graceEnd;
    }

    /**
     * Late-submission capture (participant side).
     *
     * started_at is stamped when the participant opens the response form (see
     * recordResponseStart()). When that start was on or before the shipment deadline but
     * the response is being saved after it, the result is still stored in full but held as
     * response_status = 'late_submitted' with late_submit_status = 1, until an admin
     * approves it (approval sets the status to 'responded' and the flag to
     * Application_Service_Evaluation::LATE_SUBMIT_APPROVED). Deadline vs. instant comparison uses the same helpers the evaluator uses
     * so both code paths agree. Admin edits (reqAccessFrom = 'admin') are exempt. If no
     * start was ever recorded, the row is left as an ordinary response.
     *
     * @param  string $responseStatus status already computed by responseStatusForSubmission()
     * @return array{responseStatus: string, columns: array<string, mixed>}
     *         the (possibly rewritten) status and the extra shipment_participant_map columns
     */
    /**
     * True only when the form claims an admin edit AND an administrator is signed in.
     * reqAccessFrom comes from the POST body, so it is never trusted on its own: an admin
     * edit skips the shipment lock and late-submission capture.
     */
    /**
     * How an administrator opens a response page from evaluate: whether they may edit
     * responses, and whether the page is read-only. It is read-only when asked for
     * (mode/view) or when the administrator lacks the edit-participant-response
     * privilege, because the evaluate list shows them only the View button.
     *
     * @return array{0: bool, 1: bool} [canEditResponse, viewOnly]
     */
    public static function adminResponseMode(?string $mode): array
    {
        $adminSession = new Zend_Session_Namespace('administrators');
        $privileges = $adminSession->privileges ? explode(',', $adminSession->privileges) : [];
        $canEdit = in_array('edit-participant-response', $privileges, true);
        return [$canEdit, $mode === 'view' || !$canEdit];
    }

    public static function isAdminEdit(array $params): bool
    {
        if (($params['reqAccessFrom'] ?? '') !== 'admin') {
            return false;
        }
        $adminAuthNameSpace = new Zend_Session_Namespace('administrators');
        return !empty($adminAuthNameSpace->admin_id);
    }

    /**
     * The response_status an admin edit saves. An edit never decides a late
     * submission: one that waits for a decision or was rejected keeps its status, so
     * only Allow Late Submission can make it count. Marking the response not tested
     * still saves 'nottested'.
     */
    private static function adminEditStatus($db, int $mapId, string $responseStatus): string
    {
        if ($responseStatus !== 'responded' || $mapId <= 0) {
            return $responseStatus;
        }
        $row = $db->fetchRow(
            $db->select()
                ->from('shipment_participant_map', ['response_status', 'late_submit_status'])
                ->where('map_id = ?', $mapId)
        );

        return $row && Application_Service_Evaluation::isUnapprovedLateSubmission($row)
            ? (string) $row['response_status']
            : $responseStatus;
    }

    private static function lateSubmissionCapture(array $params, string $responseStatus): array
    {
        $columns = ['late_submit_status' => 0];
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $mapId = (int) ($params['smid'] ?? 0);

        if (self::isAdminEdit($params)) {
            return ['responseStatus' => self::adminEditStatus($db, $mapId, $responseStatus), 'columns' => []];
        }

        $row = $mapId > 0
            ? $db->fetchRow(
                $db->select()
                    ->from('shipment_participant_map', ['started_at'])
                    ->where('map_id = ?', $mapId)
            )
            : null;

        $startedAt = $row['started_at'] ?? null;
        // The submit moment on the same clock started_at was written with.
        $submittedNow = Pt_Commons_DateUtility::getCurrentDateTime();

        if (empty($startedAt) || strncmp((string) $startedAt, '0000', 4) === 0) {
            // No recorded start (participant reached the POST without opening the form) -
            // treat as an ordinary response.
            return ['responseStatus' => $responseStatus, 'columns' => $columns];
        }

        $deadline = !empty($params['shipmentId'])
            ? $db->fetchOne($db->select()->from('shipment', 'response_deadline')->where('shipment_id = ?', $params['shipmentId']))
            : null;
        if (empty($deadline)) {
            $deadline = $params['hdLastDate'] ?? null;
        }

        $cutoff = Pt_Commons_DateUtility::shipmentCutoff($deadline);
        $startInstant = Pt_Commons_DateUtility::responseInstant($startedAt);
        $submitInstant = Pt_Commons_DateUtility::responseInstant($submittedNow);

        $isLateSubmit = $cutoff && $startInstant && $submitInstant
            && $startInstant <= $cutoff && $submitInstant > $cutoff;

        if ($isLateSubmit && ($params['isPtTestNotPerformed'] ?? '') !== 'yes') {
            $responseStatus = 'late_submitted';
            $columns['late_submit_status'] = 1;
        }

        return ['responseStatus' => $responseStatus, 'columns' => $columns];
    }

    /**
     * The web saves check the lock by shipmentId/participantId but write by smid, so the
     * posted smid must be the map row for that same shipment and participant - otherwise
     * an open shipment's id could be used to overwrite a finalized response.
     */
    private function mapMatchesShipment(array $params): bool
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        return (bool) $db->fetchOne(
            $db->select()
                ->from('shipment_participant_map', ['map_id'])
                ->where('map_id = ?', (int) ($params['smid'] ?? 0))
                ->where('shipment_id = ?', (int) ($params['shipmentId'] ?? 0))
                ->where('participant_id = ?', (int) ($params['participantId'] ?? 0))
        );
    }

    private function logResponseSave($scheme, $params)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $shipmentCode = '';
        $participantLabel = '';
        if (!empty($params['shipmentId'])) {
            $shipmentCode = (string) $db->fetchOne(
                $db->select()->from('shipment', 'shipment_code')->where('shipment_id = ?', $params['shipmentId'])
            );
        }
        if (!empty($params['participantId'])) {
            $row = $db->fetchRow(
                $db->select()
                    ->from('participant', ['unique_identifier', 'individual', 'lab_name', 'first_name', 'last_name'])
                    ->where('participant_id = ?', $params['participantId'])
            );
            if ($row) {
                $name = Application_Model_DbTable_Participants::formatParticipantName($row);
                $uid = (string) ($row['unique_identifier'] ?? '');
                $participantLabel = $uid !== '' ? $uid : $name;
            }
        }

        $shipmentLabel = $shipmentCode !== '' ? $shipmentCode : ('#' . ($params['shipmentId'] ?? '?'));
        $partLabel = $participantLabel !== '' ? $participantLabel : ('#' . ($params['participantId'] ?? '?'));

        // Detect prior saves: was the response already submitted before this save?
        // shipment_participant_map.created_on_user is set on the first user save and not
        // overwritten on later saves; if it predates this request we are editing.
        $priorSave = false;
        $priorSubmit = false;
        if (!empty($params['shipmentId']) && !empty($params['participantId'])) {
            $row = $db->fetchRow(
                $db->select()
                    ->from('shipment_participant_map', ['created_on_user', 'evaluation_status'])
                    ->where('shipment_id = ?', $params['shipmentId'])
                    ->where('participant_id = ?', $params['participantId'])
            );
            if ($row && !empty($row['created_on_user'])) {
                $createdAt = strtotime((string) $row['created_on_user']);
                // Treat anything older than the current minute as a prior save
                if ($createdAt && $createdAt < (time() - 60)) {
                    $priorSave = true;
                }
            }
            if ($priorSave) {
                // Look back at audit log to see if it was previously fully submitted
                $likeMatch = "%{$scheme} response - {$shipmentLabel} / {$partLabel}";
                $priorSubmit = (bool) $db->fetchOne(
                    $db->select()
                        ->from('audit_log', new Zend_Db_Expr('1'))
                        ->where('type = ?', 'response')
                        ->where("statement LIKE 'Submitted %' OR statement LIKE 'Admin saved %'")
                        ->where('statement LIKE ?', $likeMatch)
                        ->limit(1)
                );
            }
        }

        $confirmForm = isset($params['confirmForm']) && trim($params['confirmForm']) === 'yes';
        $adminOverride = self::isAdminEdit($params);
        // Only TB has a real "Save as Draft" path. For every other scheme, the
        // first click of Submit is a UX confirmation step that re-renders the
        // form expecting a Confirm click — not a draft. Skip logging it so the
        // audit log only records the final submission.
        $isTbDraft = $scheme === 'TB' && isset($params['isDraft']) && trim($params['isDraft']) === 'yes';

        if (!$confirmForm && !$adminOverride && !$isTbDraft) {
            return;
        }

        if ($adminOverride) {
            $verb = $priorSave ? 'Admin edited' : 'Admin saved';
        } elseif ($isTbDraft) {
            $verb = $priorSave ? 'Edited draft' : 'Saved draft';
        } else {
            if ($priorSubmit) {
                $verb = 'Edited submitted';
            } elseif ($priorSave) {
                $verb = 'Submitted (after draft)';
            } else {
                $verb = 'Submitted';
            }
        }

        $extra = [
            'entity' => ['type' => 'shipment', 'id' => (int) ($params['shipmentId'] ?? 0), 'label' => $shipmentCode],
            'facts' => [
                'Lab ID' => $partLabel,
                'Edited an earlier submission' => $adminOverride ? $priorSave : $priorSubmit,
            ],
        ];
        if ($adminOverride) {
            $evaluationChanges = $this->adminEvaluationChanges((int) ($params['smid'] ?? 0));
            if ($evaluationChanges !== []) {
                $extra['changes'] = $evaluationChanges;
                $extra['importantFields'] = self::ADMIN_EVALUATION_SCORING_FIELDS;
            }
        }
        Application_Model_DbTable_AuditLog::record(
            "{$verb} {$scheme} response - {$shipmentLabel} / {$partLabel}",
            'response',
            $extra
        );
    }

    /** Evaluation fields an admin edits on a response, with the labels the form shows. */
    private const ADMIN_EVALUATION_LABELS = [
        'manual_override' => 'Manually Override Results',
        'shipment_score' => 'Shipment Score',
        'documentation_score' => 'Documentation Score',
        'final_result' => 'Final Result',
        'is_excluded' => 'Do you want to exclude this response from evaluation?',
        'evaluation_comment' => 'Evaluation Comment',
        'optional_eval_comment' => 'Optional Extra Comments',
        'is_followup' => 'Is the above a follow up comment for corrective action?',
    ];

    /** Evaluation fields that change a lab's score or whether it is scored. */
    public const ADMIN_EVALUATION_SCORING_FIELDS = ['manual_override', 'shipment_score', 'documentation_score', 'final_result', 'is_excluded'];

    /** @var array<int, array<string, mixed>> evaluation fields per map id, read before an admin edit */
    private array $adminEvaluationBefore = [];

    /**
     * The evaluation fields of one response in a form the audit log can compare.
     *
     * @return array<string, mixed>|null
     */
    public static function adminEvaluationSnapshot(int $mapId): ?array
    {
        if ($mapId <= 0) {
            return null;
        }
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $row = $db->fetchRow(
            $db->select()
                ->from('shipment_participant_map', array_keys(self::ADMIN_EVALUATION_LABELS))
                ->where('map_id = ?', $mapId)
        );
        if (!$row) {
            return null;
        }
        $finalResults = [1 => 'Pass', 2 => 'Fail', 3 => 'Excluded', 4 => 'Not Evaluated'];
        foreach (['manual_override', 'is_excluded', 'is_followup'] as $flag) {
            $row[$flag] = ($row[$flag] ?? '') === 'yes' ? 'yes' : 'no';
        }
        $row['final_result'] = $finalResults[(int) $row['final_result']] ?? (string) $row['final_result'];
        return $row;
    }

    /**
     * What an admin edit changed in a response's evaluation fields.
     *
     * @param array<string, mixed>|null $before from adminEvaluationSnapshot()
     * @return list<array{field: string, label: string, from: string, to: string}>
     */
    public static function adminEvaluationChangesSince(int $mapId, ?array $before): array
    {
        if ($before === null) {
            return [];
        }
        return Application_Model_DbTable_AuditLog::changes($before, self::adminEvaluationSnapshot($mapId), self::ADMIN_EVALUATION_LABELS);
    }

    /** Reads a response's evaluation fields once, before the first admin write to them. */
    private function captureAdminEvaluation(array $params): void
    {
        $mapId = (int) ($params['smid'] ?? 0);
        if ($mapId <= 0 || isset($this->adminEvaluationBefore[$mapId]) || !self::isAdminEdit($params)) {
            return;
        }
        try {
            $snapshot = self::adminEvaluationSnapshot($mapId);
            if ($snapshot !== null) {
                $this->adminEvaluationBefore[$mapId] = $snapshot;
            }
        } catch (Throwable $e) {
            Pt_Commons_LoggerUtility::logWarning('captureAdminEvaluation failed: ' . $e->getMessage());
        }
    }

    /** @return list<array{field: string, label: string, from: string, to: string}> */
    private function adminEvaluationChanges(int $mapId): array
    {
        try {
            return self::adminEvaluationChangesSince($mapId, $this->adminEvaluationBefore[$mapId] ?? null);
        } catch (Throwable $e) {
            Pt_Commons_LoggerUtility::logWarning('adminEvaluationChanges failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Log that a participant's results were deleted. Call it after the delete,
     * while the map row still says which shipment and lab it was.
     */
    private function auditResponseRemoval(int $mapId, string $scheme): void
    {
        try {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $row = $db->fetchRow(
                $db->select()
                    ->from(['spm' => 'shipment_participant_map'], ['shipment_id'])
                    ->join(['s' => 'shipment'], 's.shipment_id = spm.shipment_id', ['shipment_code'])
                    ->join(['p' => 'participant'], 'p.participant_id = spm.participant_id', ['unique_identifier'])
                    ->where('spm.map_id = ?', $mapId)
            );
            $code = (string) ($row['shipment_code'] ?? '');
            $labId = (string) ($row['unique_identifier'] ?? '');
            Application_Model_DbTable_AuditLog::record(
                "Deleted {$scheme} response - " . ($code !== '' ? $code : '?') . ' / ' . ($labId !== '' ? $labId : "#{$mapId}"),
                'response',
                [
                    'entity' => ['type' => 'shipment', 'id' => $row['shipment_id'] ?? null, 'label' => $code],
                    'facts' => ['Lab ID' => $labId],
                    'important' => true,
                    'reason' => 'Deletes submitted results',
                ]
            );
        } catch (Throwable $e) {
            Pt_Commons_LoggerUtility::logWarning('auditResponseRemoval failed: ' . $e->getMessage());
        }
    }

    /** Shipment fields an admin edits, with the labels the edit form shows. */
    private const SHIPMENT_AUDIT_LABELS = [
        'shipment_code' => 'Shipment Code',
        'response_deadline' => 'Result Due Date & Time',
        'auto_close_at_deadline' => 'Auto-close at deadline',
        'allow_editing_response' => 'Allow Editing Response',
        'issuing_authority' => 'Issuing Authority',
        'pt_co_ordinator_name' => 'PT Co-ordinator Name',
        'pt_co_ordinator_email' => 'PT Co-ordinator Email',
        'pt_co_ordinator_phone' => 'PT Co-ordinator Phone Number',
        'collect_feedback' => 'Collect Feedback',
        'response_switch' => 'Response switch',
        'number_of_samples' => 'Number of samples',
        'number_of_controls' => 'Number of controls',
    ];

    /** Shipment attributes, with the labels the sample forms show. */
    private const SHIPMENT_ATTRIBUTE_LABELS = [
        'sampleType' => 'Sample Type',
        'noOfTestsInPanel' => 'No. of tests in this Test Panel',
        'screeningTest' => 'Is this ONLY Screening Test Panel?',
        'dtsTestPanelType' => 'Allow users to Choose Screening/Confirmatory',
        'enableSyphilis' => 'Enable Syphilis',
        'enableRtri' => 'Enable RTRI',
        'panelName' => 'Panel Name',
        'noOfTest' => 'Number of Tests',
        'captureAdditionalDetails' => 'Capture Additional Detail',
        'additionalDetailLabel' => 'Additional Detail Label',
        'methodOfEvaluation' => 'Method of Evaluation',
        'score_per_sample' => 'Score Per Sample',
        'form_version' => 'Form Version',
        'tb_test_type' => 'Select Type of TB Test',
        'collect_qc_data' => 'Collect QC Data',
        'reportVersion' => 'Report Version',
        'effectiveDate' => 'Report Effective Date',
    ];

    /** Reference result table and the columns compared for each scheme. */
    private const REFERENCE_AUDIT = [
        'dts' => ['reference_result_dts', ['sample_label', 'sample_preparation_date', 'reference_result', 'syphilis_reference_result', 'dts_rtri_reference_result', 'control', 'mandatory', 'is_sample_diluted']],
        'eid' => ['reference_result_eid', ['sample_label', 'sample_preparation_date', 'reference_result', 'reference_hiv_ct_od', 'reference_ic_qs', 'control', 'mandatory']],
        'vl' => ['reference_result_vl', ['sample_label', 'sample_preparation_date', 'reference_result', 'control', 'mandatory']],
        'tb' => ['reference_result_tb', ['sample_label', 'sample_preparation_date', 'tb_isolate', 'mtb_detected', 'rif_resistance', 'control', 'mandatory']],
        'covid19' => ['reference_result_covid19', ['sample_label', 'sample_preparation_date', 'reference_result', 'control', 'mandatory', 'sample_score']],
        'recency' => ['reference_result_recency', ['sample_label', 'sample_preparation_date', 'reference_result', 'reference_control_line', 'reference_diagnosis_line', 'reference_longterm_line', 'control', 'mandatory']],
        'generic' => ['reference_result_generic_test', ['sample_label', 'sample_preparation_date', 'reference_result', 'control', 'mandatory']],
    ];

    /** Schemes whose reference results are r_possibleresult ids. */
    private const REFERENCE_RESULT_ID_SCHEMES = ['dts', 'eid', 'covid19', 'recency'];

    /** Reference columns that hold an r_possibleresult id in those schemes. */
    private const REFERENCE_RESULT_ID_COLUMNS = ['reference_result', 'syphilis_reference_result', 'dts_rtri_reference_result'];

    private const REFERENCE_AUDIT_LABELS = [
        'sample_label' => 'Sample Label',
        'sample_preparation_date' => 'Sample Preparation Date',
        'reference_result' => 'Reference Results',
        'syphilis_reference_result' => 'Syphilis Final Result',
        'dts_rtri_reference_result' => 'RTRI Final Result',
        'control' => 'Control?',
        'mandatory' => 'Mandatory?',
        'is_sample_diluted' => 'Is Sample Diluted?',
        'tb_isolate' => 'TB Isolate',
        'mtb_detected' => 'MTB Detected',
        'reference_control_line' => 'Control Line',
        'sample_score' => 'Score',
    ];

    /**
     * A shipment's editable fields and reference results, for comparing an
     * edit. Returns [] when it cannot be read, so the edit itself goes on.
     *
     * @param array<string, mixed> $shipment a shipment row
     * @return array<string, mixed>
     */
    private function shipmentAuditSnapshot(array $shipment): array
    {
        if (empty($shipment['shipment_id'])) {
            return [];
        }
        try {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $snapshot = [];
            foreach (array_keys(self::SHIPMENT_AUDIT_LABELS) as $field) {
                $snapshot[$field] = $shipment[$field] ?? null;
            }
            $attributes = json_decode((string) ($shipment['shipment_attributes'] ?? ''), true);
            $snapshot['attributes'] = is_array($attributes) ? $attributes : [];

            $scheme = (string) ($shipment['scheme_type'] ?? '');
            [$table, $columns] = self::REFERENCE_AUDIT[$scheme] ?? self::REFERENCE_AUDIT['generic'];
            $rows = $db->fetchAll(
                $db->select()
                    ->from($table)
                    ->where('shipment_id = ?', (int) $shipment['shipment_id'])
                    ->order('sample_id')
            );
            // Every saved column counts, not only the labelled ones, so no edit
            // is logged as "(no changes)". Labelled columns come first.
            if ($rows !== []) {
                $columns = array_values(array_unique(array_merge(
                    $columns,
                    array_filter(array_keys($rows[0]), [self::class, 'isAuditedReferenceColumn'])
                )));
            }
            $names = [];
            $usesIds = in_array($scheme, self::REFERENCE_RESULT_ID_SCHEMES, true);
            if ($usesIds) {
                $ids = [];
                foreach ($rows as $row) {
                    foreach (self::REFERENCE_RESULT_ID_COLUMNS as $column) {
                        if (isset($row[$column]) && is_numeric($row[$column])) {
                            $ids[(int) $row[$column]] = true;
                        }
                    }
                }
                if ($ids !== []) {
                    $names = $db->fetchPairs(
                        $db->select()->from('r_possibleresult', ['id', 'response'])->where('id IN (?)', array_keys($ids))
                    );
                }
            }
            $samples = [];
            foreach ($rows as $row) {
                $sample = [];
                foreach ($columns as $column) {
                    $value = $row[$column] ?? null;
                    if ($usesIds && in_array($column, self::REFERENCE_RESULT_ID_COLUMNS, true) && isset($names[$value])) {
                        $value = $names[$value];
                    } elseif ($column === 'control' || $column === 'mandatory') {
                        $value = (string) $value === '1' ? 'yes' : 'no';
                    }
                    $sample[$column] = $value;
                }
                $samples['Sample ' . $row['sample_id']] = $sample;
            }
            // Secondary reference tables (EIA, WB, rapid HIV, Geenius, VL methods,
            // recency assays...). Each sample's rows there become one value.
            foreach (self::referenceSideTables($db, $table) as $sideTable) {
                $sideRows = $db->fetchAll($db->select()->from($sideTable)->where('shipment_id = ?', (int) $shipment['shipment_id']));
                $bySample = [];
                foreach ($sideRows as $sideRow) {
                    $parts = [];
                    foreach ($sideRow as $column => $value) {
                        if (self::isAuditedReferenceColumn((string) $column)) {
                            $parts[] = $column . ': ' . $value;
                        }
                    }
                    $bySample[(string) ($sideRow['sample_id'] ?? '')][] = implode(', ', $parts);
                }
                foreach ($bySample as $sampleId => $lines) {
                    sort($lines);
                    $samples['Sample ' . $sampleId]['table:' . $sideTable] = implode(' | ', $lines);
                }
            }
            $snapshot['samples'] = $samples;
            return $snapshot;
        } catch (Throwable $e) {
            Pt_Commons_LoggerUtility::logWarning('shipmentAuditSnapshot failed: ' . $e->getMessage());
            return [];
        }
    }

    /** Keys and timestamps are not compared. */
    private static function isAuditedReferenceColumn(string $column): bool
    {
        return !in_array($column, ['shipment_id', 'sample_id', 'id'], true)
            && !preg_match('/^(?:(?:created|updated)_.*|.*_(?:on|by))$/', $column);
    }

    /**
     * Reference tables other than the scheme's main one that hold rows for a
     * shipment, found from the schema. The *_calculation(s) tables hold ranges
     * that scoring computes, not values an admin edits, so they are left out.
     *
     * @return string[]
     */
    private static function referenceSideTables(Zend_Db_Adapter_Abstract $db, string $mainTable): array
    {
        static $tables = null;
        if ($tables === null) {
            $tables = array_map('strval', $db->fetchCol(
                "SELECT TABLE_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'shipment_id'
                   AND TABLE_NAME LIKE 'reference\\_%' AND TABLE_NAME NOT LIKE 'reference\\_result\\_%'
                   AND TABLE_NAME NOT LIKE '%calculation%'"
            ));
        }
        return array_values(array_filter($tables, static fn (string $t) => $t !== $mainTable));
    }

    /**
     * Labels for a shipment snapshot. Sample fields are named after the
     * sample, such as "Sample A › Reference Results".
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, string>
     */
    private static function shipmentAuditLabels(array $before, array $after): array
    {
        $labels = self::SHIPMENT_AUDIT_LABELS;
        foreach (self::SHIPMENT_ATTRIBUTE_LABELS as $key => $label) {
            $labels['attributes.' . $key] = $label;
        }
        $samples = ($after['samples'] ?? []) + ($before['samples'] ?? []);
        foreach ($samples as $key => $sample) {
            $name = trim((string) ($sample['sample_label'] ?? ''));
            $name = $name !== '' ? $name : (string) $key;
            foreach (array_keys($sample) as $column) {
                $column = (string) $column;
                $columnLabel = str_starts_with($column, 'table:')
                    ? Application_Model_DbTable_AuditLog::humanize(substr($column, 6))
                    : (self::REFERENCE_AUDIT_LABELS[$column] ?? Application_Model_DbTable_AuditLog::humanize($column));
                $labels["samples.{$key}.{$column}"] = $name . ' › ' . $columnLabel;
            }
        }
        return $labels;
    }

    /**
     * Log a shipment edit with what changed. Flags it when the deadline,
     * samples or reference results changed after labs responded.
     *
     * @param array<string, mixed> $before from shipmentAuditSnapshot(), read before the edit
     */
    private function auditShipmentUpdate(int $shipmentId, array $before): void
    {
        try {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $row = $db->fetchRow($db->select()->from('shipment')->where('shipment_id = ?', $shipmentId));
            if (!$row) {
                return;
            }
            $after = $this->shipmentAuditSnapshot($row);
            $extra = [
                'entity' => ['type' => 'shipment', 'id' => $shipmentId, 'label' => $row['shipment_code']],
            ];
            if ($before !== [] && $after !== []) {
                $changes = Application_Model_DbTable_AuditLog::changes($before, $after, self::shipmentAuditLabels($before, $after));
                $extra['changes'] = $changes;
                $deadlineChanged = false;
                $samplesChanged = false;
                foreach ($changes as $change) {
                    if ($change['field'] === 'response_deadline') {
                        $deadlineChanged = true;
                    } elseif (str_starts_with($change['field'], 'samples.') || str_starts_with($change['field'], 'number_of_')) {
                        $samplesChanged = true;
                    }
                }
                if ($deadlineChanged || $samplesChanged) {
                    $responses = (int) $db->fetchOne(
                        $db->select()
                            ->from('shipment_participant_map', new Zend_Db_Expr('COUNT(*)'))
                            ->where('shipment_id = ?', $shipmentId)
                            ->where(Application_Service_Evaluation::sqlResponseSubmitted(''))
                    );
                    if ($responses > 0) {
                        $extra['important'] = true;
                        $extra['reason'] = $samplesChanged
                            ? 'Reference results changed after labs responded'
                            : 'Response deadline changed after labs responded';
                        $extra['facts'] = ['Responses received' => $responses];
                    }
                }
            }
            Application_Model_DbTable_AuditLog::record('Updated shipment - ' . $row['shipment_code'], 'shipment', $extra);
        } catch (Throwable $e) {
            Pt_Commons_LoggerUtility::logWarning('auditShipmentUpdate failed: ' . $e->getMessage());
        }
    }

    /**
     * Entity and facts for a file download. Files under the reports folder
     * name their shipment, and an individual report names its lab.
     *
     * @return array<string, mixed> $extra for the audit log
     */
    public static function downloadAuditExtra(string $realPath, string $link): array
    {
        $extra = ['facts' => ['File' => basename($realPath), 'Link' => $link]];
        try {
            $reportsDir = realpath(DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'reports');
            if ($reportsDir === false || !str_starts_with($realPath, $reportsDir . DIRECTORY_SEPARATOR)) {
                return $extra;
            }
            $parts = explode(DIRECTORY_SEPARATOR, substr($realPath, strlen($reportsDir) + 1));
            $code = count($parts) > 1 ? $parts[0] : preg_replace('/\.zip$/i', '', $parts[0]);
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $shipmentId = $db->fetchOne($db->select()->from('shipment', ['shipment_id'])->where('shipment_code = ?', $code));
            if (!$shipmentId) {
                return $extra;
            }
            $extra['entity'] = ['type' => 'shipment', 'id' => (int) $shipmentId, 'label' => $code];
            if (preg_match('/-(\d+)\.pdf$/i', basename($realPath), $m)) {
                $labId = $db->fetchOne(
                    $db->select()
                        ->from(['spm' => 'shipment_participant_map'], [])
                        ->join(['p' => 'participant'], 'p.participant_id = spm.participant_id', ['unique_identifier'])
                        ->where('spm.map_id = ?', (int) $m[1])
                        ->where('spm.shipment_id = ?', (int) $shipmentId)
                );
                if ($labId) {
                    $extra['facts']['Lab ID'] = $labId;
                }
            }
        } catch (Throwable $e) {
            Pt_Commons_LoggerUtility::logWarning('downloadAuditExtra failed: ' . $e->getMessage());
        }
        return $extra;
    }

    private function calculateMandatorySampleCount($mandatoryArr, $controlArr)
    {
        $count = 0;
        foreach ($mandatoryArr as $index => $isMandatory) {
            if ((string) $isMandatory === '1' && (string) $controlArr[$index] !== '1') {
                $count++;
            }
        }
        return $count;
    }

    public function getAllShipments($parameters)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // Grid columns: 0 Shipment (code + scheme), 1 PT Survey (code + date), 2 Due Date,
        // 3 Samples, 4 Participants, 5 Status (with the response switch), 6 Action.
        // $aColumns drives the per-column header filters, $searchColumns the global
        // search box, which still matches the scheme name and PT survey date shown
        // under each code.
        $aColumns = ['shipment_code', 'distribution_code', "DATE_FORMAT(response_deadline,'%d-%b-%Y %H:%i')", 'number_of_samples', '', 's.status'];
        $searchColumns = ['shipment_code', 'sl.scheme_name', 'distribution_code', "DATE_FORMAT(distribution_date,'%d-%b-%Y')", "DATE_FORMAT(response_deadline,'%d-%b-%Y %H:%i')", 'number_of_samples', 's.status'];
        $orderColumns = ['shipment_code', 'distribution_date', 'response_deadline', 'number_of_samples', 'total_participants', 's.status'];

        $sQuery = $db->select()->from(['s' => 'shipment'])
            ->join(['d' => 'distributions'], 'd.distribution_id = s.distribution_id', ['distribution_code', 'distribution_date'])
            ->joinLeft(['spm' => 'shipment_participant_map'], 's.shipment_id = spm.shipment_id', ['total_participants' => new Zend_Db_Expr('count(map_id)'), 'reported_count' => new Zend_Db_Expr('SUM(' . Application_Service_Evaluation::sqlResponseSubmitted('spm') . ')'), 'last_new_shipment_mailed_on', 'new_shipment_mail_count', 'shipment_test_report_date', 'response_status', 'notResponded' => new Zend_Db_Expr("SUM( CASE WHEN (spm.shipment_test_report_date IS NULL OR DATE(spm.shipment_test_report_date) = '0000-00-00' OR spm.response_status like 'noresponse') THEN 1 ELSE 0 END )")])
            ->join(['sl' => 'scheme_list'], 'sl.scheme_id=s.scheme_type', ['SCHEME' => 'sl.scheme_name', 'is_user_configured'])
            ->group('s.shipment_id');

        if (isset($parameters['scheme']) && $parameters['scheme'] != '') {
            $sQuery = $sQuery->where('s.scheme_type = ?', $parameters['scheme']);
        }

        if (isset($parameters['distribution']) && $parameters['distribution'] != '' && $parameters['distribution'] != 0) {
            $sQuery = $sQuery->where('s.distribution_id = ?', $parameters['distribution']);
        }

        // Cancelling is our soft-delete, so a cancelled shipment is hidden from every
        // view except the one that explicitly asks for it. Active/inactive describe
        // the response switch on live shipments and never include cancelled ones.
        $currentType = $parameters['currentType'] ?? 'all';
        if ($currentType == 'cancelled') {
            $sQuery = $sQuery->where('s.cancelled_at IS NOT NULL');
        } else {
            $sQuery = $sQuery->where('s.cancelled_at IS NULL');
            if ($currentType == 'active') {
                $sQuery = $sQuery->where("s.response_switch = 'on'");
            } elseif ($currentType == 'inactive') {
                $sQuery = $sQuery->where("s.response_switch = 'off'");
            }
        }

        foreach ([
            Pt_Commons_DataTable::searchWhere($db, ['sSearch' => $parameters['sSearch'] ?? ''], $searchColumns),
            Pt_Commons_DataTable::searchWhere($db, ['sSearch' => ''] + $parameters, $aColumns),
        ] as $where) {
            if ($where !== null) {
                $sQuery->where($where);
            }
        }
        Pt_Commons_DataTable::applyOrder($sQuery, $parameters, $orderColumns);
        Pt_Commons_DataTable::applyPaging($sQuery, $parameters);
        $rResult = $db->fetchAll($sQuery);

        /* Data set length after filtering */
        $iFilteredTotal = Pt_Commons_DataTable::countRows($sQuery);

        /* Total data set length — scoped the same way as the grid, so the "of N"
           count never includes rows the current view deliberately hides. */
        $sQuery = $db->select()->from('shipment', new Zend_Db_Expr("COUNT('shipment_id')"))
            ->where($currentType == 'cancelled' ? 'cancelled_at IS NOT NULL' : 'cancelled_at IS NULL');
        $aResultTotal = $db->fetchCol($sQuery);
        $iTotal = $aResultTotal[0];

        /*
         * Output
         */
        $output = [
            'sEcho' => (int) ($parameters['sEcho'] ?? 0),
            'iTotalRecords' => $iTotal,
            'iTotalDisplayRecords' => $iFilteredTotal,
            'aaData' => [],
        ];
        $dtsSchemeType = Pt_Commons_SchemeConfig::get('dts.dtsSchemeType');
        // TB form generation/download is only offered on the MTBEPT deployment.
        $isMtbeptInstance = (Application_Service_Common::getConfig('instance') === 'mtbept');

        foreach ($rResult as $aRow) {
            $mailedOn = '';
            $row = [];
            $isCancelled = !empty($aRow['cancelled_at']);
            if ($aRow['status'] == 'ready') {
                $btn = 'btn-success';
            } elseif ($aRow['status'] == 'pending') {
                $btn = 'btn-danger';
            } else {
                $btn = 'btn-primary';
            }
            if ($aRow['last_new_shipment_mailed_on'] != '') {
                $mailedOn = explode(' ', $aRow['last_new_shipment_mailed_on']);
                $mailedOn = Pt_Commons_DateUtility::humanReadableDateFormat($mailedOn[0]) . ' ' . $mailedOn[1];
            }
            $switchedOff = ($aRow['response_switch'] ?? '') === 'off';
            if (!$isCancelled && $aRow['status'] != 'finalized' && $aRow['status'] != 'ready' && $aRow['status'] != 'pending'
                && $switchedOff && !self::canReopenResponses($aRow)) {
                // Past the due date, so the switch cannot turn responses back on.
                $responseSwitch = '<span title="' . Pt_Commons_TranslateUtility::htmlTranslate('The due date has passed. Extend the due date to reopen responses.') . '">'
                    . Pt_Commons_TranslateUtility::htmlTranslate('Off') . '</span>';
            } elseif (!$isCancelled && $aRow['status'] != 'finalized' && $aRow['status'] != 'ready' && $aRow['status'] != 'pending') {
                $responseSwitch = "<select aria-label='" . Pt_Commons_TranslateUtility::htmlTranslate('Response') . "' onchange='responseSwitch(this.value," . $aRow['shipment_id'] . ")'>";
                $responseSwitch .= "<option value='on'" . (isset($aRow['response_switch']) && $aRow['response_switch'] == 'on' ? " selected='selected' " : '') . '>On</option>';
                $responseSwitch .= "<option value='off'" . (isset($aRow['response_switch']) && $aRow['response_switch'] == 'off' ? " selected='selected' " : '') . '>Off</option>';
                $responseSwitch .= '</select>';
            } else {
                $responseSwitch = '';
            }

            //$row[] = $aRow['shipment_code'];
            // Each code sits over the detail that identifies it: the scheme under the
            // shipment code, the PT survey date under the PT survey code.
            $row[] = '<strong>' . htmlspecialchars((string) $aRow['shipment_code'], ENT_QUOTES, 'UTF-8') . '</strong>'
                . '<small class="text-muted cell-sub">' . htmlspecialchars((string) $aRow['SCHEME'], ENT_QUOTES, 'UTF-8') . '</small>';
            $row[] = htmlspecialchars((string) $aRow['distribution_code'], ENT_QUOTES, 'UTF-8')
                . '<small class="text-muted cell-sub">' . Pt_Commons_DateUtility::humanReadableDateFormat($aRow['distribution_date']) . '</small>';
            // The deadline is judged in the programme's cutoff timezone, not the reader's,
            // so name that zone under the date — an admin abroad otherwise reads the time
            // as their own local clock.
            $dueDate = Pt_Commons_DateUtility::humanReadableDateFormat($aRow['response_deadline'], true);
            $row[] = empty($dueDate)
                ? ''
                : $dueDate . '<br /><small class="text-muted">' . htmlspecialchars(Pt_Commons_DateUtility::cutoffTimezoneLabel($aRow['response_deadline']), ENT_QUOTES) . '</small>';
            $row[] = $aRow['number_of_samples'];
            $row[] = $aRow['total_participants'];
            // The response switch only applies while a shipment is live, so it sits under
            // the status instead of filling a column that reads "-" on most rows.
            $row[] = ($isCancelled
                ? '<span class="label label-danger">' . Pt_Commons_TranslateUtility::htmlTranslate('Cancelled') . '</span>'
                : htmlspecialchars(ucfirst((string) $aRow['status']), ENT_QUOTES, 'UTF-8'))
                . ($responseSwitch === ''
                    ? ''
                    : '<span class="cell-sub response-switch"><small class="text-muted">' . Pt_Commons_TranslateUtility::htmlTranslate('Response') . '</small> ' . $responseSwitch . '</span>');
            //             $row[] = $mailedOn;
            //             $row[] = $aRow['new_shipment_mail_count'];
            $edit = '';
            $enrolled = '';
            $announcementMail = '';
            $informMail = '';
            $manageEnroll = '';

            // Finalized shipments get no Edit button (and no disabled "Finalized"
            // placeholder — the Status column already says it).
            if ($aRow['status'] != 'finalized') {
                $edit = '<a class="btn btn-primary btn-xs" href="/admin/shipment/edit/sid/' . base64_encode($aRow['shipment_id']) . '/userConfig/' . base64_encode($aRow['is_user_configured']) . '"><span><i class="icon-edit"></i> ' . Pt_Commons_TranslateUtility::htmlTranslate('Edit') . '</span></a>';
            }

            // Clone is offered for every shipment (including finalized) so the sample
            // panel and config can be re-used for a new PT Survey.
            $clone = '<a class="btn btn-warning btn-xs" href="/admin/shipment/clone/sid/' . base64_encode($aRow['shipment_id']) . '/userConfig/' . base64_encode($aRow['is_user_configured']) . '"><span><i class="icon-copy"></i> ' . Pt_Commons_TranslateUtility::htmlTranslate('Clone') . '</span></a>';

            // Enroll closes at the due date, the same as the ship-it page itself.
            if (
                $aRow['status'] != 'shipped' && $aRow['status'] != 'evaluated' && $aRow['status'] != 'finalized'
                && !Pt_Commons_DateUtility::deadlinePassed($aRow['response_deadline'] ?? null)
            ) {
                $enrolled = '<a class="btn ' . $btn . ' btn-xs" href="/admin/shipment/ship-it/sid/' . base64_encode($aRow['shipment_id']) . '"><span><i class="icon-user"></i> ' . Pt_Commons_TranslateUtility::htmlTranslate('Enroll') . '</span></a>';
            }
            // The disabled "Shipped" placeholder button is gone — the Status column
            // already carries that information. Notify is parked, not removed:
            // } elseif ($aRow['status'] == 'shipped') {
            //     $announcementMail = '<a class="btn btn-warning btn-xs" href="javascript:void(0);" title="Send the new shipment mail to participants" onclick="mailShipment(\'' . base64_encode($aRow['shipment_id']) . '\')"><span><i class="icon-bullhorn"></i> Notify</span></a>';
            // }
            if ($aRow['status'] == 'shipped' || $aRow['status'] == 'evaluated') {
                $manageEnroll = '<a class="btn btn-info btn-xs" href="/admin/shipment/manage-enroll/sid/' . base64_encode($aRow['shipment_id']) . '/sctype/' . base64_encode($aRow['scheme_type']) . '"><span><i class="icon-gear"></i> ' . Pt_Commons_TranslateUtility::htmlTranslate('Enrollment') . '</span></a>';
            }
            // Finalized and cancelled shipments are closed — no TB form
            // generation or download from this grid.
            $downloadAllTBForms = '';
            $tbFormPath = self::resolveTbFormsZip($aRow['shipment_code']);
            if ($isMtbeptInstance && $aRow['scheme_type'] == 'tb' && !$isCancelled && $aRow['status'] != 'finalized') {
                // A run in flight always wins over a leftover zip from an earlier
                // run — never offer a download that is about to be superseded.
                if (isset($aRow['tb_form_generated']) && $aRow['tb_form_generated'] == 'queued') {
                    // Anchors ignore the disabled attribute; the .disabled class is
                    // what actually kills the pointer.
                    $downloadAllTBForms = '<a class="btn btn-success btn-xs disabled" href="javascript:void(0);"><span><i class="icon-refresh"></i> ' . $this->translator->_('Generating TB Forms...') . ' </span></a>';
                } elseif ($tbFormPath !== null) {
                    $downloadAllTBForms = '<a href="/admin/shipment/download-tb/sid/' . $aRow['shipment_id'] . '/file/' . base64_encode($tbFormPath) . '" class="btn btn-default btn-xs" target="_BLANK"> <i class="icon icon-download"></i> ' . $this->translator->_('TB Forms') . '</a>';
                } elseif ($aRow['status'] == 'shipped' || $aRow['status'] == 'evaluated') {
                    $downloadAllTBForms = '<a class="btn btn-success btn-xs" href="javascript:void(0);" onclick="generateTBFormsPDF(\'' . base64_encode($aRow['shipment_id']) . '\', this);"><span><i class="icon-refresh"></i> ' . $this->translator->_('Generate TB Forms') . ' </span></a>';
                }
            }
            // A reminder only makes sense while participants can still respond: the
            // response switch is on, and either the due date (in the cutoff timezone)
            // has not passed or the shipment keeps accepting late responses.
            $cutoff = Pt_Commons_DateUtility::shipmentCutoff($aRow['response_deadline'] ?? null);
            $deadlinePassed = $cutoff !== null && new DateTimeImmutable('now', new DateTimeZone('UTC')) > $cutoff;
            $acceptsLateResponses = ($aRow['auto_close_at_deadline'] ?? 'yes') === 'no';
            $stillAcceptingResponses = ($aRow['response_switch'] ?? '') === 'on' && (!$deadlinePassed || $acceptsLateResponses);
            if ($stillAcceptingResponses && ($aRow['status'] == 'shipped' || $aRow['status'] == 'evaluated') && !empty($aRow['notResponded']) && $aRow['notResponded'] > 0) {
                $informMail = '<a class="btn btn-warning btn-xs" href="/admin/email-participants/index/sid/' . base64_encode($aRow['shipment_id']) . '" title="Remind participants who have not responded"><span><i class="icon-bullhorn"></i> ' . Pt_Commons_TranslateUtility::htmlTranslate('Remind') . '</span></a>';
            }
            $testkitbtn = '';
            if ((!empty($aRow['shipment_id']) && $dtsSchemeType == 'vietnam' && $aRow['scheme_type'] == 'dts') && $aRow['status'] != 'finalized') {
                $testkitbtn .= '<a class="btn btn-primary btn-xs" href="/admin/shipment/shipment-test-kits/sid/' . base64_encode(trim($aRow['shipment_id'])) . '"><span><i class="icon-medkit"></i> Testkit Map</span></a>';
            }

            // Feedback form state. The shipment flag and the form are configured on two
            // different screens, so say plainly which of the two is missing — the admin
            // otherwise only finds out at finalization, weeks later.
            $feedbackBtn = '';
            if (
                Application_Service_FeedBack::isFeedbackEnabledGlobally()
                && !$isCancelled
                && Application_Service_FeedBack::currentAdminCanBuildForms()
            ) {
                $feedbackUrl = '/admin/feedback-responses/feedback-form/id/' . base64_encode($aRow['shipment_id']);
                $feedbackQuestions = Application_Service_FeedBack::questionCountFor($aRow['shipment_id']);
                $collectsFeedback = (($aRow['collect_feedback'] ?? 'no') == 'yes');

                if ($collectsFeedback && $feedbackQuestions == 0) {
                    $feedbackBtn = '<a class="btn btn-warning btn-xs" href="' . $feedbackUrl . '" title="'
                        . $this->translator->_('This shipment collects participant feedback but has no feedback form yet. It cannot be finalized until you create one.')
                        . '"><span><i class="icon-warning-sign"></i> ' . $this->translator->_('Set Up Feedback Form') . '</span></a>';
                } elseif ($collectsFeedback) {
                    $feedbackBtn = '<a class="btn btn-default btn-xs" href="' . $feedbackUrl . '" title="'
                        . $this->translator->_('Feedback form is configured for this shipment') . '"><span><i class="icon-comments"></i> '
                        . $this->translator->_('Feedback') . '</span></a>';
                } elseif ($feedbackQuestions > 0) {
                    // The other half of the mismatch: a form nobody will ever be shown.
                    $feedbackBtn = '<a class="btn btn-warning btn-xs" href="' . $feedbackUrl . '" title="'
                        . $this->translator->_('A feedback form exists for this shipment but Collect Feedback is switched off, so participants will never see it.')
                        . '"><span><i class="icon-warning-sign"></i> ' . $this->translator->_('Feedback Off') . '</span></a>';
                }
            }

            if ($isCancelled) {
                // Cancelled shipments are permanently locked — no actions at all.
                $cancelledOn = Pt_Commons_DateUtility::humanReadableDateFormat($aRow['cancelled_at'], true);
                $reasonAttr = htmlspecialchars((string) ($aRow['cancellation_reason'] ?? ''), ENT_QUOTES);
                $row[] = '<span class="label label-danger" title="' . $reasonAttr . '"><i class="icon-ban-circle"></i> '
                    . Pt_Commons_TranslateUtility::htmlTranslate('Cancelled') . '</span><br><small class="text-muted">' . $cancelledOn . '</small>';
            } else {
                $cancel = '';
                if ($aRow['status'] != 'finalized') {
                    // Layered encoding: json_encode for the JS-string context, then
                    // htmlspecialchars for the surrounding HTML attribute.
                    $jsId = htmlspecialchars(json_encode(base64_encode($aRow['shipment_id'])), ENT_QUOTES);
                    $jsCode = htmlspecialchars(json_encode((string) $aRow['shipment_code']), ENT_QUOTES);
                    $cancel = '<a class="btn btn-danger btn-xs" href="javascript:void(0);" onclick="cancelShipment(' . $jsId . ', ' . $jsCode . ')"><span><i class="icon-ban-circle"></i> ' . Pt_Commons_TranslateUtility::htmlTranslate('Cancel') . '</span></a>';
                }
                // Grouped by purpose, one line per group:
                //   record    - edit or copy the shipment itself
                //   setup     - configure what participants get (enrollment, feedback
                //               form, test kits)
                //   output    - send mail or download a file
                //   danger    - the destructive action, on its own line
                // The setup and output lines may hold three buttons, so they wrap
                // rather than widen the Action column.
                $actionLines = [
                    'record' => [$edit, $clone],
                    'setup' => [$enrolled, $manageEnroll, $feedbackBtn, $testkitbtn],
                    'output' => [$announcementMail, $informMail, $downloadAllTBForms],
                    'danger' => [$cancel],
                ];
                $wrappingLines = ['setup', 'output'];
                $actions = '';
                foreach ($actionLines as $group => $line) {
                    $line = array_filter($line);
                    if (empty($line)) {
                        continue;
                    }
                    $class = in_array($group, $wrappingLines, true) ? 'row-action-line is-wrapping' : 'row-action-line';
                    $actions .= '<div class="' . $class . '">' . implode('', $line) . '</div>';
                }
                $row[] = '<div class="row-action-lines">' . $actions . '</div>';
            }
            $output['aaData'][] = $row;
        }

        echo json_encode($output);
    }

    public function mandatoryFieldsCheck($params, $mandatoryFields)
    {

        $errors = [];
        if (!empty($params['isPtTestNotPerformed']) && $params['isPtTestNotPerformed'] === 'yes') {
            return $errors;
        }

        // let us only keep the mandatory params
        $mandatoryParams = array_intersect_key($params, array_flip($mandatoryFields));
        foreach ($mandatoryParams as $param => $val) {
            if (empty(trim($val))) {
                $errors[] = $param;
            }
        }

        return $errors;
    }

    public function updateEidResults($params)
    {
        $alertMsg = new Zend_Session_Namespace('alertSpace');
        if (!$this->mapMatchesShipment($params)) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }
        if (!$this->isShipmentEditable($params['shipmentId'], $params['participantId'])
            && !self::isAdminEdit($params)
            && !$this->isWithinLateSubmissionGrace($params['shipmentId'], $params['participantId'])) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }

        $notTestedProblem = self::notTestedReasonProblem($params);
        if ($notTestedProblem !== null) {
            $alertMsg->message = $this->translator->_($notTestedProblem);
            return false;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        $adminAuthNameSpace = new Zend_Session_Namespace('administrators');
        $mandatoryFields = ['receiptDate', 'testDate'];

        $db->beginTransaction();
        try {

            $mandatoryCheckErrors = $this->mandatoryFieldsCheck($params, $mandatoryFields);
            if (!empty($mandatoryCheckErrors)) {
                // $userAgent = $_SERVER['HTTP_USER_AGENT'];
                // $commonService = new Application_Service_Common();

                // $ipAddress = $commonService->getIPAddress();
                // $operatingSystem = $commonService->getOperatingSystem($userAgent);
                // $browser = $commonService->getBrowser($userAgent);
                //throw new Exception('Missed mandatory fields - ' . implode(",", $mandatoryCheckErrors));
                throw new Exception(Zend_Registry::get('translate')->_('Missed mandatory fields on the form'));
            }

            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            if (isset($params['sampleRehydrationDate']) && trim($params['sampleRehydrationDate']) != '') {
                $params['sampleRehydrationDate'] = Pt_Commons_DateUtility::isoDateFormat($params['sampleRehydrationDate']);
            } else {
                $params['sampleRehydrationDate'] = '';
            }
            if (isset($params['extractionAssayExpiryDate']) && trim($params['extractionAssayExpiryDate']) != '') {
                $params['extractionAssayExpiryDate'] = Pt_Commons_DateUtility::isoDateFormat($params['extractionAssayExpiryDate']);
            } else {
                $params['extractionAssayExpiryDate'] = '';
            }
            if (isset($params['detectionAssayExpiryDate']) && trim($params['detectionAssayExpiryDate']) != '') {
                $params['detectionAssayExpiryDate'] = Pt_Commons_DateUtility::isoDateFormat($params['detectionAssayExpiryDate']);
            } else {
                $params['detectionAssayExpiryDate'] = '';
            }
            if (!isset($params['modeOfReceipt']) || trim($params['modeOfReceipt']) == '') {
                $params['modeOfReceipt'] = null;
            }

            $extractionAssayOther = trim((string) ($params['extractionAssayOther'] ?? ''));
            if ($extractionAssayOther !== '') {
                $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
                // Exact (case-insensitive by collation) match only; never rename a shared assay.
                $ifExist = $dbAdapter->fetchRow($dbAdapter->select()->from(['rea' => 'r_eid_extraction_assay'])->where('name = ?', $extractionAssayOther));
                if ($ifExist) {
                    if (($ifExist['status'] ?? '') !== 'active') {
                        $dbAdapter->update('r_eid_extraction_assay', ['status' => 'active'], ['id = ?' => $ifExist['id']]);
                    }
                    $lastInsertAssayId = $ifExist['id'];
                } else {
                    $dbAdapter->insert(
                        'r_eid_extraction_assay',
                        [
                            'name' => $extractionAssayOther,
                            'status' => 'active',
                        ]
                    );
                    $lastInsertAssayId = $dbAdapter->lastInsertId();
                }
                $params['extractionAssay'] = $lastInsertAssayId;
            }
            $attributes = [
                'sample_rehydration_date' => $params['sampleRehydrationDate'],
                'extraction_assay' => $params['extractionAssay'],
                'detection_assay' => $params['detectionAssay'],
                'extraction_assay_expiry_date' => $params['extractionAssayExpiryDate'],
                'detection_assay_expiry_date' => $params['detectionAssayExpiryDate'],
                'extraction_assay_lot_no' => $params['extractionAssayLotNo'],
                'detection_assay_lot_no' => $params['detectionAssayLotNo'],
                'uploaded_file' => $params['uploadedFilePath'],
            ];

            $attributes = json_encode($attributes);

            $responseStatus = self::responseStatusForSubmission($params);

            // Hold a "started before the deadline, saved after it" response as
            // 'late_submitted' pending admin approval; see lateSubmissionCapture().
            $lateCapture = self::lateSubmissionCapture($params, $responseStatus);
            $responseStatus = $lateCapture['responseStatus'];

            $data = array_merge($lateCapture['columns'], [
                'shipment_receipt_date' => Pt_Commons_DateUtility::isoDateFormat($params['receiptDate']),
                'shipment_test_date' => Pt_Commons_DateUtility::isoDateFormat($params['testDate']),
                //"shipment_test_report_date" => new Zend_Db_Expr('now()'),
                'attributes' => $attributes,
                'supervisor_approval' => $params['supervisorApproval'],
                'participant_supervisor' => $params['participantSupervisor'],
                'user_comment' => $params['userComments'],
                'mode_id' => $params['modeOfReceipt'],
                'response_status' => $responseStatus,
            ]);

            if (!empty($authNameSpace->dm_id)) {
                $data['updated_by_user'] = $authNameSpace->dm_id ?? null;
                $data['updated_on_user'] = new Zend_Db_Expr('now()');
            } elseif (!empty($adminAuthNameSpace->admin_id)) {
                $data['updated_by_admin'] = $adminAuthNameSpace->admin_id ?? null;
                $data['updated_on_admin'] = new Zend_Db_Expr('now()');
            }

            if (isset($params['testReceiptDate']) && trim($params['testReceiptDate']) != '') {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::isoDateFormat($params['testReceiptDate'], true);
            } else {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::getCurrentDateTime();
            }

            $data['is_pt_test_not_performed'] = null;
            $data['pt_not_tested_reason'] = null;
            $data['shipment_test_date'] = Pt_Commons_DateUtility::isoDateFormat($params['testDate']);
            $data['pt_test_not_performed_comments'] = null;
            $data['pt_support_comments'] = null;

            if (!empty($params['isPtTestNotPerformed']) && $params['isPtTestNotPerformed'] === 'yes') {
                $data['is_pt_test_not_performed'] = 'yes';
                $data['shipment_test_date'] = null;
                $data['pt_not_tested_reason'] = $params['ptNotTestedReason'];
                $data['pt_test_not_performed_comments'] = $params['ptNotTestedComments'];
                $data['pt_support_comments'] = $params['ptSupportComments'];
            }

            if (isset($authNameSpace->qc_access) && $authNameSpace->qc_access == 'yes') {
                $data['qc_done'] = $params['qcDone'];
                if (isset($data['qc_done']) && trim($data['qc_done']) == 'yes') {
                    $data['qc_date'] = Pt_Commons_DateUtility::isoDateFormat($params['qcDate']);
                    $data['qc_done_by'] = trim($params['qcDoneBy']);
                    $data['qc_created_on'] = new Zend_Db_Expr('now()');
                } else {
                    $data['qc_date'] = null;
                    $data['qc_done_by'] = null;
                    $data['qc_created_on'] = null;
                }
            }

            if (isset($params['labDirectorName']) && $params['labDirectorName'] != '') {
                $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
                /* Shipment Participant table updation */
                $dbAdapter->update(
                    'shipment_participant_map',
                    [
                        'lab_director_name' => $params['labDirectorName'],
                        'lab_director_email' => $params['labDirectorEmail'],
                        'contact_person_name' => $params['contactPersonName'],
                        'contact_person_email' => $params['contactPersonEmail'],
                        'contact_person_telephone' => $params['contactPersonTelephone'],
                    ],
                    ['map_id = ?' => (int) $params['smid']]
                );
                /* Participant table updation */
                $dbAdapter->update(
                    'participant',
                    [
                        'lab_director_name' => $params['labDirectorName'],
                        'lab_director_email' => $params['labDirectorEmail'],
                        'contact_person_name' => $params['contactPersonName'],
                        'contact_person_email' => $params['contactPersonEmail'],
                        'contact_person_telephone' => $params['contactPersonTelephone'],
                    ],
                    ['participant_id = ?' => (int) $params['participantId']]
                );
            }
            $shipmentParticipantDb->updateShipment($data, $params['smid'], $params['hdLastDate']);

            $eidResponseDb = new Application_Model_DbTable_ResponseEid();
            $eidResponseDb->updateResults($params);

            $this->saveAdminData($params);

            $db->commit();
            $this->logResponseSave('EID', $params);
            if (self::isAdminEdit($params)) {
                $alertMsg->message = Zend_Registry::get('translate')->_('Updated Successfully');
            } elseif (isset($params['confirmForm']) && trim($params['confirmForm']) == 'yes') {
                if ($responseStatus === 'late_submitted') {
                    $alertMsg->message = Zend_Registry::get('translate')->_('Your result was received after the due date and time and has been recorded as a late submission. It is not evaluated unless your PT provider accepts it.');
                } else {
                    $alertMsg->message = Zend_Registry::get('translate')->_('Thank you for submitting your result. We have received it and the PT Results will be published on or after the due date');
                }
            } else {
                $alertMsg->message = '';
            }
        } catch (Exception $e) {
            // If any of the queries failed and threw an exception,
            // we want to roll back the whole transaction, reversing
            // changes made in the transaction, even those that succeeded.
            // Thus all changes are committed together, or none are.
            $db->rollBack();
            $alertMsg->message = Zend_Registry::get('translate')->_('Sorry we could not record your result. Please try again or contact the PT administrator');
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    public function updateRecencyResults($params)
    {
        $alertMsg = new Zend_Session_Namespace('alertSpace');
        if (!$this->mapMatchesShipment($params)) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }
        if (!$this->isShipmentEditable($params['shipmentId'], $params['participantId'])
            && !self::isAdminEdit($params)
            && !$this->isWithinLateSubmissionGrace($params['shipmentId'], $params['participantId'])) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }

        $notTestedProblem = self::notTestedReasonProblem($params);
        if ($notTestedProblem !== null) {
            $alertMsg->message = $this->translator->_($notTestedProblem);
            return false;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        $adminAuthNameSpace = new Zend_Session_Namespace('administrators');

        $mandatoryFields = ['receiptDate', 'testDate', 'sampleRehydrationDate'];

        $db->beginTransaction();
        try {

            $mandatoryCheckErrors = $this->mandatoryFieldsCheck($params, $mandatoryFields);
            if (!empty($mandatoryCheckErrors)) {
                // //throw new Exception('Missed mandatory fields - ' . implode(",", $mandatoryCheckErrors));

                throw new Exception(Zend_Registry::get('translate')->_('Missed mandatory fields on the form'));
            }

            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            $authNameSpace = new Zend_Session_Namespace('datamanagers');
            if (isset($params['sampleRehydrationDate']) && trim($params['sampleRehydrationDate']) != '') {
                $params['sampleRehydrationDate'] = Pt_Commons_DateUtility::isoDateFormat($params['sampleRehydrationDate']);
            } else {
                $params['sampleRehydrationDate'] = '';
            }
            if (isset($params['recencyAssayExpiryDate']) && trim($params['recencyAssayExpiryDate']) != '') {
                $params['recencyAssayExpiryDate'] = Pt_Commons_DateUtility::isoDateFormat($params['recencyAssayExpiryDate']);
            } else {
                $params['recencyAssayExpiryDate'] = '';
            }

            if (!isset($params['modeOfReceipt']) || trim($params['modeOfReceipt']) == '') {
                $params['modeOfReceipt'] = null;
            }
            $attributes = [
                'sample_rehydration_date' => $params['sampleRehydrationDate'],
                'recency_assay' => $params['recencyAssay'],
                'recency_assay_expiry_date' => $params['recencyAssayExpiryDate'],
                'recency_assay_lot_no' => $params['recencyAssayLotNo'],
                'uploaded_file' => $params['uploadedFilePath'],
            ];

            $attributes = json_encode($attributes);
            $responseStatus = self::responseStatusForSubmission($params);

            // Hold a "started before the deadline, saved after it" response as
            // 'late_submitted' pending admin approval; see lateSubmissionCapture().
            $lateCapture = self::lateSubmissionCapture($params, $responseStatus);
            $responseStatus = $lateCapture['responseStatus'];

            $data = array_merge($lateCapture['columns'], [
                'shipment_receipt_date' => Pt_Commons_DateUtility::isoDateFormat($params['receiptDate']),
                'shipment_test_date' => Pt_Commons_DateUtility::isoDateFormat($params['testDate']),
                //"shipment_test_report_date" => new Zend_Db_Expr('now()'),
                'attributes' => $attributes,
                'supervisor_approval' => $params['supervisorApproval'],
                'participant_supervisor' => $params['participantSupervisor'],
                'user_comment' => $params['userComments'],
                'mode_id' => $params['modeOfReceipt'],
                'response_status' => $responseStatus,
            ]);

            if (!empty($authNameSpace->dm_id)) {
                $data['updated_by_user'] = $authNameSpace->dm_id ?? null;
                $data['updated_on_user'] = new Zend_Db_Expr('now()');
            } elseif (!empty($adminAuthNameSpace->admin_id)) {
                $data['updated_by_admin'] = $adminAuthNameSpace->admin_id ?? null;
                $data['updated_on_admin'] = new Zend_Db_Expr('now()');
            }

            if (isset($params['testReceiptDate']) && trim($params['testReceiptDate']) != '') {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::isoDateFormat($params['testReceiptDate'], true);
            } else {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::getCurrentDateTime();
            }

            $data['is_pt_test_not_performed'] = null;
            $data['pt_not_tested_reason'] = null;
            $data['shipment_test_date'] = Pt_Commons_DateUtility::isoDateFormat($params['testDate']);
            $data['pt_test_not_performed_comments'] = null;
            $data['pt_support_comments'] = null;

            if (!empty($params['isPtTestNotPerformed']) && $params['isPtTestNotPerformed'] === 'yes') {
                $data['is_pt_test_not_performed'] = 'yes';
                $data['shipment_test_date'] = null;
                $data['pt_not_tested_reason'] = $params['ptNotTestedReason'];
                $data['pt_test_not_performed_comments'] = $params['ptNotTestedComments'];
                $data['pt_support_comments'] = $params['ptSupportComments'];
            }

            if (isset($authNameSpace->qc_access) && $authNameSpace->qc_access == 'yes') {
                $data['qc_done'] = $params['qcDone'];
                if (isset($data['qc_done']) && trim($data['qc_done']) == 'yes') {
                    $data['qc_date'] = Pt_Commons_DateUtility::isoDateFormat($params['qcDate']);
                    $data['qc_done_by'] = trim($params['qcDoneBy']);
                    $data['qc_created_on'] = new Zend_Db_Expr('now()');
                } else {
                    $data['qc_date'] = null;
                    $data['qc_done_by'] = null;
                    $data['qc_created_on'] = null;
                }
            }
            $shipmentParticipantDb->updateShipment($data, $params['smid'], $params['hdLastDate']);

            $recencyResponseDb = new Application_Model_DbTable_ResponseRecency();
            $recencyResponseDb->updateResults($params);
            $db->commit();
            $this->logResponseSave('Recency', $params);
            if (self::isAdminEdit($params)) {
                $alertMsg->message = Zend_Registry::get('translate')->_('Updated Successfully');
            } elseif (isset($params['confirmForm']) && trim($params['confirmForm']) == 'yes') {
                if ($responseStatus === 'late_submitted') {
                    $alertMsg->message = Zend_Registry::get('translate')->_('Your result was received after the due date and time and has been recorded as a late submission. It is not evaluated unless your PT provider accepts it.');
                } else {
                    $alertMsg->message = Zend_Registry::get('translate')->_('Thank you for submitting your result. We have received it and the PT Results will be published on or after the due date');
                }
            } else {
                $alertMsg->message = '';
            }
        } catch (Exception $e) {
            // If any of the queries failed and threw an exception,
            // we want to roll back the whole transaction, reversing
            // changes made in the transaction, even those that succeeded.
            // Thus all changes are committed together, or none are.
            $db->rollBack();
            $alertMsg->message = Zend_Registry::get('translate')->_('Sorry we could not record your result. Please try again or contact the PT administrator');
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    public function updateDtsResults($params)
    {
        $alertMsg = new Zend_Session_Namespace('alertSpace');
        if (!$this->mapMatchesShipment($params)) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }
        if (!$this->isShipmentEditable($params['shipmentId'], $params['participantId'])
            && !self::isAdminEdit($params)
            && !$this->isWithinLateSubmissionGrace($params['shipmentId'], $params['participantId'])) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }

        $notTestedProblem = self::notTestedReasonProblem($params);
        if ($notTestedProblem !== null) {
            $alertMsg->message = $this->translator->_($notTestedProblem);
            return false;
        }
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        $adminAuthNameSpace = new Zend_Session_Namespace('administrators');

        $mandatoryFields = ['receiptDate', 'testDate', 'sampleRehydrationDate', 'algorithm'];
        $db->beginTransaction();
        try {
            if (self::isAdminEdit($params)) {
                $this->updateAdminEvaluateEditShipments($params);
            }

            $mandatoryCheckErrors = $this->mandatoryFieldsCheck($params, $mandatoryFields);
            if (!empty($mandatoryCheckErrors)) {
                throw new Exception(Zend_Registry::get('translate')->_('Missed mandatory fields on the form'));
            }

            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            $attributes['sample_rehydration_date'] = Pt_Commons_DateUtility::isoDateFormat($params['sampleRehydrationDate'] ?? '');
            $attributes['algorithm'] = $params['algorithm'];
            if (isset($params['conditionOfPTSamples']) && !empty($params['conditionOfPTSamples'])) {
                $attributes['condition_pt_samples'] = (isset($params['conditionOfPTSamples']) && !empty($params['conditionOfPTSamples'])) ? $params['conditionOfPTSamples'] : '';
                //$attributes["refridgerator"] = (isset($params['refridgerator']) && !empty($params['refridgerator'])) ? $params['refridgerator'] : '';
                $attributes['room_temperature'] = (isset($params['roomTemperature']) && !empty($params['roomTemperature'])) ? $params['roomTemperature'] : '';
                $attributes['stop_watch'] = (isset($params['stopWatch']) && !empty($params['stopWatch'])) ? $params['stopWatch'] : '';
            }
            $attributes['dts_test_panel_type'] = $params['dtsTestPanelType'] ?? null;
            $attributes = json_encode($attributes);
            $responseStatus = self::responseStatusForSubmission($params);

            // Hold a "started before the deadline, saved after it" response as
            // 'late_submitted' pending admin approval; see lateSubmissionCapture().
            $lateCapture = self::lateSubmissionCapture($params, $responseStatus);
            $responseStatus = $lateCapture['responseStatus'];

            $data = array_merge($lateCapture['columns'], [
                'shipment_receipt_date' => Pt_Commons_DateUtility::isoDateFormat($params['receiptDate']),
                'shipment_test_date' => Pt_Commons_DateUtility::isoDateFormat($params['testDate']),
                'attributes' => $attributes,
                'supervisor_approval' => $params['supervisorApproval'],
                'participant_supervisor' => $params['participantSupervisor'],
                'user_comment' => $params['userComments'],
                'mode_id' => $params['modeOfReceipt'] ?? null,
                'response_status' => $responseStatus,
            ]);

            if (!empty($authNameSpace->dm_id)) {
                $data['updated_by_user'] = $authNameSpace->dm_id ?? null;
                $data['updated_on_user'] = new Zend_Db_Expr('now()');
            } elseif (!empty($adminAuthNameSpace->admin_id)) {
                $data['updated_by_admin'] = $adminAuthNameSpace->admin_id ?? null;
                $data['updated_on_admin'] = new Zend_Db_Expr('now()');
            }

            $testResponseDate = $params['testResponseDate'] ?? $params['testReceiptDate'] ?? null;
            if (isset($testResponseDate) && !empty($testResponseDate)) {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::isoDateFormat($testResponseDate, true);
            } else {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::getCurrentDateTime();
            }

            if (isset($authNameSpace->qc_access) && $authNameSpace->qc_access == 'yes') {
                $data['qc_done'] = $params['qcDone'];
                if (isset($data['qc_done']) && trim($data['qc_done']) == 'yes') {
                    $data['qc_date'] = Pt_Commons_DateUtility::isoDateFormat($params['qcDate']);
                    $data['qc_done_by'] = trim($params['qcDoneBy']);
                    $data['qc_created_on'] = new Zend_Db_Expr('now()');
                } else {
                    $data['qc_date'] = null;
                    $data['qc_done_by'] = null;
                    $data['qc_created_on'] = null;
                }
            }

            $data['is_pt_test_not_performed'] = null;
            $data['pt_not_tested_reason'] = null;
            $data['pt_test_not_performed_comments'] = null;
            $data['pt_support_comments'] = null;
            $data['shipment_test_date'] = Pt_Commons_DateUtility::isoDateFormat($params['testDate']);

            if (!empty($params['isPtTestNotPerformed']) && $params['isPtTestNotPerformed'] === 'yes') {
                $data['is_pt_test_not_performed'] = 'yes';
                $data['shipment_test_date'] = null;
                $data['pt_not_tested_reason'] = $params['ptNotTestedReason'] ?? null;
                $data['pt_test_not_performed_comments'] = $params['ptNotTestedComments'] ?? null;
                $data['pt_support_comments'] = $params['ptSupportComments'] ?? null;
            }

            if (isset($params['customField1']) && !empty(trim($params['customField1']))) {
                $data['custom_field_1'] = trim($params['customField1']);
            }

            if (isset($params['customField2']) && !empty(trim($params['customField2']))) {
                $data['custom_field_2'] = trim($params['customField2']);
            }

            $shipmentParticipantDb->updateShipment($data, $params['smid'], $params['hdLastDate']);
            $dtsResponseDb = new Application_Model_DbTable_ResponseDts();
            $dtsResponseDb->updateResults($params);
            $testkitDb = new Application_Model_DbTable_Testkitnames();
            foreach ($params['avilableTestKit'] as $kit) {
                $kitId = '';
                if ($testkitDb->getDtsTestkitDetails($kit)) {
                    $kitId = $kit;
                } else {
                    $randomStr = Application_Service_Common::generateRandomString(13);
                    $testkitId = 'tk' . $randomStr;
                    $tkId = $testkitDb->checkTestkitId($testkitId, 'dts');
                    $testkitDb->insert([
                        'TestKitName_ID' => $tkId,
                        'TestKit_Name' => $kit,
                        'scheme_type' => 'dts',
                        'Approval' => '0',
                        'pt_provider_validated' => '0',
                        'testkit_status' => 'pending',
                        'Created_On' => new Zend_Db_Expr('now()'),
                    ]);
                    $kitId = $tkId;
                }
                $db->insert('participant_testkit_map', [
                    'participant_id' => $params['participantId'],
                    'shipment_id' => $params['shipmentId'],
                    'testkit_id' => $kitId,
                ]);
            }

            $this->saveAdminData($params);

            $db->commit();
            $this->logResponseSave('DTS', $params);
            if (self::isAdminEdit($params)) {
                $alertMsg->message = Zend_Registry::get('translate')->_('Updated Successfully');
            } elseif (isset($params['confirmForm']) && trim($params['confirmForm']) == 'yes') {
                if ($responseStatus === 'late_submitted') {
                    $alertMsg->message = Zend_Registry::get('translate')->_('Your result was received after the due date and time and has been recorded as a late submission. It is not evaluated unless your PT provider accepts it.');
                } else {
                    $alertMsg->message = Zend_Registry::get('translate')->_('Thank you for submitting your result. We have received it and the PT Results will be published on or after the due date');
                }
            } else {
                $alertMsg->message = '';
            }
        } catch (Exception $e) {
            // If any of the queries failed and threw an exception,
            // we want to roll back the whole transaction, reversing
            // changes made in the transaction, even those that succeeded.
            // Thus all changes are committed together, or none are.
            $db->rollBack();
            $alertMsg->message = sprintf(Zend_Registry::get('translate')->_('Sorry we could not record your result. Please try again or contact the PT administrator. Reason: %s'), $e->getMessage());
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    public function updateCovid19Results($params)
    {
        $alertMsg = new Zend_Session_Namespace('alertSpace');
        if (!$this->mapMatchesShipment($params)) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }
        if (!$this->isShipmentEditable($params['shipmentId'], $params['participantId'])
            && !self::isAdminEdit($params)
            && !$this->isWithinLateSubmissionGrace($params['shipmentId'], $params['participantId'])) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }

        $notTestedProblem = self::notTestedReasonProblem($params);
        if ($notTestedProblem !== null) {
            $alertMsg->message = $this->translator->_($notTestedProblem);
            return false;
        }
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        $adminAuthNameSpace = new Zend_Session_Namespace('administrators');

        $db->beginTransaction();
        try {
            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            $authNameSpace = new Zend_Session_Namespace('datamanagers');
            $attributes['sample_rehydration_date'] = Pt_Commons_DateUtility::isoDateFormat($params['sampleRehydrationDate']);
            $attributes['algorithm'] = $params['algorithm'];
            $attributes = json_encode($attributes);
            $responseStatus = self::responseStatusForSubmission($params);

            // Hold a "started before the deadline, saved after it" response as
            // 'late_submitted' pending admin approval; see lateSubmissionCapture().
            $lateCapture = self::lateSubmissionCapture($params, $responseStatus);
            $responseStatus = $lateCapture['responseStatus'];

            $data = array_merge($lateCapture['columns'], [
                'shipment_receipt_date' => Pt_Commons_DateUtility::isoDateFormat($params['receiptDate']),
                'shipment_test_date' => Pt_Commons_DateUtility::isoDateFormat($params['testDate']),
                //"shipment_test_report_date" => new Zend_Db_Expr('now()'),
                'attributes' => $attributes,
                'supervisor_approval' => $params['supervisorApproval'],
                'participant_supervisor' => $params['participantSupervisor'],
                'user_comment' => $params['userComments'],
                'mode_id' => $params['modeOfReceipt'],
                'number_of_tests' => $params['numberOfParticipantTest'],
                'specimen_volume' => $params['specimenVolume'],
                'response_status' => $responseStatus,
            ]);

            if (!empty($authNameSpace->dm_id)) {
                $data['updated_by_user'] = $authNameSpace->dm_id ?? null;
                $data['updated_on_user'] = new Zend_Db_Expr('now()');
            } elseif (!empty($adminAuthNameSpace->admin_id)) {
                $data['updated_by_admin'] = $adminAuthNameSpace->admin_id ?? null;
                $data['updated_on_admin'] = new Zend_Db_Expr('now()');
            }

            if (isset($params['testReceiptDate']) && trim($params['testReceiptDate']) != '') {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::isoDateFormat($params['testReceiptDate'], true);
            } else {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::getCurrentDateTime();
            }

            if (isset($authNameSpace->qc_access) && $authNameSpace->qc_access == 'yes') {
                $data['qc_done'] = $params['qcDone'];
                if (isset($data['qc_done']) && trim($data['qc_done']) == 'yes') {
                    $data['qc_date'] = Pt_Commons_DateUtility::isoDateFormat($params['qcDate']);
                    $data['qc_done_by'] = trim($params['qcDoneBy']);
                    $data['qc_created_on'] = new Zend_Db_Expr('now()');
                } else {
                    $data['qc_date'] = null;
                    $data['qc_done_by'] = null;
                    $data['qc_created_on'] = null;
                }
            }

            $data['is_pt_test_not_performed'] = null;
            $data['pt_not_tested_reason'] = null;
            $data['shipment_test_date'] = Pt_Commons_DateUtility::isoDateFormat($params['testDate']);
            $data['pt_test_not_performed_comments'] = null;
            $data['pt_support_comments'] = null;
            if (!empty($params['isPtTestNotPerformed']) && $params['isPtTestNotPerformed'] === 'yes') {
                $data['is_pt_test_not_performed'] = 'yes';
                $data['shipment_test_date'] = null;
                $data['pt_not_tested_reason'] = $params['ptNotTestedReason'];
                $data['pt_test_not_performed_comments'] = $params['ptNotTestedComments'];
                $data['pt_support_comments'] = $params['ptSupportComments'];
            }

            if (isset($params['customField1']) && !empty(trim($params['customField1']))) {
                $data['custom_field_1'] = trim($params['customField1']);
            }

            if (isset($params['customField2']) && !empty(trim($params['customField2']))) {
                $data['custom_field_2'] = trim($params['customField2']);
            }
            $shipmentParticipantDb->updateShipment($data, $params['smid'], $params['hdLastDate']);
            /* Save Gene Type */
            $geneIdentifyTypesDb = new Application_Model_DbTable_Covid19IdentifiedGenes();
            $geneIdentifyTypesDb->saveCovid19IdentifiedGenesResults($params);

            $covid19ResponseDb = new Application_Model_DbTable_ResponseCovid19();
            $covid19ResponseDb->updateResults($params);
            $this->saveAdminData($params);
            $db->commit();
            $this->logResponseSave('COVID-19', $params);
            if (self::isAdminEdit($params)) {
                $alertMsg->message = Zend_Registry::get('translate')->_('Updated Successfully');
            } elseif (isset($params['confirmForm']) && trim($params['confirmForm']) == 'yes') {
                if ($responseStatus === 'late_submitted') {
                    $alertMsg->message = Zend_Registry::get('translate')->_('Your result was received after the due date and time and has been recorded as a late submission. It is not evaluated unless your PT provider accepts it.');
                } else {
                    $alertMsg->message = Zend_Registry::get('translate')->_('Thank you for submitting your result. We have received it and the PT Results will be published on or after the due date');
                }
            } else {
                $alertMsg->message = '';
            }
        } catch (Exception $e) {
            // If any of the queries failed and threw an exception,
            // we want to roll back the whole transaction, reversing
            // changes made in the transaction, even those that succeeded.
            // Thus all changes are committed together, or none are.
            $db->rollBack();
            $alertMsg->message = Zend_Registry::get('translate')->_('Sorry we could not record your result. Please try again or contact the PT administrator');
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    public function removeDtsResults($mapId)
    {
        $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        // tx-aware: only manage the transaction if the caller hasn't already
        // opened one. Zend_Db (PDO) cannot nest begin/commit, and callers like
        // ShipmentParticipantMap::saveShipmentByType() wrap several remove*Results
        // calls inside a single outer transaction.
        $ownTx = !$dbAdapter->getConnection()->inTransaction();
        if ($ownTx) {
            $dbAdapter->beginTransaction();
        }
        try {
            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            $data = [
                'shipment_receipt_date' => null,
                'shipment_test_date' => null,
                'attributes' => null,
                'shipment_test_report_date' => null,
                'supervisor_approval' => null,
                'participant_supervisor' => null,
                'user_comment' => null,
                'final_result' => null,
                'failure_reason' => null,
                'evaluation_comment' => null,
                'is_followup' => 'no',
                'is_excluded' => null,
                'is_pt_test_not_performed' => null,
                'pt_not_tested_reason' => null,
                'pt_test_not_performed_comments' => null,
                'pt_support_comments' => null,
                'updated_on_user' => null,
                'updated_by_user' => null,
                'qc_date' => null,
                'qc_done' => 'no',
                'qc_done_by' => null,
                'qc_created_on' => null,
                'mode_id' => null,
                'custom_field_1' => null,
                'custom_field_2' => null,
                'synced' => 'no',
                'synced_on' => null,
                'started_at' => null,
            ];
            $shipmentParticipantDb->removeShipmentMapDetails($data, $mapId);

            $dtsResponseDb = new Application_Model_DbTable_ResponseDts();
            $dtsResponseDb->removeShipmentResults($mapId);
            $this->auditResponseRemoval((int) $mapId, 'DTS');
            if ($ownTx) {
                $dbAdapter->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx) {
                $dbAdapter->rollBack();
            }
            Pt_Commons_LoggerUtility::logError('removeDtsResults rolled back: ' . $e->getMessage(), [
                'mapId' => $mapId,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 8000),
            ]);
            throw $e;
        }
    }

    public function removeCovid19Results($mapId)
    {
        $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $ownTx = !$dbAdapter->getConnection()->inTransaction();
        if ($ownTx) {
            $dbAdapter->beginTransaction();
        }
        try {
            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            $data = [
                'shipment_receipt_date' => null,
                'shipment_test_date' => null,
                'specimen_volume' => null,
                'attributes' => null,
                'shipment_test_report_date' => null,
                'supervisor_approval' => null,
                'participant_supervisor' => null,
                'user_comment' => null,
                'final_result' => null,
                'failure_reason' => null,
                'evaluation_comment' => null,
                'is_followup' => 'no',
                'is_excluded' => null,
                'is_pt_test_not_performed' => null,
                'pt_not_tested_reason' => null,
                'pt_test_not_performed_comments' => null,
                'pt_support_comments' => null,
                'updated_on_user' => null,
                'updated_by_user' => null,
                'qc_date' => null,
                'qc_done' => 'no',
                'qc_done_by' => null,
                'qc_created_on' => null,
                'mode_id' => null,
                'custom_field_1' => null,
                'custom_field_2' => null,
                'synced' => 'no',
                'synced_on' => null,
                'started_at' => null,
            ];
            $shipmentParticipantDb->removeShipmentMapDetails($data, $mapId);

            $geneTypeDb = new Application_Model_DbTable_Covid19IdentifiedGenes();
            $geneTypeDb->deleteCovid19IdentifiedGenesResults($mapId);

            $covid19ResponseDb = new Application_Model_DbTable_ResponseCovid19();
            $covid19ResponseDb->removeShipmentResults($mapId);
            $this->auditResponseRemoval((int) $mapId, 'COVID-19');
            if ($ownTx) {
                $dbAdapter->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx) {
                $dbAdapter->rollBack();
            }
            Pt_Commons_LoggerUtility::logError('removeCovid19Results rolled back: ' . $e->getMessage(), [
                'mapId' => $mapId,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 8000),
            ]);
            throw $e;
        }
    }

    public function removeTbResults($mapId)
    {
        $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $dbAdapter->beginTransaction();
        try {
            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            $data = [
                'shipment_receipt_date' => null,
                'shipment_test_date' => null,
                'specimen_volume' => null,
                'attributes' => null,
                'shipment_test_report_date' => null,
                'supervisor_approval' => null,
                'participant_supervisor' => null,
                'user_comment' => null,
                'final_result' => null,
                'failure_reason' => null,
                'evaluation_comment' => null,
                'is_followup' => 'no',
                'is_excluded' => null,
                'is_pt_test_not_performed' => null,
                'pt_not_tested_reason' => null,
                'pt_test_not_performed_comments' => null,
                'pt_support_comments' => null,
                'updated_on_user' => null,
                'updated_by_user' => null,
                'mode_id' => null,
                'custom_field_1' => null,
                'custom_field_2' => null,
                'synced' => 'no',
                'synced_on' => null,
                'started_at' => null,
            ];
            $shipmentParticipantDb->removeShipmentMapDetails($data, $mapId);

            $tbResponseDb = new Application_Model_DbTable_ResponseTb();
            $tbResponseDb->removeShipmentResults($mapId);
            $this->auditResponseRemoval((int) $mapId, 'TB');
            $dbAdapter->commit();
        } catch (Throwable $e) {
            $dbAdapter->rollBack();
            Pt_Commons_LoggerUtility::logError('removeTbResults rolled back: ' . $e->getMessage(), [
                'mapId' => $mapId,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 8000),
            ]);
            throw $e;
        }
    }

    public function removeGenericTestResults($mapId)
    {
        $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $dbAdapter->beginTransaction();
        try {
            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            $data = [
                'shipment_receipt_date' => null,
                'shipment_test_date' => null,
                'specimen_volume' => null,
                'attributes' => null,
                'shipment_test_report_date' => null,
                'supervisor_approval' => null,
                'participant_supervisor' => null,
                'user_comment' => null,
                'final_result' => null,
                'failure_reason' => null,
                'evaluation_comment' => null,
                'is_followup' => 'no',
                'is_excluded' => null,
                'is_pt_test_not_performed' => null,
                'pt_not_tested_reason' => null,
                'pt_test_not_performed_comments' => null,
                'pt_support_comments' => null,
                'updated_on_user' => null,
                'updated_by_user' => null,
                'mode_id' => null,
                'custom_field_1' => null,
                'custom_field_2' => null,
                'synced' => 'no',
                'synced_on' => null,
                'started_at' => null,
            ];
            $shipmentParticipantDb->removeShipmentMapDetails($data, $mapId);

            $genericTestResponseDb = new Application_Model_DbTable_ResponseGenericTest();
            $genericTestResponseDb->removeShipmentResults($mapId);
            $this->auditResponseRemoval((int) $mapId, 'Generic Test');
            $dbAdapter->commit();
        } catch (Throwable $e) {
            $dbAdapter->rollBack();
            Pt_Commons_LoggerUtility::logError('removeGenericTestResults rolled back: ' . $e->getMessage(), [
                'mapId' => $mapId,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 8000),
            ]);
            throw $e;
        }
    }

    public function removeDtsEidResults($mapId)
    {
        $this->removeQcSchemeResults((int) $mapId, new Application_Model_DbTable_ResponseEid(), 'removeDtsEidResults', 'EID');
    }

    /** Clears the participant's response and QC details, then deletes the scheme's result rows. */
    private function removeQcSchemeResults(int $mapId, Zend_Db_Table_Abstract $responseDb, string $label, string $scheme): void
    {
        $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $ownTx = !$dbAdapter->getConnection()->inTransaction();
        if ($ownTx) {
            $dbAdapter->beginTransaction();
        }
        try {
            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            $data = [
                'shipment_receipt_date' => null,
                'shipment_test_date' => null,
                'attributes' => null,
                'shipment_test_report_date' => null,
                'supervisor_approval' => null,
                'participant_supervisor' => null,
                'user_comment' => null,
                'final_result' => null,
                'failure_reason' => null,
                'is_followup' => 'no',
                'evaluation_comment' => null,
                'is_excluded' => null,
                'is_pt_test_not_performed' => null,
                'pt_not_tested_reason' => null,
                'pt_test_not_performed_comments' => null,
                'pt_support_comments' => null,
                'updated_on_user' => null,
                'updated_by_user' => null,
                'qc_date' => null,
                'qc_done' => 'no',
                'qc_done_by' => null,
                'qc_created_on' => null,
                'mode_id' => null,
                'custom_field_1' => null,
                'custom_field_2' => null,
                'synced' => 'no',
                'synced_on' => null,
                'started_at' => null,
            ];
            $shipmentParticipantDb->removeShipmentMapDetails($data, $mapId);

            $responseDb->delete(['shipment_map_id = ?' => $mapId]);
            $this->auditResponseRemoval($mapId, $scheme);
            if ($ownTx) {
                $dbAdapter->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx) {
                $dbAdapter->rollBack();
            }
            Pt_Commons_LoggerUtility::logError($label . ' rolled back: ' . $e->getMessage(), [
                'mapId' => $mapId,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 8000),
            ]);
            throw $e;
        }
    }
    public function removeRecencyResults($mapId)
    {
        $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $ownTx = !$dbAdapter->getConnection()->inTransaction();
        if ($ownTx) {
            $dbAdapter->beginTransaction();
        }
        try {
            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            $data = [
                'shipment_receipt_date' => null,
                'shipment_test_date' => null,
                'attributes' => null,
                'shipment_test_report_date' => null,
                'supervisor_approval' => null,
                'participant_supervisor' => null,
                'user_comment' => null,
                'final_result' => null,
                'failure_reason' => null,
                'is_followup' => 'no',
                'evaluation_comment' => null,
                'is_excluded' => null,
                'is_pt_test_not_performed' => null,
                'pt_not_tested_reason' => null,
                'pt_test_not_performed_comments' => null,
                'pt_support_comments' => null,
                'updated_on_user' => null,
                'updated_by_user' => null,
                'qc_date' => null,
                'qc_done' => 'no',
                'qc_done_by' => null,
                'qc_created_on' => null,
                'mode_id' => null,
                'custom_field_1' => null,
                'custom_field_2' => null,
                'synced' => 'no',
                'synced_on' => null,
                'started_at' => null,
            ];
            $shipmentParticipantDb->removeShipmentMapDetails($data, $mapId);

            $responseDb = new Application_Model_DbTable_ResponseRecency();
            $responseDb->delete(['shipment_map_id = ?' => $mapId]);
            $this->auditResponseRemoval((int) $mapId, 'Recency');
            if ($ownTx) {
                $dbAdapter->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx) {
                $dbAdapter->rollBack();
            }
            Pt_Commons_LoggerUtility::logError('removeRecencyResults rolled back: ' . $e->getMessage(), [
                'mapId' => $mapId,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 8000),
            ]);
            throw $e;
        }
    }

    public function removeDtsVlResults($mapId)
    {
        $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $ownTx = !$dbAdapter->getConnection()->inTransaction();
        if ($ownTx) {
            $dbAdapter->beginTransaction();
        }
        try {
            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            $data = [
                'shipment_receipt_date' => null,
                'shipment_test_date' => null,
                'attributes' => null,
                'shipment_test_report_date' => null,
                'supervisor_approval' => null,
                'participant_supervisor' => null,
                'user_comment' => null,
                'final_result' => null,
                'failure_reason' => null,
                'evaluation_comment' => null,
                'is_followup' => 'no',
                'is_excluded' => null,
                'is_pt_test_not_performed' => null,
                'pt_not_tested_reason' => null,
                'pt_test_not_performed_comments' => null,
                'pt_support_comments' => null,
                'updated_on_user' => null,
                'updated_by_user' => null,
                'qc_date' => null,
                'qc_done' => 'no',
                'qc_done_by' => null,
                'qc_created_on' => null,
                'mode_id' => null,
                'custom_field_1' => null,
                'custom_field_2' => null,
                'synced' => 'no',
                'synced_on' => null,
                'started_at' => null,
            ];
            $shipmentParticipantDb->removeShipmentMapDetails($data, $mapId);

            $responseDb = new Application_Model_DbTable_ResponseVl();
            $responseDb->delete(['shipment_map_id = ?' => $mapId]);
            $this->auditResponseRemoval((int) $mapId, 'VL');
            if ($ownTx) {
                $dbAdapter->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx) {
                $dbAdapter->rollBack();
            }
            Pt_Commons_LoggerUtility::logError('removeDtsVlResults rolled back: ' . $e->getMessage(), [
                'mapId' => $mapId,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 8000),
            ]);
            throw $e;
        }
    }

    public function updateTbResults($params)
    {
        $alertMsg = new Zend_Session_Namespace('alertSpace');
        if (!$this->mapMatchesShipment($params)) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }
        if (!$this->isShipmentEditable($params['shipmentId'], $params['participantId'])
            && !self::isAdminEdit($params)
            && !$this->isWithinLateSubmissionGrace($params['shipmentId'], $params['participantId'])) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }

        $notTestedProblem = self::notTestedReasonProblem($params, allowDraft: true);
        if ($notTestedProblem !== null) {
            $alertMsg->message = $this->translator->_($notTestedProblem);
            return false;
        }

        if (isset($params['isDraft']) && $params['isDraft'] === 'yes') {
            $responseStatus = 'draft';
        } elseif (($params['isPtTestNotPerformed'] ?? '') === 'yes') {
            // Declaring "could not test" is a finished submission. It must not fall through to
            // the required-field check, which would see the emptied sample rows and file it as a
            // half-written draft — i.e. as someone who never came back to us at all.
            $responseStatus = self::responseStatusForSubmission($params);
        } else {
            $responseStatus = $this->checkTBRequiredFieldsValidations($params);
        }

        // Hold a "started before the deadline, saved after it" submission as
        // 'late_submitted' pending admin approval (a draft is not a submission);
        // see lateSubmissionCapture().
        $lateColumns = [];
        if ($responseStatus !== 'draft') {
            $lateCapture = self::lateSubmissionCapture($params, $responseStatus);
            $responseStatus = $lateCapture['responseStatus'];
            $lateColumns = $lateCapture['columns'];
        } elseif (!self::isAdminEdit($params)) {
            // A participant's draft replaces the saved results, so an earlier approval
            // or decision does not carry over. Submitting the draft decides again.
            $lateColumns = ['late_submit_status' => 0];
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        $adminAuthNameSpace = new Zend_Session_Namespace('administrators');

        $db->beginTransaction();
        try {
            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            $attributes = [
                'assay_name' => (isset($params['assayName']) && !empty($params['assayName'])) ? $params['assayName'] : '',
                'other_assay_name' => (isset($params['otherAssayName']) && !empty($params['otherAssayName'])) ? $params['otherAssayName'] : '',
                'assay_lot_number' => (isset($params['assayLot']) && !empty($params['assayLot'])) ? $params['assayLot'] : '',
                'mtb_rif_kit_lot_no' => (isset($params['mtbRifKitLotNo']) && !empty($params['mtbRifKitLotNo'])) ? $params['mtbRifKitLotNo'] : '',
                'expiry_date' => (isset($params['expiryDate']) && !empty($params['expiryDate'])) ? Pt_Commons_DateUtility::isoDateFormat($params['expiryDate']) : '',
                'date_of_xpert_instrument_calibration' => (isset($params['geneXpertInstrument']) && !empty($params['geneXpertInstrument'])) ? $params['geneXpertInstrument'] : '',
                'attestation' => (isset($params['attestation']) && !empty($params['attestation'])) ? $params['attestation'] : '',
                'instrument_sn' => (isset($params['instrumentSn']) && !empty($params['instrumentSn'])) ? $params['instrumentSn'] : '',
            ];
            $attributes = json_encode($attributes);

            $data = array_merge($lateColumns, [
                'shipment_receipt_date' => (isset($params['receiptDate']) && !empty($params['receiptDate'])) ? Pt_Commons_DateUtility::isoDateFormat($params['receiptDate']) : '',
                'shipment_test_date' => (isset($params['shipmentTestDate']) && !empty($params['shipmentTestDate'])) ? Pt_Commons_DateUtility::isoDateFormat($params['shipmentTestDate']) : '',
                'attributes' => $attributes,
                'shipment_test_report_date' => Pt_Commons_DateUtility::getCurrentDateTime(),
                'supervisor_approval' => $params['supervisorApproval'],
                'participant_supervisor' => $params['participantSupervisor'],
                'user_comment' => $params['userComments'],
                'mode_id' => (isset($params['modeOfReceipt']) && !empty($params['modeOfReceipt'])) ? $params['modeOfReceipt'] : '',
                'response_status' => $responseStatus,
            ]);

            if (!empty($authNameSpace->dm_id)) {
                $data['updated_by_user'] = $authNameSpace->dm_id ?? null;
                $data['updated_on_user'] = new Zend_Db_Expr('now()');
            } elseif (!empty($adminAuthNameSpace->admin_id)) {
                $data['updated_by_admin'] = $adminAuthNameSpace->admin_id ?? null;
                $data['updated_on_admin'] = new Zend_Db_Expr('now()');
            }

            $data['is_pt_test_not_performed'] = null;
            $data['pt_not_tested_reason'] = null;
            $data['shipment_test_date'] = Pt_Commons_DateUtility::isoDateFormat($params['testDate']);
            $data['pt_test_not_performed_comments'] = null;
            $data['pt_support_comments'] = null;
            if (!empty($params['isPtTestNotPerformed']) && $params['isPtTestNotPerformed'] === 'yes') {
                $data['is_pt_test_not_performed'] = 'yes';
                $data['shipment_test_date'] = null;
                $data['pt_not_tested_reason'] = $params['ptNotTestedReason'];
                $data['pt_test_not_performed_comments'] = $params['ptNotTestedComments'];
                $data['pt_support_comments'] = $params['ptSupportComments'];
            }

            if (isset($params['responseDate']) && trim($params['responseDate']) != '') {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::isoDateFormat($params['responseDate'], true);
            } else {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::getCurrentDateTime();
            }

            if ($responseStatus === 'draft') {
                $data['shipment_test_report_date'] = null;
            }

            $shipmentParticipantDb->updateShipment($data, $params['smid'], $params['hdLastDate']);

            // Update tb instruments
            if (isset($params['serialNo']) && sizeof($params['serialNo']) > 0) {
                $tbInstrumentDb = new Application_Model_DbTable_TBInstruments();
                foreach ($params['serialNo'] as $key => $tbInstrument) {
                    $instrumentData = [
                        'participant_id' => $params['participantId'],
                        'map_id' => $params['smid'],
                        'instrument_serial' => $params['serialNo'][$key],
                        'instrument_installed_on' => Pt_Commons_DateUtility::isoDateFormat($params['installedOn'][$key]),
                        'instrument_last_calibrated_on' => Pt_Commons_DateUtility::isoDateFormat($params['lastCalibrated'][$key]),
                    ];
                    if (isset($params['instrumentId'][$key]) && !empty($params['instrumentId'][$key])) {
                        $instrumentData['updated_by'] = $authNameSpace->dm_id ?? null;
                        $instrumentData['updated_on'] = new Zend_Db_Expr('now()');
                        $tbInstrumentDb->update($instrumentData, ['instrument_id = ?' => $params['instrumentId'][$key]]);
                    } else {
                        $instrumentData['created_by'] = $authNameSpace->dm_id ?? null;
                        $instrumentData['created_on'] = new Zend_Db_Expr('now()');
                        $tbInstrumentDb->insert($instrumentData);
                    }
                }
            }

            $tbResponseDb = new Application_Model_DbTable_ResponseTb();
            $tbResponseDb->updateResults($params);

            $this->saveAdminData($params);

            $db->commit();
            $this->logResponseSave('TB', $params);
            $alertMessage = '';
            if ($responseStatus === 'draft') {
                $alertMessage = Zend_Registry::get('translate')->_('Draft saved successfully. Please complete and submit your response before the due date. Only fully submitted responses are evaluated.');
            } elseif (self::isAdminEdit($params)) {
                $alertMessage = Zend_Registry::get('translate')->_('Updated Successfully');
            } elseif ($responseStatus === 'late_submitted') {
                $alertMessage = Zend_Registry::get('translate')->_('Your result was received after the due date and time and has been recorded as a late submission. It is not evaluated unless your PT provider accepts it.');
            } elseif (isset($params['confirmForm']) && trim($params['confirmForm']) == 'yes') {
                $alertMessage = Zend_Registry::get('translate')->_('Thank you for submitting your result. We have received it and the PT Results will be published on or after the due date');
            } else {
                $alertMessage = '';
            }
            $alertMsg->message = $alertMessage;
        } catch (Exception $e) {
            // If any of the queries failed and threw an exception,
            // we want to roll back the whole transaction, reversing
            // changes made in the transaction, even those that succeeded.
            // Thus all changes are committed together, or none are.
            $db->rollBack();
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    public function updateGenericTestResults($params)
    {
        $alertMsg = new Zend_Session_Namespace('alertSpace');
        if (!$this->mapMatchesShipment($params)) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }
        if (!$this->isShipmentEditable($params['shipmentId'], $params['participantId'])
            && !self::isAdminEdit($params)
            && !$this->isWithinLateSubmissionGrace($params['shipmentId'], $params['participantId'])) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }

        $notTestedProblem = self::notTestedReasonProblem($params);
        if ($notTestedProblem !== null) {
            $alertMsg->message = $this->translator->_($notTestedProblem);
            return false;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        $adminAuthNameSpace = new Zend_Session_Namespace('administrators');

        $db->beginTransaction();
        try {
            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            // "Other" kit: store the kit ID (reports resolve kit_name by ID), reusing an existing
            // kit of the same name, and map it to this scheme so it shows up in the dropdown.
            $otherKitName = trim((string) ($params['kitNameOther'] ?? ''));
            if (($params['kitName'] ?? '') === 'other' && $otherKitName !== '') {
                $testKitDb = new Application_Model_DbTable_Testkitnames();
                $schemeType = (string) ($params['customTestName'] ?? '');
                $existingKit = $testKitDb->fetchRow($testKitDb->select()->where('TestKit_Name = ?', $otherKitName));
                if ($existingKit) {
                    $params['kitName'] = $existingKit['TestKitName_ID'];
                    if ($schemeType !== '') {
                        $db->query(
                            'INSERT IGNORE INTO scheme_testkit_map (scheme_type, testkit_id) VALUES (?, ?)',
                            [$schemeType, $params['kitName']]
                        );
                    }
                } else {
                    $params['kitName'] = $testKitDb->addTestkitInParticipant('', $otherKitName, $schemeType);
                }
            }

            $attributes = [
                'analyst_name' => (isset($params['analystName']) && !empty($params['analystName'])) ? $params['analystName'] : '',
                'kit_name' => $params['kitName'] ?? null,
                'kit_lot_number' => (isset($params['kitLot']) && !empty($params['kitLot'])) ? $params['kitLot'] : '',
                'kit_expiry_date' => (isset($params['expiryDate']) && !empty($params['expiryDate'])) ? Pt_Commons_DateUtility::isoDateFormat($params['expiryDate']) : '',
            ];

            $attributes = json_encode($attributes);
            $responseStatus = self::responseStatusForSubmission($params);

            // Hold a "started before the deadline, saved after it" response as
            // 'late_submitted' pending admin approval; see lateSubmissionCapture().
            $lateCapture = self::lateSubmissionCapture($params, $responseStatus);
            $responseStatus = $lateCapture['responseStatus'];

            $data = array_merge($lateCapture['columns'], [
                'shipment_receipt_date' => (isset($params['receiptDate']) && !empty($params['receiptDate'])) ? Pt_Commons_DateUtility::isoDateFormat($params['receiptDate']) : '',
                'shipment_test_date' => (isset($params['testDate']) && !empty($params['testDate'])) ? Pt_Commons_DateUtility::isoDateFormat($params['testDate']) : '',
                'attributes' => $attributes,
                'supervisor_approval' => $params['supervisorApproval'],
                'participant_supervisor' => $params['participantSupervisor'],
                'user_comment' => $params['userComments'],
                'response_status' => $responseStatus,
                'is_pt_test_not_performed' => null,
                'pt_not_tested_reason' => null,
                'pt_test_not_performed_comments' => null,
            ]);

            if (!empty($params['isPtTestNotPerformed']) && $params['isPtTestNotPerformed'] === 'yes') {
                $data['is_pt_test_not_performed'] = 'yes';
                $data['shipment_test_date'] = null;
                $data['pt_not_tested_reason'] = $params['ptNotTestedReason'] ?? null;
                $data['pt_test_not_performed_comments'] = $params['ptNotTestedComments'] ?? null;
            }

            if (!empty($authNameSpace->dm_id)) {
                $data['updated_by_user'] = $authNameSpace->dm_id ?? null;
                $data['updated_on_user'] = new Zend_Db_Expr('now()');
            } elseif (!empty($adminAuthNameSpace->admin_id)) {
                $data['updated_by_admin'] = $adminAuthNameSpace->admin_id ?? null;
                $data['updated_on_admin'] = new Zend_Db_Expr('now()');
            }

            $responseDate = $params['responseDate'] ?? $params['testReceiptDate'] ?? null;
            if (!empty($responseDate) && trim($responseDate) != '') {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::isoDateFormat($responseDate, true);
            } else {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::getCurrentDateTime();
            }
            if (isset($params['customField1']) && trim($params['customField1']) != '') {
                $data['custom_field_1'] = $params['customField1'];
            }

            if (isset($params['customField2']) && trim($params['customField2']) != '') {
                $data['custom_field_2'] = $params['customField2'];
            }
            $shipmentParticipantDb->updateShipment($data, $params['smid'], $params['hdLastDate']);
            $genericTestResponseDb = new Application_Model_DbTable_ResponseGenericTest();
            $genericTestResponseDb->updateResults($params);
            $this->saveAdminData($params);
            $db->commit();
            $this->logResponseSave('Generic Test', $params);
            if (self::isAdminEdit($params)) {
                $alertMsg->message = Zend_Registry::get('translate')->_('Updated Successfully');
            } elseif (isset($params['confirmForm']) && trim($params['confirmForm']) == 'yes') {
                if ($responseStatus === 'late_submitted') {
                    $alertMsg->message = Zend_Registry::get('translate')->_('Your result was received after the due date and time and has been recorded as a late submission. It is not evaluated unless your PT provider accepts it.');
                } else {
                    $alertMsg->message = Zend_Registry::get('translate')->_('Thank you for submitting your result. We have received it and the PT Results will be published on or after the due date');
                }
            } else {
                $alertMsg->message = '';
            }
        } catch (Exception $e) {
            // If any of the queries failed and threw an exception,
            // we want to roll back the whole transaction, reversing
            // changes made in the transaction, even those that succeeded.
            // Thus all changes are committed together, or none are.
            $db->rollBack();
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    public function updateVlResults($params)
    {
        $alertMsg = new Zend_Session_Namespace('alertSpace');
        if (!$this->mapMatchesShipment($params)) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }
        if (!$this->isShipmentEditable($params['shipmentId'], $params['participantId'])
            && !self::isAdminEdit($params)
            && !$this->isWithinLateSubmissionGrace($params['shipmentId'], $params['participantId'])) {
            $alertMsg->message = Zend_Registry::get('translate')->_('You are not allowed to update the response for this participant.');
            return false;
        }

        $notTestedProblem = self::notTestedReasonProblem($params);
        if ($notTestedProblem !== null) {
            $alertMsg->message = $this->translator->_($notTestedProblem);
            return false;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $adminAuthNameSpace = new Zend_Session_Namespace('administrators');
        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        $mandatoryFields = ['receiptDate', 'testDate', 'vlAssay'];

        $db->beginTransaction();
        try {

            $mandatoryCheckErrors = $this->mandatoryFieldsCheck($params, $mandatoryFields);

            // "Other" (id 6) requires the participant to name the platform; without this
            // the report prints a bare "Other" with nothing to identify what was actually used.
            // Skipped, like the checks above, when the PT test wasn't performed at all.
            if (
                empty($mandatoryCheckErrors)
                && (empty($params['isPtTestNotPerformed']) || $params['isPtTestNotPerformed'] !== 'yes')
                && (int) ($params['vlAssay'] ?? 0) === 6
                && trim((string) ($params['otherAssay'] ?? '')) === ''
            ) {
                $mandatoryCheckErrors[] = 'otherAssay';
            }

            if (!empty($mandatoryCheckErrors)) {

                // //throw new Exception('Missed mandatory fields - ' . implode(",", $mandatoryCheckErrors));

                throw new Exception(Zend_Registry::get('translate')->_('Missed mandatory fields on the form'));
            }
            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            if (isset($params['sampleRehydrationDate']) && trim($params['sampleRehydrationDate']) != '') {
                $params['sampleRehydrationDate'] = Pt_Commons_DateUtility::isoDateFormat($params['sampleRehydrationDate']);
            }
            if (isset($params['assayExpirationDate']) && trim($params['assayExpirationDate']) != '') {
                $params['assayExpirationDate'] = Pt_Commons_DateUtility::isoDateFormat($params['assayExpirationDate']);
            }

            $attributes = [
                'sample_rehydration_date' => (isset($params['sampleRehydrationDate']) && !empty($params['sampleRehydrationDate'])) ? $params['sampleRehydrationDate'] : '',
                'vl_assay' => (isset($params['vlAssay']) && !empty($params['vlAssay'])) ? (int) $params['vlAssay'] : '',
                'assay_lot_number' => (isset($params['assayLotNumber']) && !empty($params['assayLotNumber'])) ? $params['assayLotNumber'] : '',
                'assay_expiration_date' => (isset($params['assayExpirationDate']) && !empty($params['assayExpirationDate'])) ? $params['assayExpirationDate'] : '',
                'specimen_volume' => (isset($params['specimenVolume']) && !empty($params['specimenVolume'])) ? $params['specimenVolume'] : '',
                'date_of_xpert_instrument_calibration' => (isset($params['geneXpertInstrument']) && !empty($params['geneXpertInstrument'])) ? $params['geneXpertInstrument'] : '',
                'instrument_sn' => (isset($params['instrumentSn']) && !empty($params['instrumentSn'])) ? $params['instrumentSn'] : '',
                'uploaded_file' => (isset($params['uploadedFilePath']) && !empty($params['uploadedFilePath'])) ? $params['uploadedFilePath'] : '',
            ];

            if (isset($params['otherAssay']) && $params['otherAssay'] != '') {
                $attributes['other_assay'] = htmlentities($params['otherAssay']);
            }
            if (isset($params['extraction']) && $params['extraction'] != '' && $params['platformType'] == 'htp') {
                $attributes['extraction'] = $params['extraction'];
            } else {
                $attributes['extraction'] = null;
            }
            if (isset($params['amplification']) && $params['amplification'] != '' && $params['platformType'] == 'htp') {
                $attributes['amplification'] = $params['amplification'];
            } else {
                $attributes['amplification'] = null;
            }

            if (!isset($params['modeOfReceipt'])) {
                $params['modeOfReceipt'] = null;
            }
            $attributes = Zend_Json::encode($attributes);
            $responseStatus = self::responseStatusForSubmission($params);

            // Hold a "started before the deadline, saved after it" response as
            // 'late_submitted' pending admin approval; see lateSubmissionCapture().
            $lateCapture = self::lateSubmissionCapture($params, $responseStatus);
            $responseStatus = $lateCapture['responseStatus'];

            $data = array_merge($lateCapture['columns'], [
                'shipment_receipt_date' => Pt_Commons_DateUtility::isoDateFormat($params['receiptDate']),
                'shipment_test_date' => Pt_Commons_DateUtility::isoDateFormat($params['testDate']),
                'attributes' => $attributes,
                'supervisor_approval' => $params['supervisorApproval'],
                'participant_supervisor' => $params['participantSupervisor'],
                'user_comment' => $params['userComments'],
                'mode_id' => $params['modeOfReceipt'],
                'response_status' => $responseStatus,
            ]);
            if (!empty($authNameSpace->dm_id)) {
                $data['updated_by_user'] = $authNameSpace->dm_id ?? null;
                $data['updated_on_user'] = new Zend_Db_Expr('now()');
            } elseif (!empty($adminAuthNameSpace->admin_id)) {
                $data['updated_by_admin'] = $adminAuthNameSpace->admin_id ?? null;
                $data['updated_on_admin'] = new Zend_Db_Expr('now()');
            }

            // A late submission keeps its own status through an admin edit, and keeps the
            // response date shown on the form too.
            if (isset($params['testReceiptDate']) && trim($params['testReceiptDate']) != '' && $responseStatus !== 'nottested') {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::isoDateFormat($params['testReceiptDate'], true);
            } else {
                $data['shipment_test_report_date'] = Pt_Commons_DateUtility::getCurrentDateTime();
            }

            $data['is_pt_test_not_performed'] = null;
            $data['pt_not_tested_reason'] = null;
            $data['pt_test_not_performed_comments'] = null;
            $data['pt_support_comments'] = null;
            $data['shipment_test_date'] = Pt_Commons_DateUtility::isoDateFormat($params['testDate']);

            if (!empty($params['isPtTestNotPerformed']) && $params['isPtTestNotPerformed'] === 'yes') {
                $data['is_pt_test_not_performed'] = 'yes';
                $data['shipment_test_date'] = null;
                $data['pt_not_tested_reason'] = $params['ptNotTestedReason'] ?? null;
                $data['pt_test_not_performed_comments'] = $params['ptNotTestedComments'] ?? null;
                $data['pt_support_comments'] = $params['ptSupportComments'] ?? null;
            }

            if (isset($authNameSpace->qc_access) && $authNameSpace->qc_access == 'yes') {
                $data['qc_done'] = $params['qcDone'] ?? 'no';
                if (trim($data['qc_done']) == 'yes') {
                    $data['qc_date'] = Pt_Commons_DateUtility::isoDateFormat($params['qcDate']);
                    $data['qc_done_by'] = trim($params['qcDoneBy']);
                    $data['qc_created_on'] = new Zend_Db_Expr('now()');
                } else {
                    $data['qc_date'] = null;
                    $data['qc_done_by'] = null;
                    $data['qc_created_on'] = null;
                }
            }
            if (isset($params['labDirectorName']) && $params['labDirectorName'] != '') {
                $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
                /* Shipment Participant table updation */
                $dbAdapter->update(
                    'shipment_participant_map',
                    [
                        'lab_director_name' => $params['labDirectorName'],
                        'lab_director_email' => $params['labDirectorEmail'],
                        'contact_person_name' => $params['contactPersonName'],
                        'contact_person_email' => $params['contactPersonEmail'],
                        'contact_person_telephone' => $params['contactPersonTelephone'],
                    ],
                    ['map_id = ?' => (int) $params['smid']]
                );
                /* Participant table updation */
                $dbAdapter->update(
                    'participant',
                    [
                        'lab_director_name' => $params['labDirectorName'],
                        'lab_director_email' => $params['labDirectorEmail'],
                        'contact_person_name' => $params['contactPersonName'],
                        'contact_person_email' => $params['contactPersonEmail'],
                        'contact_person_telephone' => $params['contactPersonTelephone'],
                    ],
                    ['participant_id = ?' => (int) $params['participantId']]
                );
            }
            $shipmentParticipantDb->updateShipment($data, $params['smid'], $params['hdLastDate']);

            $vlResponseDb = new Application_Model_DbTable_ResponseVl();
            $vlResponseDb->updateResults($params);
            $this->saveAdminData($params);
            $db->commit();
            $this->logResponseSave('VL', $params);

            if (self::isAdminEdit($params)) {
                $alertMsg->message = Zend_Registry::get('translate')->_('Updated Successfully');
            } elseif (isset($params['confirmForm']) && trim($params['confirmForm']) == 'yes') {
                if ($responseStatus === 'late_submitted') {
                    $alertMsg->message = Zend_Registry::get('translate')->_('Your result was received after the due date and time and has been recorded as a late submission. It is not evaluated unless your PT provider accepts it.');
                } else {
                    $alertMsg->message = Zend_Registry::get('translate')->_('Thank you for submitting your result. We have received it and the PT Results will be published on or after the due date');
                }
            } else {
                $alertMsg->message = '';
            }
        } catch (Exception $e) {
            // If any of the queries failed and threw an exception,
            // we want to roll back the whole transaction, reversing
            // changes made in the transaction, even those that succeeded.
            // Thus all changes are committed together, or none are.
            $db->rollBack();
            $alertMsg->message = Zend_Registry::get('translate')->_('Sorry we could not record your result. Please try again or contact the PT administrator');
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    public function addShipment($params)
    {
        $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $dbAdapter->beginTransaction();
        try {
            $scheme = $params['schemeId'];
            $authNameSpace = new Zend_Session_Namespace('administrators');
            $db = new Application_Model_DbTable_Shipments();
            $distroService = new Application_Service_Distribution();
            $distro = $distroService->getDistribution($params['distribution']);
            // To get scheme config
            $dtsSchemeType = Pt_Commons_SchemeConfig::get('dts.dtsSchemeType') ?? 'updated-3-tests';

            $controlCount = 0;
            foreach ($params['control'] as $control) {
                if ($control == 1) {
                    $controlCount += 1;
                }
            }

            $shipmentAttributes = [];

            $shipmentAttributes['sampleType'] = $params['dtsSampleType'] ?? 'dried';

            $shipmentAttributes['noOfTestsInPanel'] = $params['noOfTestsInPanel'] ?? null;
            /* Method Of Evaluation for vl form */
            if (isset($params['methodOfEvaluation']) && !empty($params['methodOfEvaluation'])) {
                $shipmentAttributes['methodOfEvaluation'] = $params['methodOfEvaluation'];
            }

            $shipmentAttributes['screeningTest'] = $params['screeningTest'] ?? 'no';

            if ($shipmentAttributes['screeningTest'] == 'no') {
                $shipmentAttributes['dtsTestPanelType'] = $params['dtsTestPanelType'] ?? 'no';
            } else {
                $shipmentAttributes['dtsTestPanelType'] = null;
            }

            if (isset($params['enableSyphilis']) && !empty($params['enableSyphilis'])) {
                $shipmentAttributes['enableSyphilis'] = $params['enableSyphilis'];
            }
            if (isset($params['enableRtri']) && !empty($params['enableRtri'])) {
                $shipmentAttributes['enableRtri'] = $params['enableRtri'];
            }
            if (isset($params['panelName']) && !empty($params['panelName'])) {
                $shipmentAttributes['panelName'] = $params['panelName'];
            }
            if (isset($params['noOfTest']) && !empty($params['noOfTest'])) {
                $shipmentAttributes['noOfTest'] = $params['noOfTest'];
            }
            if (isset($params['captureAdditionalDetails']) && !empty($params['captureAdditionalDetails'])) {
                $shipmentAttributes['captureAdditionalDetails'] = $params['captureAdditionalDetails'];
            }
            if (isset($params['additionalDetailLabel']) && !empty($params['additionalDetailLabel'])) {
                $shipmentAttributes['additionalDetailLabel'] = $params['additionalDetailLabel'];
            }
            if (isset($params['scorePerSample']) && $params['scorePerSample'] != '') {
                $shipmentAttributes['score_per_sample'] = $params['scorePerSample'];
            }
            if (isset($params['formVersion']) && $params['formVersion'] != '') {
                $shipmentAttributes['form_version'] = $params['formVersion'];
            }
            if (isset($params['tbTest']) && $params['tbTest'] != '') {
                $shipmentAttributes['tb_test_type'] = $params['tbTest'];
            }
            if (isset($dtsSchemeType) && $dtsSchemeType != '' && $params['schemeId'] == 'dts') {
                $shipmentAttributes['dtsSchemeType'] = $dtsSchemeType;
            } elseif ($params['schemeId'] == 'dts') {
                $shipmentAttributes['dtsSchemeType'] = 'standard';
            }
            $shipmentAttributes['collect_qc_data'] = $params['collectQcData'] ?? null;
            $shipmentAttributes['reportVersion'] = $params['reportVersion'] ?? null;
            $shipmentAttributes['effectiveDate'] = $params['effectiveDate'] ?? null;
            $data = [
                'shipment_code' => $params['shipmentCode'],
                'allow_editing_response' => $params['allowEditingResponse'],
                'shipment_attributes' => empty($shipmentAttributes) ? null : json_encode($shipmentAttributes),
                'distribution_id' => $params['distribution'],
                'scheme_type' => $scheme,
                'shipment_date' => $distro['distribution_date'],
                'number_of_samples' => count($params['sampleName']) - $controlCount,
                'number_of_controls' => $controlCount,
                'issuing_authority' => $params['issuingAuthority'],
                'pt_co_ordinator_name' => $params['PtCoOrdinatorName'],
                'pt_co_ordinator_email' => $params['ptEmail'] ?? null,
                'pt_co_ordinator_phone' => $params['ptPhone'] ?? null,
                'collect_feedback' => $params['collectFeedBack'] ?? 'no',
                'response_deadline' => Pt_Commons_DateUtility::shipmentDeadlineValue($params['lastDate'], $params['lastTime'] ?? null),
                'auto_close_at_deadline' => (isset($params['autoCloseAtDeadline']) && $params['autoCloseAtDeadline'] === 'no') ? 'no' : 'yes',
                'created_on_admin' => new Zend_Db_Expr('now()'),
                'created_by_admin' => $authNameSpace->primary_email,
            ];
            $lastId = $db->insert($data);
            if ($lastId > 0) {
                Application_Model_DbTable_AuditLog::record('Added a new shipment - ' . $params['shipmentCode'], 'shipment', [
                    'entity' => ['type' => 'shipment', 'id' => (int) $lastId, 'label' => $params['shipmentCode']],
                    'facts' => [
                        'Scheme' => $scheme,
                        'PT Survey' => $distro['distribution_code'] ?? '',
                        'Samples' => $data['number_of_samples'],
                        'Controls' => $controlCount,
                        'Result Due Date & Time' => $data['response_deadline'],
                    ],
                ]);
            }

            $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
            $size = count($params['sampleName']);
            $mandatorySampleCount = $this->calculateMandatorySampleCount($params['mandatory'], $params['control']);
            $perSampleScore = $mandatorySampleCount > 0 ? floatval(100 / $mandatorySampleCount) : 1;

            if ($params['schemeId'] == 'eid') {
                for ($i = 0; $i < $size; $i++) {
                    $singleSampleScore = ($params['control'][$i] == 1 || $params['mandatory'][$i] != 1) ? 0 : $perSampleScore;
                    $dbAdapter->insert(
                        'reference_result_eid',
                        [
                            'shipment_id' => $lastId,
                            'sample_id' => ($i + 1),
                            'sample_label' => $params['sampleName'][$i],
                            'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i]),
                            'reference_result' => $params['possibleResults'][$i],
                            'reference_hiv_ct_od' => $params['hivCtOd'][$i],
                            'reference_ic_qs' => $params['icQs'][$i],
                            'control' => $params['control'][$i],
                            'mandatory' => $params['mandatory'][$i],
                            'sample_score' => $singleSampleScore,
                        ]
                    );
                }
            } elseif ($params['schemeId'] == 'vl') {
                for ($i = 0; $i < $size; $i++) {
                    $singleSampleScore = ($params['control'][$i] == 1 || $params['mandatory'][$i] != 1) ? 0 : $perSampleScore;
                    $dbAdapter->insert(
                        'reference_result_vl',
                        [
                            'shipment_id' => $lastId,
                            'sample_id' => ($i + 1),
                            'sample_label' => $params['sampleName'][$i],
                            'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i]),
                            //'reference_result' => $params['vlResult'][$i],
                            'control' => $params['control'][$i],
                            'mandatory' => $params['mandatory'][$i],
                            'sample_score' => $singleSampleScore, // 0 for control, 1 for normal sample
                        ]
                    );
                    if (isset($params['vlRef'][$i + 1]['assay'])) {
                        $assaySize = count($params['vlRef'][$i + 1]['assay']);
                        for ($e = 0; $e < $assaySize; $e++) {
                            if (trim($params['vlRef'][$i + 1]['assay'][$e]) != '' && trim($params['vlRef'][$i + 1]['value'][$e]) != '') {
                                $dbAdapter->insert(
                                    'reference_vl_methods',
                                    [
                                        'shipment_id' => $lastId,
                                        'sample_id' => ($i + 1),
                                        'assay' => $params['vlRef'][$i + 1]['assay'][$e],
                                        'value' => $params['vlRef'][$i + 1]['value'][$e],
                                    ]
                                );
                            }
                        }
                    }
                }
            } elseif ($params['schemeId'] == 'dts') {
                for ($i = 0; $i < $size; $i++) {
                    $refResulTDTSData = [
                        'shipment_id' => $lastId,
                        'sample_id' => ($i + 1),
                        'sample_label' => $params['sampleName'][$i],
                        'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i]),
                        'reference_result' => $params['possibleResults'][$i],
                        'control' => $params['control'][$i],
                        'syphilis_reference_result' => $params['possibleSyphilisResults'][$i] ?? null,
                        'dts_rtri_reference_result' => (isset($params['possibleRTRIResults'][$i]) && !empty($params['possibleRTRIResults'][$i])) ? $params['possibleRTRIResults'][$i] : null,
                        'mandatory' => $params['mandatory'][$i],
                        'is_sample_diluted' => $params['isSampleDiluted'][$i],
                        'sample_score' => ($params['control'][$i] == 1 ? 0 : 1),
                    ];
                    if (isset($params['possibleSyphilisResults'][$i]) && trim($params['possibleSyphilisResults'][$i]) != '') {
                        $refResulTDTSData['syphilis_reference_result'] = $params['possibleSyphilisResults'][$i];
                    }

                    $dbAdapter->insert('reference_result_dts', $refResulTDTSData);
                    // <------ Insert reference_dts_eia table
                    if (isset($params['eia'][$i + 1]['eia'])) {
                        $eiaSize = sizeof($params['eia'][$i + 1]['eia']);
                        for ($e = 0; $e < $eiaSize; $e++) {
                            if (isset($params['eia'][$i + 1]['eia'][$e]) && trim($params['eia'][$i + 1]['eia'][$e]) != '') {
                                $expDate = '';
                                if (trim($params['eia'][$i + 1]['expiry'][$e]) != '') {
                                    $expDate = Pt_Commons_DateUtility::isoDateFormat($params['eia'][$i + 1]['expiry'][$e]);
                                }
                                $testDate = '';
                                if (trim($params['eia'][$i + 1]['test'][$e]) != '') {
                                    $testDate = Pt_Commons_DateUtility::isoDateFormat($params['eia'][$i + 1]['test'][$e]);
                                }
                                $dbAdapter->insert(
                                    'reference_dts_eia',
                                    [
                                        'shipment_id' => $lastId,
                                        'sample_id' => ($i + 1),
                                        'eia' => $params['eia'][$i + 1]['eia'][$e],
                                        'lot' => $params['eia'][$i + 1]['lot'][$e],
                                        'test_date' => $testDate,
                                        'exp_date' => $expDate,
                                        'od' => $params['eia'][$i + 1]['od'][$e],
                                        'cutoff' => $params['eia'][$i + 1]['cutoff'][$e],
                                        'result' => $params['eia'][$i + 1]['result'][$e],
                                    ]
                                );
                            }
                        }
                    }
                    //------------->
                    // <------ Insert reference_dts_wb table
                    if (isset($params['wb'][$i + 1]['wb'])) {
                        $wbSize = sizeof($params['wb'][$i + 1]['wb']);
                        for ($e = 0; $e < $wbSize; $e++) {
                            if (isset($params['wb'][$i + 1]['wb'][$e]) && trim($params['wb'][$i + 1]['wb'][$e]) != '') {
                                $expDate = '';
                                if (trim($params['wb'][$i + 1]['expiry'][$e]) != '') {
                                    $expDate = Pt_Commons_DateUtility::isoDateFormat($params['wb'][$i + 1]['expiry'][$e]);
                                }
                                $testDate = '';
                                if (trim($params['wb'][$i + 1]['test'][$e]) != '') {
                                    $testDate = Pt_Commons_DateUtility::isoDateFormat($params['wb'][$i + 1]['test'][$e]);
                                }
                                $dbAdapter->insert(
                                    'reference_dts_wb',
                                    [
                                        'shipment_id' => $lastId,
                                        'sample_id' => ($i + 1),
                                        'wb' => $params['wb'][$i + 1]['wb'][$e],
                                        'lot' => $params['wb'][$i + 1]['lot'][$e],
                                        'test_date' => $testDate,
                                        'exp_date' => $expDate,
                                        '160' => $params['wb'][$i + 1]['160'][$e],
                                        '120' => $params['wb'][$i + 1]['120'][$e],
                                        '66' => $params['wb'][$i + 1]['66'][$e],
                                        '55' => $params['wb'][$i + 1]['55'][$e],
                                        '51' => $params['wb'][$i + 1]['51'][$e],
                                        '41' => $params['wb'][$i + 1]['41'][$e],
                                        '31' => $params['wb'][$i + 1]['31'][$e],
                                        '24' => $params['wb'][$i + 1]['24'][$e],
                                        '17' => $params['wb'][$i + 1]['17'][$e],
                                        'result' => $params['wb'][$i + 1]['result'][$e],
                                    ]
                                );
                            }
                        }
                    }
                    // ------------------>
                    // <------ Insert reference_dts_rapid_hiv table
                    if (isset($params['rhiv'][$i + 1]['kit'])) {
                        $eiaSize = sizeof($params['rhiv'][$i + 1]['kit']);
                        for ($e = 0; $e < $eiaSize; $e++) {
                            if (isset($params['rhiv'][$i + 1]['kit'][$e]) && trim($params['rhiv'][$i + 1]['kit'][$e]) != '') {
                                $expDate = '';
                                if (trim($params['rhiv'][$i + 1]['expiry'][$e]) != '') {
                                    $expDate = Pt_Commons_DateUtility::isoDateFormat($params['rhiv'][$i + 1]['expiry'][$e]);
                                }
                                $testDate = '';
                                if (trim($params['rhiv'][$i + 1]['test'][$e]) != '') {
                                    $testDate = Pt_Commons_DateUtility::isoDateFormat($params['rhiv'][$i + 1]['test'][$e]);
                                }

                                $dbAdapter->insert(
                                    'reference_dts_rapid_hiv',
                                    [
                                        'shipment_id' => $lastId,
                                        'sample_id' => ($i + 1),
                                        'testkit' => $params['rhiv'][$i + 1]['kit'][$e],
                                        'lot_no' => $params['rhiv'][$i + 1]['lot'][$e],
                                        'test_date' => $testDate,
                                        'expiry_date' => $expDate,
                                        'result' => $params['rhiv'][$i + 1]['result'][$e],
                                    ]
                                );
                            }
                        }
                    }
                    // ------------------>

                    // <------ Insert reference_dts_geenius table
                    if (isset($params['geenius'][$i + 1]['expiry'])) {
                        $geeniusSize = sizeof($params['geenius'][$i + 1]['expiry']);
                        for ($e = 0; $e < $geeniusSize; $e++) {
                            if (isset($params['geenius'][$i + 1]['expiry'][$e]) && trim($params['geenius'][$i + 1]['expiry'][$e]) != '') {
                                $expDate = '';
                                if (trim($params['geenius'][$i + 1]['expiry'][$e]) != '') {
                                    $expDate = Pt_Commons_DateUtility::isoDateFormat($params['geenius'][$i + 1]['expiry'][$e]);
                                }
                                $testDate = '';
                                if (trim($params['geenius'][$i + 1]['test'][$e]) != '') {
                                    $testDate = Pt_Commons_DateUtility::isoDateFormat($params['geenius'][$i + 1]['test'][$e]);
                                }
                                $dbAdapter->insert(
                                    'reference_dts_geenius',
                                    [
                                        'shipment_id' => $lastId,
                                        'sample_id' => ($i + 1),
                                        'test_date' => $testDate,
                                        'lot_no' => $params['geenius'][$i + 1]['lot'][$e],
                                        'expiry_date' => $expDate,
                                        'result' => $params['geenius'][$i + 1]['result'][$e],
                                    ]
                                );
                            }
                        }
                    }
                    // ------------------>
                }
            } elseif ($params['schemeId'] == 'tb') {
                foreach ($params['sampleName'] as $i => $value) {
                    $score = 0;
                    if (isset($params['scorePerSample']) && !empty($params['scorePerSample']) && $params['control'][$i] == 0 && $params['mandatory'][$i] == 1) {
                        $score = $params['scorePerSample'];
                    } else {
                        $score = ($params['mandatory'][$i] == 1) ? 20 : 0;
                    }
                    $dbAdapter->insert(
                        'reference_result_tb',
                        [
                            'shipment_id' => $lastId,
                            'sample_id' => ($i + 1),
                            'sample_label' => $params['sampleName'][$i],
                            'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i]),
                            'tb_isolate' => $params['tbIsolate'][$i],
                            'mtb_detected' => $params['mtbDetected'][$i],
                            'mtb_detected_ultra' => $params['mtbDetectedUltra'][$i],
                            'rif_resistance' => $params['rifResistance'][$i],
                            'rif_resistance_ultra' => $params['rifResistanceUltra'][$i],
                            'probe_d' => $params['probeD'][$i],
                            'probe_c' => $params['probeC'][$i],
                            'probe_e' => $params['probeE'][$i],
                            'probe_b' => $params['probeB'][$i],
                            'spc_xpert' => $params['spcXpert'][$i],
                            'spc_xpert_ultra' => $params['spcXpertUltra'][$i],
                            'probe_a' => $params['probeA'][$i],
                            'mtbrif_probe_a_mean_stability_ct' => $params['probeAMean'][$i],
                            'mtbultra_lowest_rpo_b_probe_mean_stability_ct' => $params['LowerstrpoBMean'][$i],
                            'is1081_is6110' => (isset($params['ISI'][$i]) && !empty($params['ISI'][$i])) ? $params['ISI'][$i] : null,
                            'rpo_b1' => (isset($params['rpoB1'][$i]) && !empty($params['rpoB1'][$i])) ? $params['rpoB1'][$i] : null,
                            'rpo_b2' => (isset($params['rpoB2'][$i]) && !empty($params['rpoB2'][$i])) ? $params['rpoB2'][$i] : null,
                            'rpo_b3' => (isset($params['rpoB3'][$i]) && !empty($params['rpoB3'][$i])) ? $params['rpoB3'][$i] : null,
                            'rpo_b4' => (isset($params['rpoB4'][$i]) && !empty($params['rpoB4'][$i])) ? $params['rpoB4'][$i] : null,
                            'control' => $params['control'][$i],
                            'mandatory' => $params['mandatory'][$i],
                            'sample_score' => $score,
                        ]
                    );
                }
            } elseif ($params['schemeId'] == 'recency') {
                for ($i = 0; $i < $size; $i++) {
                    $dbAdapter->insert(
                        'reference_result_recency',
                        [
                            'shipment_id' => $lastId,
                            'sample_id' => ($i + 1),
                            'sample_label' => $params['sampleName'][$i],
                            'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i]),
                            'reference_result' => $params['possibleResults'][$i],
                            'reference_control_line' => $params['controlLine'][$i],
                            'reference_diagnosis_line' => $params['verificationLine'][$i],
                            'reference_longterm_line' => $params['longtermLine'][$i],
                            'control' => $params['control'][$i],
                            'mandatory' => $params['mandatory'][$i],
                            'sample_score' => 1,
                        ]
                    );

                    // <------ Insert reference_recency_assay table
                    if (isset($params['assay'][$i + 1]['assay'])) {
                        $assaySize = sizeof($params['assay'][$i + 1]['assay']);
                        for ($e = 0; $e < $assaySize; $e++) {
                            if (isset($params['assay'][$i + 1]['assay'][$e]) && trim($params['assay'][$i + 1]['assay'][$e]) != '') {
                                $expDate = '';
                                if (trim($params['assay'][$i + 1]['expiry'][$e]) != '') {
                                    $expDate = Pt_Commons_DateUtility::isoDateFormat($params['assay'][$i + 1]['expiry'][$e]);
                                }

                                $dbAdapter->insert(
                                    'reference_recency_assay',
                                    [
                                        'shipment_id' => $lastId,
                                        'sample_id' => ($i + 1),
                                        'assay' => $params['assay'][$i + 1]['assay'][$e],
                                        'lot_no' => $params['assay'][$i + 1]['lot'][$e],
                                        'expiry_date' => $expDate,
                                        'result' => $params['assay'][$i + 1]['result'][$e],
                                    ]
                                );
                            }
                        }
                    }
                    // ------------------>
                }
            } elseif ($params['schemeId'] == 'covid19') {
                for ($i = 0; $i < $size; $i++) {
                    $dbAdapter->insert(
                        'reference_result_covid19',
                        [
                            'shipment_id' => $lastId,
                            'sample_id' => ($i + 1),
                            'sample_label' => $params['sampleName'][$i],
                            'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i]),
                            'reference_result' => $params['possibleResults'][$i],
                            'control' => $params['control'][$i],
                            'mandatory' => $params['mandatory'][$i],
                            'sample_score' => 1,
                        ]
                    );
                }

                // <------ Insert reference_dts_rapid_hiv table
                if (isset($params['rtype'][$i + 1]['type'])) {
                    $eiaSize = sizeof($params['rtype'][$i + 1]['type']);
                    for ($e = 0; $e < $eiaSize; $e++) {
                        if (isset($params['rtype'][$i + 1]['type'][$e]) && trim($params['rtype'][$i + 1]['type'][$e]) != '') {
                            $expDate = '';
                            if (trim($params['rtype'][$i + 1]['expiry'][$e]) != '') {
                                $expDate = Pt_Commons_DateUtility::isoDateFormat($params['rtype'][$i + 1]['expiry'][$e]);
                            }

                            $dbAdapter->insert(
                                'reference_covid19_test_type',
                                [
                                    'shipment_id' => $lastId,
                                    'sample_id' => ($i + 1),
                                    'test_type' => $params['rtype'][$i + 1]['type'][$e],
                                    'lot_no' => $params['rtype'][$i + 1]['lot'][$e],
                                    'expiry_date' => $expDate,
                                    'result' => $params['rtype'][$i + 1]['result'][$e],
                                ]
                            );
                        }
                    }
                }

                // ------------------>
            } elseif ($params['schemeId'] == 'generic-test' || $params['userConfig'] == 'yes') {

                for ($i = 0; $i < $size; $i++) {
                    $score = number_format((100 / $size), 2);
                    $dbAdapter->insert(
                        'reference_result_generic_test',
                        [
                            'shipment_id' => $lastId,
                            'sample_id' => ($i + 1),
                            'sample_label' => $params['sampleName'][$i],
                            'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i]),
                            'reference_result' => $params['finalResult'][$i],
                            'control' => $params['control'][$i],
                            'mandatory' => $params['mandatory'][$i],
                            'sample_score' => ($params['mandatory'][$i] == 1) ? $score : 0,
                        ]
                    );
                }
            }
            $distroService->updateDistributionStatus($params['distribution'], 'pending');
            $dbAdapter->commit();

            // Returned so the controller can send the admin straight on to a follow-up
            // step (e.g. building the feedback form for a feedback-enabled shipment).
            return (int) $lastId;
        } catch (Throwable $e) {
            $dbAdapter->rollBack();
            Pt_Commons_LoggerUtility::logError('addShipment rolled back: ' . $e->getMessage(), [
                'scheme' => $params['schemeId'] ?? null,
                'distribution' => $params['distribution'] ?? null,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 8000),
            ]);
            throw $e;
        }
    }

    public function getShipment($sid)
    {
        $db = new Application_Model_DbTable_Shipments();
        return $db->fetchRow($db->select()->where('shipment_id = ?', $sid));
    }

    public function shipItNow($params)
    {
        $db = new Application_Model_DbTable_ShipmentParticipantMap();
        return $db->shipItNow($params);
    }

    /**
     * True if the shipment's due date has passed. Enrollment closes then: a
     * participant added after the deadline could never respond in time.
     */
    public function isShipmentPastDeadline(int $shipmentId): bool
    {
        $shipment = $this->getShipment($shipmentId);

        return $shipment !== null
            && Pt_Commons_DateUtility::deadlinePassed($shipment['response_deadline'] ?? null);
    }

    /**
     * True if an admin may switch responses back on. Late is late: once the due date
     * has passed, responses reopen only by extending the due date. A shipment set not
     * to auto-close at the deadline takes late responses on purpose, so its switch
     * still works. $shipment needs response_deadline and auto_close_at_deadline.
     */
    public static function canReopenResponses($shipment): bool
    {
        return ($shipment['auto_close_at_deadline'] ?? 'yes') === 'no'
            || !Pt_Commons_DateUtility::deadlinePassed($shipment['response_deadline'] ?? null);
    }

    /** True if the shipment has been cancelled (permanently locked). */
    public function isShipmentCancelled($shipmentId)
    {
        if (empty($shipmentId)) {
            return false;
        }
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $cancelledAt = $db->fetchOne($db->select()->from('shipment', ['cancelled_at'])->where('shipment_id = ?', (int) $shipmentId));
        return !empty($cancelledAt);
    }

    /**
     * Cancel / expire a shipment. This is permanent: a cancelled shipment is
     * locked exactly like a finalized one (no admin actions, no participant
     * responses) and can never be un-cancelled. Only non-finalized, not-already
     * -cancelled shipments can be cancelled. The caller must type "CANCEL" to
     * confirm and supply a reason; both are validated server-side and audited.
     *
     * @return array{success:bool,message:string}
     */
    public function cancelShipment($shipmentId, $reason, $confirmToken)
    {
        $shipmentId = (int) $shipmentId;
        if ($shipmentId <= 0) {
            return ['success' => false, 'message' => 'Invalid shipment.'];
        }
        if (strtoupper(trim((string) $confirmToken)) !== 'CANCEL') {
            return ['success' => false, 'message' => 'Please type CANCEL to confirm.'];
        }
        $reason = trim((string) $reason);
        if ($reason === '') {
            return ['success' => false, 'message' => 'A reason for cancelling is required.'];
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $shipment = $db->fetchRow($db->select()->from('shipment')->where('shipment_id = ?', $shipmentId));
        if (empty($shipment)) {
            return ['success' => false, 'message' => 'Shipment not found.'];
        }
        if (!empty($shipment['cancelled_at'])) {
            return ['success' => false, 'message' => 'This shipment is already cancelled.'];
        }
        if (isset($shipment['status']) && $shipment['status'] == 'finalized') {
            return ['success' => false, 'message' => 'A finalized shipment cannot be cancelled.'];
        }

        $authNameSpace = new Zend_Session_Namespace('administrators');
        $db->beginTransaction();
        try {
            $db->update('shipment', [
                'cancelled_at'        => new Zend_Db_Expr('now()'),
                'cancelled_by'        => $authNameSpace->primary_email ?? null,
                'cancellation_reason' => $reason,
                'response_switch'     => 'off',
                'report_in_queue'     => 'no',
            ], $db->quoteInto('shipment_id = ?', $shipmentId));

            // No use keeping (possibly draft) reports for a cancelled shipment: drop
            // any queued generation and clear the per-participant report/download state.
            $db->delete('queue_report_generation', $db->quoteInto('shipment_id = ?', $shipmentId));
            $db->update('shipment_participant_map', [
                'report_generated'         => 'no',
                'report_download_metadata' => null,
            ], $db->quoteInto('shipment_id = ?', $shipmentId));

            // If this was the last active shipment under its PT Survey, mark the
            // survey cancelled too. The current shipment's cancelled_at was just set
            // above (same transaction), so it's already excluded by the NULL filter.
            $distributionId = (int) ($shipment['distribution_id'] ?? 0);
            if ($distributionId > 0) {
                $activeLeft = (int) $db->fetchOne(
                    $db->select()->from('shipment', new Zend_Db_Expr('COUNT(*)'))
                        ->where('distribution_id = ?', $distributionId)
                        ->where('cancelled_at IS NULL')
                );
                if ($activeLeft === 0) {
                    $db->update('distributions', ['status' => 'cancelled'], $db->quoteInto('distribution_id = ?', $distributionId));
                }
            }

            $responses = (int) $db->fetchOne(
                $db->select()
                    ->from('shipment_participant_map', new Zend_Db_Expr('COUNT(*)'))
                    ->where('shipment_id = ?', $shipmentId)
                    ->where(Application_Service_Evaluation::sqlResponseSubmitted(''))
            );
            Application_Model_DbTable_AuditLog::record(
                'Cancelled shipment - ' . $shipment['shipment_code'] . ' (reason: ' . $reason . ')',
                'shipment',
                [
                    'entity' => ['type' => 'shipment', 'id' => $shipmentId, 'label' => $shipment['shipment_code']],
                    'facts' => ['Status' => $shipment['status'] ?? '', 'Responses received' => $responses],
                    'important' => true,
                    'reason' => 'Cancelling locks the shipment for good and deletes its reports',
                ]
            );

            $db->commit();
        } catch (Exception $e) {
            $db->rollBack();
            error_log('cancelShipment failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Could not cancel the shipment. Please try again or contact the system admin.'];
        }

        // Delete the generated report files/zip from disk (post-commit; not
        // transactional). Failure here doesn't undo the cancellation.
        try {
            $reportsPath = DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'reports';
            $shipmentReportDir = $reportsPath . DIRECTORY_SEPARATOR . $shipment['shipment_code'];
            if (is_dir($shipmentReportDir)) {
                Pt_Commons_General::rmdirRecursive($shipmentReportDir);
            }
            $shipmentReportZip = $reportsPath . DIRECTORY_SEPARATOR . $shipment['shipment_code'] . '.zip';
            if (is_file($shipmentReportZip)) {
                unlink($shipmentReportZip);
            }
        } catch (Exception $e) {
            error_log('cancelShipment report cleanup failed for ' . $shipment['shipment_code'] . ': ' . $e->getMessage());
        }

        return ['success' => true, 'message' => 'Shipment ' . $shipment['shipment_code'] . ' has been cancelled.'];
    }

    /**
     * Shipments that already have participants enrolled — used on the ship-it page
     * to copy an existing shipment's participant set into another. Returns every
     * scheme (the view groups the current scheme on top); latest shipment first.
     * Excludes the shipment currently being enrolled.
     */
    public function getShipmentsWithParticipantsForCopy($excludeShipmentId = null)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()
            ->from(['s' => 'shipment'], ['shipment_id', 'shipment_code', 'shipment_date', 'scheme_type'])
            ->join(['sp' => 'shipment_participant_map'], 'sp.shipment_id = s.shipment_id', ['participantCount' => new Zend_Db_Expr('COUNT(DISTINCT sp.participant_id)')])
            ->joinLeft(['sl' => 'scheme_list'], 'sl.scheme_id = s.scheme_type', ['scheme_name'])
            ->where('s.cancelled_at IS NULL')
            ->group('s.shipment_id')
            ->having('participantCount > 0')
            ->order('s.shipment_date DESC');
        if (!empty($excludeShipmentId)) {
            $sql->where('s.shipment_id != ?', (int) $excludeShipmentId);
        }
        return $db->fetchAll($sql);
    }

    public function isShipmentEditable($shipmentId = null, $participantId = null)
    {
        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        if ($authNameSpace->view_only_access == 'yes') {
            return false;
        }

        $spMap = new Application_Model_DbTable_ShipmentParticipantMap();
        return $spMap->isShipmentEditable($shipmentId, $participantId);
    }

    public function checkParticipantAccess($participantId)
    {
        $participantDb = new Application_Model_DbTable_Participants();
        return $participantDb->checkParticipantAccess($participantId);
    }

    public function getShipmentForEdit($sid)
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $query = $db->select()->from(['s' => 'shipment'])
            ->join(['scheme' => 'scheme_list'], 'scheme.scheme_id=s.scheme_type', ['scheme_name', 'is_user_configured'])
            ->join(['d' => 'distributions'], 'd.distribution_id = s.distribution_id', ['distribution_code', 'distribution_date'])
            ->where('s.shipment_id = ?', $sid);
        // die($query);
        $shipment = $db->fetchRow($query);

        $eia = '';
        $wb = '';
        $rhiv = '';
        $geenius = '';
        $recencyAssay = '';

        $returnArray = [];

        if ($shipment['scheme_type'] == 'dts') {
            $reference = $db->fetchAll($db->select()->from(['s' => 'shipment'])
                ->join(['ref' => 'reference_result_dts'], 'ref.shipment_id=s.shipment_id')
                ->where('s.shipment_id = ?', $sid));
            $schemeService = new Application_Service_Schemes();
            $possibleResults = $schemeService->getPossibleResults('dts', 'admin');

            $eia = $db->fetchAll($db->select()->from('reference_dts_eia')->where('shipment_id = ?', $sid));
            $wb = $db->fetchAll($db->select()->from('reference_dts_wb')->where('shipment_id = ?', $sid));
            $rhiv = $db->fetchAll($db->select()->from('reference_dts_rapid_hiv')->where('shipment_id = ?', $sid));
            $geenius = $db->fetchAll($db->select()->from('reference_dts_geenius')->where('shipment_id = ?', $sid));
            $returnArray['eia'] = $eia;
            $returnArray['wb'] = $wb;
            $returnArray['rhiv'] = $rhiv;
            $returnArray['geenius'] = $geenius;
        } elseif ($shipment['scheme_type'] == 'eid') {
            $reference = $db->fetchAll($db->select()->from(['s' => 'shipment'])
                ->join(['ref' => 'reference_result_eid'], 'ref.shipment_id=s.shipment_id')
                ->where('s.shipment_id = ?', $sid));
            $schemeService = new Application_Service_Schemes();
            $possibleResults = $schemeService->getPossibleResults('eid');
        } elseif ($shipment['scheme_type'] == 'vl') {
            $reference = $db->fetchAll($db->select()->from(['s' => 'shipment'])
                ->join(['ref' => 'reference_result_vl'], 'ref.shipment_id=s.shipment_id')
                ->where('s.shipment_id = ?', $sid));
            $possibleResults = '';

            $returnArray['vlReferenceMethods'] = $db->fetchAll($db->select()->from('reference_vl_methods')->where('shipment_id = ?', $sid));
        } elseif ($shipment['scheme_type'] == 'tb') {
            $reference = $db->fetchAll($db->select()->from(['s' => 'shipment'])
                ->join(['ref' => 'reference_result_tb'], 'ref.shipment_id=s.shipment_id')
                ->where('s.shipment_id = ?', $sid));
            $reference = Pt_Commons_MiscUtility::sortBySampleLabelNatural($reference);
            $possibleResults = '';
        } elseif ($shipment['scheme_type'] == 'recency') {
            $recencyAssay = $db->fetchAll($db->select()->from('reference_recency_assay')->where('shipment_id = ?', $sid));
            $returnArray['recencyAssay'] = $recencyAssay;
            $reference = $db->fetchAll($db->select()->from(['s' => 'shipment'])
                ->join(['ref' => 'reference_result_recency'], 'ref.shipment_id=s.shipment_id')
                ->where('s.shipment_id = ?', $sid));
            $schemeService = new Application_Service_Schemes();
            $possibleResults = $schemeService->getPossibleResults('recency');
        } elseif ($shipment['scheme_type'] == 'covid19') {
            $reference = $db->fetchAll($db->select()->from(['s' => 'shipment'])
                ->join(['ref' => 'reference_result_covid19'], 'ref.shipment_id=s.shipment_id')
                ->where('s.shipment_id = ?', $sid));
            $schemeService = new Application_Service_Schemes();
            $possibleResults = $schemeService->getPossibleResults('covid19');
        } elseif ($shipment['scheme_type'] == 'generic-test' || $shipment['is_user_configured'] == 'yes') {
            $reference = $db->fetchAll($db->select()->from(['s' => 'shipment'])
                ->join(['ref' => 'reference_result_generic_test'], 'ref.shipment_id=s.shipment_id')
                ->where('s.shipment_id = ?', $sid));
            $possibleResults = '';
        } else {
            return false;
        }

        $returnArray['shipment'] = $shipment;
        $returnArray['reference'] = $reference;
        $returnArray['possibleResults'] = $possibleResults;

        return $returnArray;
    }

    /** shipment_attributes keys the shipment edit form sets or clears. */
    private const SHIPMENT_FORM_ATTRIBUTES = [
        'sampleType', 'noOfTestsInPanel', 'screeningTest', 'dtsTestPanelType', 'enableSyphilis',
        'dtsSchemeType', 'enableRtri', 'panelName', 'noOfTest', 'captureAdditionalDetails',
        'additionalDetailLabel', 'methodOfEvaluation', 'score_per_sample', 'form_version',
        'tb_test_type', 'collect_qc_data', 'reportVersion', 'effectiveDate',
    ];

    public function updateShipment($params)
    {
        $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $dbAdapter->beginTransaction();
        try {
            $shipmentRow = $dbAdapter->fetchRow($dbAdapter->select()->from(['s' => 'shipment'])->where('shipment_id = ?', $params['shipmentId']));
            $auditBefore = $this->shipmentAuditSnapshot($shipmentRow ?: []);
            // DTS edit mode can intentionally retain saved shipment settings or refresh specific ones from config.
            $dtsSchemeType = $params['dtsSchemeType'] ?? (Pt_Commons_SchemeConfig::get('dts.dtsSchemeType') ?? 'updated-3-tests');
            $scheme = $shipmentRow['scheme_type'];

            $size = count($params['sampleName']);

            $mandatorySampleCount = $this->calculateMandatorySampleCount($params['mandatory'], $params['control']);
            $perSampleScore = $mandatorySampleCount > 0 ? floatval(100 / $mandatorySampleCount) : 1;

            $controlCount = 0;
            foreach ($params['control'] as $control) {
                if ($control == 1) {
                    $controlCount += 1;
                }
            }

            //$size = $size - $controlCount;
            if ($scheme == 'eid') {
                $dbAdapter->delete('reference_result_eid', ['shipment_id = ?' => $params['shipmentId']]);
                for ($i = 0; $i < $size; $i++) {

                    $singleSampleScore = ($params['control'][$i] == 1 || $params['mandatory'][$i] != 1) ? 0 : $perSampleScore;
                    $dbAdapter->insert(
                        'reference_result_eid',
                        [
                            'shipment_id' => $params['shipmentId'],
                            'sample_id' => ($i + 1),
                            'sample_label' => $params['sampleName'][$i],
                            'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i]),
                            'reference_result' => $params['possibleResults'][$i],
                            'reference_hiv_ct_od' => $params['hivCtOd'][$i],
                            'reference_ic_qs' => $params['icQs'][$i],
                            'control' => $params['control'][$i],
                            'mandatory' => $params['mandatory'][$i],
                            'sample_score' => ($params['control'][$i] == 1 ? 0 : $singleSampleScore), // 0 for control, 1 for normal sample
                        ]
                    );
                }
            } elseif ($scheme == 'vl') {

                $dbAdapter->delete('reference_result_vl', ['shipment_id = ?' => $params['shipmentId']]);
                $dbAdapter->delete('reference_vl_methods', ['shipment_id = ?' => $params['shipmentId']]);
                for ($i = 0; $i < $size; $i++) {
                    $singleSampleScore = ($params['control'][$i] == 1 || $params['mandatory'][$i] != 1) ? 0 : $perSampleScore;
                    $dbAdapter->insert(
                        'reference_result_vl',
                        [
                            'shipment_id' => $params['shipmentId'],
                            'sample_id' => ($i + 1),
                            'sample_label' => $params['sampleName'][$i],
                            'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i]),
                            'reference_result' => $params['vlResult'][$i],
                            'control' => $params['control'][$i],
                            'mandatory' => $params['mandatory'][$i],
                            'sample_score' => ($params['control'][$i] == 1 ? 0 : $singleSampleScore), // 0 for control, 1 for normal sample
                        ]
                    );

                    if (isset($params['vlRef'][$i + 1]['assay'])) {
                        $assaySize = count($params['vlRef'][$i + 1]['assay']);
                        for ($e = 0; $e < $assaySize; $e++) {
                            if (trim($params['vlRef'][$i + 1]['assay'][$e]) != '' && trim($params['vlRef'][$i + 1]['value'][$e]) != '') {
                                $dbAdapter->insert(
                                    'reference_vl_methods',
                                    [
                                        'shipment_id' => $params['shipmentId'],
                                        'sample_id' => ($i + 1),
                                        'assay' => $params['vlRef'][$i + 1]['assay'][$e],
                                        'value' => $params['vlRef'][$i + 1]['value'][$e],
                                    ]
                                );
                            }
                        }
                    }
                }
            } elseif ($scheme == 'tb') {
                $dbAdapter->delete('reference_result_tb', ['shipment_id = ?' => $params['shipmentId']]);
                // for ($i = 1; $i <= $size; $i++) {
                foreach ($params['sampleName'] as $i => $value) {
                    $score = 0;
                    if (isset($params['scorePerSample']) && !empty($params['scorePerSample']) && $params['control'][$i] == 0 && $params['mandatory'][$i] == 1) {
                        $score = $params['scorePerSample'];
                    } else {
                        $score = (isset($params['mandatory'][$i]) && $params['mandatory'][$i] == 1) ? 20 : 0;
                    }

                    // Helper function to handle empty strings
                    $getValue = function ($value) {
                        return (isset($value) && $value !== '') ? $value : null;
                    };

                    $dbAdapter->insert(
                        'reference_result_tb',
                        [
                            'shipment_id' => $params['shipmentId'] ?? null,
                            'sample_id' => ($i),
                            'sample_label' => $getValue($params['sampleName'][$i] ?? null),
                            'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i] ?? null),
                            'tb_isolate' => $getValue($params['tbIsolate'][$i] ?? null),
                            'mtb_detected' => $getValue($params['mtbDetected'][$i] ?? null),
                            'mtb_detected_ultra' => $getValue($params['mtbDetectedUltra'][$i] ?? $params['mtbDetected'][$i] ?? null),
                            'rif_resistance' => $getValue($params['rifResistance'][$i] ?? null),
                            'rif_resistance_ultra' => $getValue($params['rifResistanceUltra'][$i] ?? $params['rifResistance'][$i] ?? null),
                            'probe_d' => $getValue($params['probeD'][$i] ?? null),
                            'probe_c' => $getValue($params['probeC'][$i] ?? null),
                            'probe_e' => $getValue($params['probeE'][$i] ?? null),
                            'probe_b' => $getValue($params['probeB'][$i] ?? null),
                            'spc_xpert' => $getValue($params['spcXpert'][$i] ?? null),
                            'spc_xpert_ultra' => $getValue($params['spcXpertUltra'][$i] ?? null),
                            'probe_a' => $getValue($params['probeA'][$i] ?? null),
                            'mtbrif_probe_a_mean_stability_ct' => $getValue($params['probeAMean'][$i] ?? null),
                            'mtbultra_lowest_rpo_b_probe_mean_stability_ct' => $getValue($params['LowerstrpoBMean'][$i] ?? null),
                            'is1081_is6110' => $getValue($params['ISI'][$i] ?? null),
                            'rpo_b1' => $getValue($params['rpoB1'][$i] ?? null),
                            'rpo_b2' => $getValue($params['rpoB2'][$i] ?? null),
                            'rpo_b3' => $getValue($params['rpoB3'][$i] ?? null),
                            'rpo_b4' => $getValue($params['rpoB4'][$i] ?? null),
                            'control' => isset($params['control'][$i]) ? $params['control'][$i] : 0,
                            'mandatory' => isset($params['mandatory'][$i]) ? $params['mandatory'][$i] : 0,
                            'sample_score' => $score,
                        ]
                    );
                }
            } elseif ($scheme == 'dts') {
                $dbAdapter->delete('reference_result_dts', ['shipment_id = ?' => $params['shipmentId']]);
                $dbAdapter->delete('reference_dts_eia', ['shipment_id = ?' => $params['shipmentId']]);
                $dbAdapter->delete('reference_dts_wb', ['shipment_id = ?' => $params['shipmentId']]);
                $dbAdapter->delete('reference_dts_rapid_hiv', ['shipment_id = ?' => $params['shipmentId']]);
                $dbAdapter->delete('reference_dts_geenius', ['shipment_id = ?' => $params['shipmentId']]);

                for ($i = 0; $i < $size; $i++) {
                    $refResulTDTSData = [
                        'shipment_id' => $params['shipmentId'],
                        'sample_id' => ($i + 1),
                        'sample_label' => $params['sampleName'][$i],
                        'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i]),
                        'reference_result' => $params['possibleResults'][$i],
                        'syphilis_reference_result' => (isset($params['possibleSyphilisResults'][$i]) && !empty($params['possibleSyphilisResults'][$i])) ? $params['possibleSyphilisResults'][$i] : null,
                        'dts_rtri_reference_result' => (isset($params['possibleRTRIResults'][$i]) && !empty($params['possibleRTRIResults'][$i])) ? $params['possibleRTRIResults'][$i] : null,
                        'control' => $params['control'][$i],
                        'mandatory' => $params['mandatory'][$i],
                        'is_sample_diluted' => $params['isSampleDiluted'][$i],
                        'sample_score' => ($params['control'][$i] == 1 ? 0 : 1),
                    ];
                    $dbAdapter->insert('reference_result_dts', $refResulTDTSData);
                    if (isset($params['eia'][$i + 1]['eia'])) {
                        $eiaSize = sizeof($params['eia'][$i + 1]['eia']);
                        for ($e = 0; $e < $eiaSize; $e++) {
                            if (isset($params['eia'][$i + 1]['eia'][$e]) && trim($params['eia'][$i + 1]['eia'][$e]) != '') {
                                $expDate = '';
                                if (trim($params['eia'][$i + 1]['expiry'][$e]) != '') {
                                    $expDate = Pt_Commons_DateUtility::isoDateFormat($params['eia'][$i + 1]['expiry'][$e]);
                                }
                                $testDate = '';
                                if (trim($params['eia'][$i + 1]['test'][$e]) != '') {
                                    $testDate = Pt_Commons_DateUtility::isoDateFormat($params['eia'][$i + 1]['test'][$e]);
                                }
                                $dbAdapter->insert(
                                    'reference_dts_eia',
                                    [
                                        'shipment_id' => $params['shipmentId'],
                                        'sample_id' => ($i + 1),
                                        'eia' => $params['eia'][$i + 1]['eia'][$e],
                                        'lot' => $params['eia'][$i + 1]['lot'][$e],
                                        'exp_date' => $expDate,
                                        'test_date' => $testDate,
                                        'od' => $params['eia'][$i + 1]['od'][$e],
                                        'cutoff' => $params['eia'][$i + 1]['cutoff'][$e],
                                        'result' => $params['eia'][$i + 1]['result'][$e],
                                    ]
                                );
                            }
                        }
                    }

                    // <------ Insert reference_dts_wb table
                    if (isset($params['wb'][$i + 1]['wb'])) {
                        $wbSize = sizeof($params['wb'][$i + 1]['wb']);
                        for ($e = 0; $e < $wbSize; $e++) {
                            if (isset($params['wb'][$i + 1]['wb'][$e]) && trim($params['wb'][$i + 1]['wb'][$e]) != '') {
                                $expDate = '';
                                if (trim($params['wb'][$i + 1]['expiry'][$e]) != '') {
                                    $expDate = Pt_Commons_DateUtility::isoDateFormat($params['wb'][$i + 1]['expiry'][$e]);
                                }
                                $testDate = '';
                                if (trim($params['wb'][$i + 1]['test'][$e]) != '') {
                                    $testDate = Pt_Commons_DateUtility::isoDateFormat($params['wb'][$i + 1]['test'][$e]);
                                }
                                $dbAdapter->insert(
                                    'reference_dts_wb',
                                    [
                                        'shipment_id' => $params['shipmentId'],
                                        'sample_id' => ($i + 1),
                                        'wb' => $params['wb'][$i + 1]['wb'][$e],
                                        'test_date' => $testDate,
                                        'lot' => $params['wb'][$i + 1]['lot'][$e],
                                        'exp_date' => $expDate,
                                        '160' => $params['wb'][$i + 1]['160'][$e],
                                        '120' => $params['wb'][$i + 1]['120'][$e],
                                        '66' => $params['wb'][$i + 1]['66'][$e],
                                        '55' => $params['wb'][$i + 1]['55'][$e],
                                        '51' => $params['wb'][$i + 1]['51'][$e],
                                        '41' => $params['wb'][$i + 1]['41'][$e],
                                        '31' => $params['wb'][$i + 1]['31'][$e],
                                        '24' => $params['wb'][$i + 1]['24'][$e],
                                        '17' => $params['wb'][$i + 1]['17'][$e],
                                        'result' => $params['wb'][$i + 1]['result'][$e],
                                    ]
                                );
                            }
                        }
                    }
                    // ------------------>
                    // <------ Insert reference_dts_rapid_hiv table
                    if (isset($params['rhiv'][$i + 1]['kit'])) {
                        $eiaSize = sizeof($params['rhiv'][$i + 1]['kit']);
                        for ($e = 0; $e < $eiaSize; $e++) {
                            if (isset($params['rhiv'][$i + 1]['kit'][$e]) && trim($params['rhiv'][$i + 1]['kit'][$e]) != '') {
                                $expDate = '';
                                if (trim($params['rhiv'][$i + 1]['expiry'][$e]) != '') {
                                    $expDate = Pt_Commons_DateUtility::isoDateFormat($params['rhiv'][$i + 1]['expiry'][$e]);
                                }
                                $testDate = '';
                                if (trim($params['rhiv'][$i + 1]['test'][$e]) != '') {
                                    $testDate = Pt_Commons_DateUtility::isoDateFormat($params['rhiv'][$i + 1]['test'][$e]);
                                }
                                $dbAdapter->insert(
                                    'reference_dts_rapid_hiv',
                                    [
                                        'shipment_id' => $params['shipmentId'],
                                        'sample_id' => ($i + 1),
                                        'testkit' => $params['rhiv'][$i + 1]['kit'][$e],
                                        'test_date' => $testDate,
                                        'lot_no' => $params['rhiv'][$i + 1]['lot'][$e],
                                        'expiry_date' => $expDate,
                                        'result' => $params['rhiv'][$i + 1]['result'][$e],
                                    ]
                                );
                            }
                        }
                    }

                    // ------------------>

                    // <------ Insert reference_dts_geenius table
                    if (isset($params['geenius'][$i + 1]['expiry'])) {
                        $geeniusSize = sizeof($params['geenius'][$i + 1]['expiry']);
                        for ($e = 0; $e < $geeniusSize; $e++) {
                            if (isset($params['geenius'][$i + 1]['expiry'][$e]) && trim($params['geenius'][$i + 1]['expiry'][$e]) != '') {
                                $expDate = '';
                                if (trim($params['geenius'][$i + 1]['expiry'][$e]) != '') {
                                    $expDate = Pt_Commons_DateUtility::isoDateFormat($params['geenius'][$i + 1]['expiry'][$e]);
                                }
                                $testDate = '';
                                if (trim($params['geenius'][$i + 1]['test'][$e]) != '') {
                                    $testDate = Pt_Commons_DateUtility::isoDateFormat($params['geenius'][$i + 1]['test'][$e]);
                                }
                                $dbAdapter->insert(
                                    'reference_dts_geenius',
                                    [
                                        'shipment_id' => $params['shipmentId'],
                                        'sample_id' => ($i + 1),
                                        'test_date' => $testDate,
                                        'lot_no' => $params['geenius'][$i + 1]['lot'][$e],
                                        'expiry_date' => $expDate,
                                        'result' => $params['geenius'][$i + 1]['result'][$e],
                                    ]
                                );
                            }
                        }
                    }
                    // ------------------>
                }
            } elseif ($scheme == 'covid19') {
                $dbAdapter->delete('reference_result_covid19', ['shipment_id = ?' => $params['shipmentId']]);
                for ($i = 0; $i < $size; $i++) {
                    $dbAdapter->insert(
                        'reference_result_covid19',
                        [
                            'shipment_id' => $params['shipmentId'],
                            'sample_id' => ($i + 1),
                            'sample_label' => $params['sampleName'][$i],
                            'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i]),
                            'reference_result' => $params['possibleResults'][$i],
                            'control' => $params['control'][$i],
                            'mandatory' => $params['mandatory'][$i],
                            'sample_score' => (isset($params['score'][$i]) && !empty($params['score'][$i])) ? $params['score'][$i] : null,
                        ]
                    );
                }
            } elseif ($scheme == 'recency') {
                $dbAdapter->delete('reference_result_recency', ['shipment_id = ?' => $params['shipmentId']]);
                $dbAdapter->delete('reference_recency_assay', ['shipment_id = ?' => $params['shipmentId']]);
                for ($i = 0; $i < $size; $i++) {
                    $dbAdapter->insert(
                        'reference_result_recency',
                        [
                            'shipment_id' => $params['shipmentId'],
                            'sample_id' => ($i + 1),
                            'sample_label' => $params['sampleName'][$i],
                            'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i]),
                            'reference_result' => $params['possibleResults'][$i],
                            'reference_control_line' => $params['controlLine'][$i],
                            'reference_diagnosis_line' => $params['verificationLine'][$i],
                            'reference_longterm_line' => $params['longtermLine'][$i],
                            'control' => $params['control'][$i],
                            'mandatory' => $params['mandatory'][$i],
                            'sample_score' => 1,
                        ]
                    );
                    // <------ Insert reference_recency_assay table
                    if (isset($params['assay'][$i + 1]['assay'])) {
                        $assaySize = sizeof($params['assay'][$i + 1]['assay']);
                        for ($e = 0; $e < $assaySize; $e++) {
                            if (isset($params['assay'][$i + 1]['assay'][$e]) && trim($params['assay'][$i + 1]['assay'][$e]) != '') {
                                $expDate = '';
                                if (trim($params['assay'][$i + 1]['expiry'][$e]) != '') {
                                    $expDate = Pt_Commons_DateUtility::isoDateFormat($params['assay'][$i + 1]['expiry'][$e]);
                                }

                                $dbAdapter->insert(
                                    'reference_recency_assay',
                                    [
                                        'shipment_id' => $params['shipmentId'],
                                        'sample_id' => ($i + 1),
                                        'assay' => $params['assay'][$i + 1]['assay'][$e],
                                        'lot_no' => $params['assay'][$i + 1]['lot'][$e],
                                        'expiry_date' => $expDate,
                                        'result' => $params['assay'][$i + 1]['result'][$e],
                                    ]
                                );
                            }
                        }
                    }
                    // ------------------>
                }
            } elseif (!in_array($scheme, ['eid', 'vl', 'tb', 'dts', 'covid19', 'recency']) || $params['userConfig'] == 'yes') {

                $dbAdapter->delete('reference_result_generic_test', ['shipment_id = ?' => $params['shipmentId']]);
                for ($i = 0; $i < $size; $i++) {
                    $dbAdapter->insert(
                        'reference_result_generic_test',
                        [
                            'shipment_id' => $params['shipmentId'],
                            'sample_id' => ($i + 1),
                            'sample_label' => $params['sampleName'][$i],
                            'sample_preparation_date' => Pt_Commons_DateUtility::isoDateFormat($params['samplePreparationDate'][$i]),
                            'reference_result' => $params['finalResult'][$i],
                            'control' => $params['control'][$i],
                            'mandatory' => $params['mandatory'][$i],
                            'sample_score' => ($params['mandatory'][$i] == 1) ? 20 : 0,
                        ]
                    );
                }
            }
            $shipmentAttributes = [];

            $shipmentAttributes['sampleType'] = $params['dtsSampleType'] ?? 'dried';

            if (isset($params['noOfTestsInPanel']) && !empty($params['noOfTestsInPanel'])) {
                $shipmentAttributes['noOfTestsInPanel'] = $params['noOfTestsInPanel'];
            }
            if (isset($params['screeningTest']) && !empty($params['screeningTest'])) {
                $shipmentAttributes['screeningTest'] = $params['screeningTest'];
            }
            if (isset($params['dtsTestPanelType']) && !empty($params['dtsTestPanelType'])) {
                $shipmentAttributes['dtsTestPanelType'] = $params['dtsTestPanelType'];
            }
            if (isset($params['enableSyphilis']) && !empty($params['enableSyphilis'])) {
                $shipmentAttributes['enableSyphilis'] = $params['enableSyphilis'];
            }
            if (isset($dtsSchemeType) && $dtsSchemeType != '') {
                $shipmentAttributes['dtsSchemeType'] = $dtsSchemeType;
            } else {
                $shipmentAttributes['dtsSchemeType'] = 'standard';
            }
            if (isset($params['enableRtri']) && !empty($params['enableRtri'])) {
                $shipmentAttributes['enableRtri'] = $params['enableRtri'];
            }
            if (isset($params['panelName']) && !empty($params['panelName'])) {
                $shipmentAttributes['panelName'] = $params['panelName'];
            }
            if (isset($params['noOfTest']) && !empty($params['noOfTest'])) {
                $shipmentAttributes['noOfTest'] = $params['noOfTest'];
            }
            if (isset($params['captureAdditionalDetails']) && !empty($params['captureAdditionalDetails'])) {
                $shipmentAttributes['captureAdditionalDetails'] = $params['captureAdditionalDetails'];
            }
            if (isset($params['additionalDetailLabel']) && !empty($params['additionalDetailLabel'])) {
                $shipmentAttributes['additionalDetailLabel'] = $params['additionalDetailLabel'];
            }
            /* Method Of Evaluation for vl form */
            if (isset($params['methodOfEvaluation']) && !empty($params['methodOfEvaluation'])) {
                $shipmentAttributes['methodOfEvaluation'] = $params['methodOfEvaluation'];
            }

            if (isset($params['scorePerSample']) && $params['scorePerSample'] != '') {
                $shipmentAttributes['score_per_sample'] = $params['scorePerSample'];
            }
            if (isset($params['formVersion']) && $params['formVersion'] != '') {
                $shipmentAttributes['form_version'] = $params['formVersion'];
            }

            if (isset($params['tbTest']) && !empty($params['tbTest'])) {
                $shipmentAttributes['tb_test_type'] = $params['tbTest'];
            }
            $shipmentAttributes['collect_qc_data'] = $params['collectQcData'] ?? null;
            $shipmentAttributes['reportVersion'] = $params['reportVersion'] ?? null;
            $shipmentAttributes['effectiveDate'] = $params['effectiveDate'] ?? null;

            // Keep attributes this form does not edit, such as vlAssayGroups from
            // the VL platform pooling page. Rebuilding from the form alone dropped them.
            $storedAttributes = json_decode((string) $dbAdapter->fetchOne(
                $dbAdapter->select()->from('shipment', ['shipment_attributes'])->where('shipment_id = ?', $params['shipmentId'])
            ), true);
            if (is_array($storedAttributes)) {
                $shipmentAttributes += array_diff_key($storedAttributes, array_flip(self::SHIPMENT_FORM_ATTRIBUTES));
            }

            $updateData = [
                'number_of_samples' => $size - $controlCount,
                'allow_editing_response' => $params['allowEditingResponse'],
                'shipment_attributes' => empty($shipmentAttributes) ? null : json_encode($shipmentAttributes),
                'number_of_controls' => $controlCount,
                'shipment_code' => $params['shipmentCode'],
                'issuing_authority' => $params['issuingAuthority'],
                'pt_co_ordinator_name' => $params['PtCoOrdinatorName'],
                'pt_co_ordinator_email' => $params['ptEmail'] ?? null,
                'pt_co_ordinator_phone' => $params['ptPhone'] ?? null,
                'response_deadline' => Pt_Commons_DateUtility::shipmentDeadlineValue($params['lastDate'], $params['lastTime'] ?? null),
                'auto_close_at_deadline' => (isset($params['autoCloseAtDeadline']) && $params['autoCloseAtDeadline'] === 'no') ? 'no' : 'yes',
            ];

            // Only TB shipments render the Collect Feedback selector, and only when the
            // global participant_feedback config is on. Everywhere else the key is simply
            // absent from the post, so leave the stored value alone instead of nulling a
            // NOT NULL column.
            if (isset($params['collectFeedBack']) && $params['collectFeedBack'] !== '') {
                $updateData['collect_feedback'] = $params['collectFeedBack'];
            }

            // Re-open the response window when an admin extends the deadline of a shipment
            // whose response switch was turned off (e.g. auto-closed at the old deadline).
            // Gated by an explicit confirmation from the edit form so the switch is never
            // silently flipped; finalized shipments are never reopened.
            // The new due date must be set and still ahead, unless the shipment takes
            // late responses.
            if (
                (($params['reopenResponseSwitch'] ?? '') === 'yes')
                && (($shipmentRow['response_switch'] ?? '') === 'off')
                && (($shipmentRow['status'] ?? '') !== 'finalized')
                && ($updateData['auto_close_at_deadline'] === 'no'
                    || (!empty($updateData['response_deadline']) && self::canReopenResponses($updateData)))
            ) {
                $updateData['response_switch'] = 'on';
            }

            $dbAdapter->update(
                'shipment',
                $updateData,
                ['shipment_id = ?' => (int) $params['shipmentId']]
            );

            // One entry for the whole edit. It lists every changed field, including
            // the Collect Feedback switch and each sample's reference result.
            $this->auditShipmentUpdate((int) $params['shipmentId'], $auditBefore);

            $dbAdapter->commit();
        } catch (Throwable $e) {
            $dbAdapter->rollBack();
            Pt_Commons_LoggerUtility::logError('updateShipment rolled back: ' . $e->getMessage(), [
                'shipmentId' => $params['shipmentId'] ?? null,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 8000),
            ]);
            throw $e;
        }
    }

    public function getShipmentOverview($parameters)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->getShipmentOverviewDetails($parameters);
    }

    public function getShipmentCurrent($parameters)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->getShipmentCurrentDetails($parameters);
    }

    public function getShipmentDefault($parameters)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->getDefaultedShipments($parameters);
    }

    public function getShipmentAll($parameters)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->getShipmentAllDetails($parameters);
    }

    public function getindividualReport($parameters)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->getindividualReportDetails($parameters);
    }

    /**
     * Bundle the individual (participant) report PDFs for the given
     * shipment_participant_map ids into a zip in the temp-download folder, for
     * the "download selected" action on /participant/report.
     *
     * Mirrors the single-row download link: same finalized-shipment guard, same
     * on-disk file-path resolution, same data-manager scoping (a DM only ever
     * gets reports for the participants mapped to them) and the same
     * download-history bookkeeping.
     *
     * @param array $mapIds shipment_participant_map ids (ints or numeric strings)
     * @return string basename of the generated zip in TEMP_UPLOAD_PATH, or '' when there is nothing to bundle
     */
    public function bulkIndividualReportZip(array $mapIds): string
    {
        $mapIds = array_values(array_unique(array_filter(array_map('intval', $mapIds))));
        if (empty($mapIds)) {
            return '';
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->from(['spm' => 'shipment_participant_map'], ['map_id', 'participant_id'])
            ->join(['s' => 'shipment'], 's.shipment_id = spm.shipment_id', ['shipment_code', 'status'])
            ->join(['p' => 'participant'], 'p.participant_id = spm.participant_id', ['unique_identifier'])
            ->where('spm.map_id IN (?)', $mapIds)
            ->where("s.status = 'finalized'")
            ->where('s.cancelled_at IS NULL')
            ->group('spm.map_id');

        Application_Service_Common::scopeToSessionDataManager($select);

        $rows = $db->fetchAll($select);
        if (empty($rows)) {
            return '';
        }

        $files = [];
        $usedNames = [];
        $downloadedMapIds = [];
        foreach ($rows as $row) {
            $dir = DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . $row['shipment_code'];
            $path = $dir . DIRECTORY_SEPARATOR . $row['shipment_code'] . '-' . $row['map_id'] . '.pdf';
            if (!file_exists($path)) {
                $glob = glob($dir . DIRECTORY_SEPARATOR . '*-' . $row['map_id'] . '.pdf');
                $path = $glob[0] ?? '';
            }
            if ($path === '' || !file_exists($path)) {
                continue;
            }
            $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', $row['shipment_code'] . '-' . ($row['unique_identifier'] ?: $row['map_id'])) . '.pdf';
            if (isset($usedNames[$base])) {
                $base = pathinfo($base, PATHINFO_FILENAME) . '-' . $row['map_id'] . '.pdf';
            }
            $usedNames[$base] = true;
            $files[$base] = $path;
            $downloadedMapIds[] = (int) $row['map_id'];
        }

        if (empty($files)) {
            return '';
        }

        if (!is_dir(TEMP_UPLOAD_PATH)) {
            @mkdir(TEMP_UPLOAD_PATH, 0775, true);
        }

        $zipName = 'individual-reports-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.zip';
        $zipPath = TEMP_UPLOAD_PATH . DIRECTORY_SEPARATOR . $zipName;

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
            return '';
        }
        foreach ($files as $name => $path) {
            $zip->addFile($path, $name);
        }
        $zip->close();

        // Record each download the same way the single-file link's onclick does.
        $reportService = new Application_Service_Reports();
        foreach ($downloadedMapIds as $mid) {
            $reportService->saveReportDownloadDateTime($mid, 'individual');
        }

        return $zipName;
    }

    public function getCorrectiveActionReport($parameters)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->fetchCorrectiveActionReport($parameters);
    }
    public function getSummaryReport($parameters)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->getSummaryReportDetails($parameters);
    }

    public function getShipmentInReports($distributionId, $shipmentId = '')
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from(['s' => 'shipment'], ['shipment_id', 'shipment_code', 'status', 'number_of_samples', 'evaluated_at', 'reports_generated_at', 'finalized_at'])
            ->join(['d' => 'distributions'], 'd.distribution_id=s.distribution_id', ['distribution_code', 'distribution_date'])
            ->join(['sp' => 'shipment_participant_map'], 'sp.shipment_id=s.shipment_id', [
                'report_generated',
                'participant_count' => new Zend_Db_Expr('COUNT(sp.participant_id)'),
                'reported_count' => new Zend_Db_Expr('SUM(' . Application_Service_Evaluation::sqlResponseSubmitted('sp') . ')'),
                // A lab that comes back saying "no kits" or "nobody trained" has taken part, but it
                // has not submitted results, so the three counts below split that population apart.
                // They read the same whether the declaration was stored as response_status
                // 'nottested' or only as is_pt_test_not_performed = 'yes', so rounds evaluated
                // before and after that storage changed stay comparable.
                'participated_count' => new Zend_Db_Expr('SUM(' . Application_Service_Evaluation::sqlResponseSubmitted('sp') . ')'),
                'unable_to_test' => new Zend_Db_Expr("SUM(sp.response_status = 'nottested' OR sp.is_pt_test_not_performed = 'yes')"),
                // The set that actually reached evaluation, and the denominator number_passed
                // belongs to.
                // Passes and fails count among the valid responses, so the pass rate
                // never goes over 100%.
                'valid_responses' => new Zend_Db_Expr('SUM(' . Application_Service_Reports::sqlValidResponse() . ')'),
                'number_passed' => new Zend_Db_Expr('SUM(sp.final_result = 1 AND ' . Application_Service_Reports::sqlValidResponse() . ')'),
                'number_failed' => new Zend_Db_Expr('SUM(sp.final_result = 2 AND ' . Application_Service_Reports::sqlValidResponse() . ')'),
                'downloaded_count' => new Zend_Db_Expr("SUM(sp.report_download_metadata IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(sp.report_download_metadata, '$.report_downloaded')) = 'yes')"),
                'participant_report_count' => new Zend_Db_Expr("SUM(sp.report_download_metadata IS NOT NULL AND COALESCE(JSON_EXTRACT(sp.report_download_metadata, '$.first_individual_report_on'), JSON_EXTRACT(sp.report_download_metadata, '$.latest_individual_report_on')) IS NOT NULL)"),
                'summary_report_count' => new Zend_Db_Expr("SUM(sp.report_download_metadata IS NOT NULL AND COALESCE(JSON_EXTRACT(sp.report_download_metadata, '$.first_summary_report_on'), JSON_EXTRACT(sp.report_download_metadata, '$.latest_summary_report_on')) IS NOT NULL)"),
            ])
            ->join(['sl' => 'scheme_list'], 'sl.scheme_id=s.scheme_type', ['scheme_name'])
            ->joinLeft(['rr' => 'r_results'], 'sp.final_result=rr.result_id')
            ->where('s.distribution_id = ?', $distributionId)
            // Cancelling is the shipment soft-delete: no reports to generate or finalize.
            ->where('s.cancelled_at IS NULL')
            ->group('s.shipment_id');

        if (isset($shipmentId) && !empty($shipmentId) && $shipmentId > 0) {
            $sql = $sql->where('s.shipment_id = ?', $shipmentId);
        }
        return $db->fetchAll($sql);
    }

    /**
     * Remove one participant from a shipment, with all of their results and
     * other per-shipment data.
     *
     * @param int $mapId shipment_participant_map id
     * @param int|null $shipmentId when given, the row must belong to this shipment
     * @return int rows removed from shipment_participant_map (0 or 1)
     */
    public function removeShipmentParticipant($mapId, $shipmentId = null)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $mapId = (int) $mapId;
        $check = $db->select()->from('shipment_participant_map', ['map_id'])->where('map_id = ?', $mapId);
        if (!empty($shipmentId)) {
            $check->where('shipment_id = ?', (int) $shipmentId);
        }
        if ($mapId <= 0 || !$db->fetchOne($check)) {
            return 0;
        }
        $ownTx = !$db->getConnection()->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $rows = Application_Model_DbTable_ShipmentParticipantMap::deleteMapsWithData($db, [$mapId], 'Remove button');
            if ($ownTx) {
                $db->commit();
            }
            return $rows;
        } catch (Throwable $e) {
            if ($ownTx) {
                $db->rollBack();
            }
            Pt_Commons_LoggerUtility::logError('removeShipmentParticipant rolled back: ' . $e->getMessage(), [
                'mapId' => $mapId,
                'shipmentId' => $shipmentId,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 8000),
            ]);
            throw $e;
        }
    }

    public function addEnrollements($params)
    {
        $db = new Application_Model_DbTable_ShipmentParticipantMap();
        return $db->addEnrollementDetails($params);
    }

    public function getShipmentCode($sid, $count = null, $userconfig = 'no')
    {
        $code = '';
        $month = date('m');
        $year = date('y');

        if ($count == null) {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $sQuery = $db->select()->from('shipment')->where('scheme_type = ?', $sid)->where('MONTH(DATE(created_on_admin))= ?', $month);
            $resultArray = $db->fetchAll($sQuery);

            $count = count($resultArray) + 1;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $code = '';
        if ($sid == 'dts') {
            $code = 'DTS' . $month . $year . '-' . $count;
        } elseif ($sid == 'vl') {
            $code = 'VL' . $month . $year . '-' . $count;
        } elseif ($sid == 'eid') {
            $code = 'EID' . $month . $year . '-' . $count;
        } elseif ($sid == 'tb') {
            $code = 'TB' . $month . $year . '-' . $count;
        } elseif ($sid == 'recency') {
            $code = 'RTRI' . $month . $year . '-' . $count;
        } elseif ($sid == 'covid19') {
            $code = 'C19' . $month . $year . '-' . $count;
        } elseif ($userconfig == 'yes') {
            $code = strtoupper($sid) . $month . $year . '-' . $count;
        } else {
            $code = 'PT' . $month . $year . '-' . $count;
        }
        $sQuery = $db->select()->from('shipment')->where('shipment_code = ?', $code);
        $resultArray = $db->fetchAll($sQuery);
        if (count($resultArray) > 0) {
            // looks like this shipment code exists so let us try again by
            // incrementing the count
            $count++;
            $code = $this->getShipmentCode($sid, $count, $userconfig);
        }
        return $code;
    }

    public function sendShipmentMailAlertToParticipants($sid)
    {
        $commonServices = new Application_Service_Common();
        $newShipmentMailContent = $commonServices->getEmailTemplate('new_shipment');
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $return = 0;
        $sQuery = $db->select()->from(['sp' => 'shipment_participant_map'], ['sp.participant_id', 'sp.map_id', 'sp.new_shipment_mail_count'])
            ->join(['s' => 'shipment'], 's.shipment_id=sp.shipment_id', ['s.shipment_code', 's.shipment_code'])
            ->join(['d' => 'distributions'], 'd.distribution_id = s.distribution_id', ['distribution_code', 'distribution_date'])
            ->join(['p' => 'participant'], 'p.participant_id=sp.participant_id', ['p.email', 'p.unique_identifier', 'participantName' => new Zend_Db_Expr(Application_Model_DbTable_Participants::participantNameGroupConcatExpr('p'))])
            ->join(['sl' => 'scheme_list'], 'sl.scheme_id=s.scheme_type', ['SCHEME' => 'sl.scheme_name'])
            ->where('sp.shipment_id = ?', $sid)
            ->group('p.participant_id');
        $participantEmails = $db->fetchAll($sQuery);

        $labsEmailed = [];
        foreach ($participantEmails as $participantDetails) {
            if ($participantDetails['email'] != '') {
                $surveyDate = Pt_Commons_DateUtility::humanReadableDateFormat($participantDetails['distribution_date']);
                $search = ['##NAME##', '##SHIPCODE##', '##SHIPTYPE##', '##SURVEYCODE##', '##SURVEYDATE##',];
                $replace = [$participantDetails['participantName'], $participantDetails['shipment_code'], $participantDetails['SCHEME'], $participantDetails['distribution_code'], $surveyDate];
                $content = $newShipmentMailContent['mail_content'];
                $message = str_replace($search, $replace, $content);
                // $subject = $newShipmentMailContent['mail_subject'];
                $subject = str_replace($search, $replace, $newShipmentMailContent['mail_subject']);
                $fromEmail = $newShipmentMailContent['mail_from'];
                $fromFullName = $newShipmentMailContent['from_name'];
                $toEmail = $participantDetails['email'];
                $cc = $newShipmentMailContent['mail_cc'];
                $bcc = $newShipmentMailContent['mail_bcc'];
                $commonServices->insertTempMail($toEmail, $cc, $bcc, $subject, $message, $fromEmail, $fromFullName);
                $count = $participantDetails['new_shipment_mail_count'] + 1;
                $return = $db->update('shipment_participant_map', ['last_new_shipment_mailed_on' => new Zend_Db_Expr('now()'), 'new_shipment_mail_count' => $count], ['map_id = ?' => $participantDetails['map_id']]);
                $labsEmailed[] = (string) $participantDetails['unique_identifier'];
            }
        }
        $shipmentCode = (string) ($participantEmails[0]['shipment_code'] ?? '');
        Application_Model_DbTable_AuditLog::record('Queued new shipment email - ' . ($shipmentCode !== '' ? $shipmentCode : "#{$sid}"), 'shipment', [
            'entity' => ['type' => 'shipment', 'id' => (int) $sid, 'label' => $shipmentCode],
            'facts' => ['Emails queued' => count($labsEmailed), 'Labs without an email address' => count($participantEmails) - count($labsEmailed)],
            'list' => ['title' => 'Labs emailed', 'rows' => $labsEmailed],
        ]);
        return $return;
    }
    public function getShipmentNotParticipated($sid)
    {

        $commonServices = new Application_Service_Common();
        $notParticipatedMailContent = $commonServices->getEmailTemplate('not_participated');
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $return = 0;
        $sQuery = $db->select()->from(['sp' => 'shipment_participant_map'], ['sp.participant_id', 'sp.map_id', 'sp.last_not_participated_mail_count', 'sp.final_result', 'sp.response_status'])
            ->joinLeft(['s' => 'shipment'], 's.shipment_id=sp.shipment_id', ['s.shipment_code', 's.shipment_date', 's.response_deadline'])
            ->joinLeft(['d' => 'distributions'], 'd.distribution_id = s.distribution_id', ['distribution_code', 'distribution_date'])
            ->joinLeft(['p' => 'participant'], 'p.participant_id=sp.participant_id', ['p.email', 'p.unique_identifier', 'participantName' => new Zend_Db_Expr(Application_Model_DbTable_Participants::participantNameGroupConcatExpr('p'))])
            ->joinLeft(['c' => 'countries'], 'c.id=p.country', ['country' => 'c.iso_name'])
            ->joinLeft(['sl' => 'scheme_list'], 'sl.scheme_id=s.scheme_type', ['SCHEME' => 'sl.scheme_name'])
            // Who has not come back to us. An empty shipment_test_date used to stand in for
            // that, but it is a poor proxy: a lab that declares it could not test has the date
            // cleared on purpose, a late responder still responded, and a submission can carry
            // results with the date left blank. All three were being chased for not taking
            // part. response_status answers the question directly. Drafts stay on the list --
            // a half-finished response is exactly what a reminder is for.
            ->where('NOT ' . Application_Service_Evaluation::sqlResponseSubmitted('sp'))
            ->where('sp.shipment_id = ?', $sid)
            ->group('sp.participant_id');
        $participantEmails = $db->fetchAll($sQuery);
        foreach ($participantEmails as $participantDetails) {
            if ($participantDetails['email'] != '') {
                // Same merge as Email Participants, so this template can use the
                // {{field}} names as well as the older ##FIELD## tokens
                $mergeRow = $participantDetails + [
                    'name' => $participantDetails['participantName'],
                    'participant_names' => $participantDetails['participantName'],
                    'participant_ids' => $participantDetails['unique_identifier'],
                ];
                $message = Application_Service_Participants::mailMerge((string) $notParticipatedMailContent['mail_content'], $mergeRow);
                $subject = Application_Service_Participants::mailMerge((string) $notParticipatedMailContent['mail_subject'], $mergeRow, true);
                $fromEmail = $notParticipatedMailContent['mail_from'];
                $fromFullName = $notParticipatedMailContent['from_name'];
                $toEmail = $participantDetails['email'];
                $cc = $notParticipatedMailContent['mail_cc'];
                $bcc = $notParticipatedMailContent['mail_bcc'];
                $commonServices->insertTempMail($toEmail, $cc, $bcc, $subject, $message, $fromEmail, $fromFullName);
                $count = $participantDetails['last_not_participated_mail_count'] + 1;
                $return = $db->update('shipment_participant_map', ['last_not_participated_mailed_on' => new Zend_Db_Expr('now()'), 'last_not_participated_mail_count' => $count], ['map_id = ?' => $participantDetails['map_id']]);
            }
        }
        return $return;
    }
    public function enrollShipmentParticipant($shipmentId, $participantId)
    {
        $db = new Application_Model_DbTable_ShipmentParticipantMap();
        return $db->enrollShipmentParticipant($shipmentId, $participantId);
    }
    public function getShipmentRowData($shipmentId)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->getShipmentRowInfo($shipmentId);
    }
    public function getAllShipmentForm($parameters)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->getAllShipmentFormDetails($parameters);
    }

    public function getAllFinalizedShipments($parameters)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->fecthAllFinalizedShipments($parameters);
    }

    public function responseSwitch($shipmentId, $switchStatus)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->responseSwitch($shipmentId, $switchStatus);
    }

    public function getFinalizedShipmentInReports($distributionId)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from(['s' => 'shipment'], ['shipment_id', 'shipment_code', 'status', 'number_of_samples'])
            ->join(['d' => 'distributions'], 'd.distribution_id=s.distribution_id', ['distribution_code', 'distribution_date'])
            ->join(['sp' => 'shipment_participant_map'], 'sp.shipment_id=s.shipment_id', ['participant_count' => new Zend_Db_Expr('count("participant_id")'), 'reported_count' => new Zend_Db_Expr('SUM(' . Application_Service_Evaluation::sqlResponseSubmitted('sp') . ')'), 'number_passed' => new Zend_Db_Expr('SUM(' . Application_Service_Evaluation::sqlScoredAs(1, '') . ')')])
            ->join(['sl' => 'scheme_list'], 'sl.scheme_id=s.scheme_type', ['scheme_name'])
            ->joinLeft(['rr' => 'r_results'], 'sp.final_result=rr.result_id')
            ->where("s.status='finalized'")
            ->where('s.distribution_id = ?', $distributionId)
            ->group('s.shipment_id');

        return $db->fetchAll($sql);
    }

    public function addQcDetails($params)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $db->beginTransaction();
        try {
            $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
            $noOfRowsAffected = $shipmentParticipantDb->addQcInfo($params);
            if ($noOfRowsAffected > 0) {
                $db->commit();
                return $noOfRowsAffected;
            }
        } catch (Exception $e) {
            $db->rollBack();
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    public function getParticipantShipments($pId)
    {
        $shipmentParticipantDb = new Application_Model_DbTable_ShipmentParticipantMap();
        return $shipmentParticipantDb->fetchParticipantShipments($pId);
    }
    public function getAllShipmentCode()
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->fetchUniqueShipmentCode();
    }

    public function getShipmentDetailsInAPI($params, $type = '')
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->fetchShipmentDetailsInAPI($params, $type);
    }

    public function getSchemeTypeShipmentDetailsInAPIV2($params)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->fetchSchemeTypeShipmentDetailsInAPIV2($params);
    }

    public function getIndividualReportAPI($params)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->fetchIndividualReportAPI($params);
    }
    public function getSummaryReportAPI($params)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->fetchSummaryReportAPI($params);
    }

    public function saveShipmentsFormByAPI($params)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->saveShipmentsFormDetailsByAPI($params);
    }

    public function getShipmentListBasedOnParticipant($params)
    {
        $response = [];
        $shipmentDate = explode(' ', $params['shipmentDate']);
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if ($params['type'] == 'array') {
            $participantIds = $params['participants'];
        } else {
            $participantIds = explode(',', (string) $params['participants']);
        }

        // $monthYear = Pt_Commons_General::getMonthsInRange($shipmentDate[0], $shipmentDate[1], 'dashboard');

        // if (count($monthYear) > 0) {
        // foreach ($monthYear as $monthIndex => $monthYr) {

        $sQuery = $db->select()->from(['s' => 'shipment'], ['s.shipment_code', 's.scheme_type', 's.response_deadline', 'max_score', 'average_score'])
            ->join(['sp' => 'shipment_participant_map'], 'sp.shipment_id=s.shipment_id', ['shipment_score' => new Zend_Db_Expr('SUM(sp.shipment_score)'), 'documentation_score' => new Zend_Db_Expr('SUM(sp.documentation_score)'), 'participantCount' => new Zend_Db_Expr('count(sp.participant_id)'), 'receivedCount' => new Zend_Db_Expr('SUM(' . Application_Service_Evaluation::sqlResponseSubmitted('sp') . ')')])
            ->where("s.status='finalized'")
            ->where('sp.participant_id IN(?)', $participantIds)
            ->where('s.scheme_type = ?', $params['shipmentType'])
            ->group('s.shipment_id')
            // ->group("DATE_FORMAT(s.shipment_code,'%b-%Y')")
            ->order('s.shipment_id');
        Application_Service_Common::scopeToSessionDataManager($sQuery, 'sp.participant_id');
        if (isset($shipmentDate[0]) && $shipmentDate[0] != '') {
            $sQuery->where('s.shipment_date >= ?', date('Y-m-01', strtotime($shipmentDate[0])));
        }
        if (isset($shipmentDate[1]) && $shipmentDate[1] != '') {
            $sQuery->where('s.shipment_date <= ?', date('Y-m-t', strtotime($shipmentDate[1])));
        }

        $result = $db->fetchAll($sQuery);
        if (!empty($result)) {

            foreach ($result as $row) {
                $response[$row['shipment_code']] = [
                    'shipment_code' => $row['shipment_code'],
                    // 'participantName'       => $row['participantName'],
                    'shipment_score' => $row['shipment_score'],
                    'documentation_score' => $row['documentation_score'],
                    'participantCount' => $row['participantCount'],
                    'scheme_type' => $row['scheme_type'],
                ];
            }
        } else {
            $response[] = null;
        }
        // }
        // }
        return ['result' => $response, 'monthRange' => $params['shipmentType']];
    }

    public function sendReportMailForParticiapnts($sid)
    {
        $authNameSpace = new Zend_Session_Namespace('administrators');
        $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $ifExist = $dbAdapter->fetchRow($dbAdapter->select()->from('scheduled_jobs')->where('job = ?', 'send-reports-mail.php -s ' . $sid)->where('status = "pending"'));
        if (!$ifExist) {
            $dbAdapter->insert(
                'scheduled_jobs',
                [
                    'job' => 'send-reports-mail.php -s ' . $sid,
                    'requested_on' => Pt_Commons_DateUtility::getCurrentDateTime(),
                    'requested_by' => $authNameSpace->admin_id,
                    'status' => 'pending',
                ]
            );
            $jobId = $dbAdapter->lastInsertId();
            $shipmentCode = (string) $dbAdapter->fetchOne($dbAdapter->select()->from('shipment', ['shipment_code'])->where('shipment_id = ?', (int) $sid));
            Application_Model_DbTable_AuditLog::record('Queued report emails for shipment - ' . ($shipmentCode !== '' ? $shipmentCode : "#{$sid}"), 'shipment', [
                'entity' => ['type' => 'shipment', 'id' => (int) $sid, 'label' => $shipmentCode],
            ]);
            return $jobId;
        } else {
            return false;
        }
    }

    public function fetchReportsMail($shipmentId, $conf)
    {
        $domain = rtrim($conf->domain, '/');
        $dbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sQuery = $dbAdapter->select()->from(['s' => 'shipment'], ['SHIP_YEAR' => 'year(s.shipment_date)', 's.scheme_type', 's.shipment_date', 's.shipment_code', 's.response_deadline', 's.shipment_id', 's.corrective_action_file', 'status'])
            ->join(['sl' => 'scheme_list'], 's.scheme_type=sl.scheme_id', ['scheme_name'])
            ->join(['spm' => 'shipment_participant_map'], 'spm.shipment_id=s.shipment_id', ['spm.map_id', 'final_result', 'spm.evaluation_status', 'spm.participant_id', 'shipment_score', 'documentation_score', 'is_excluded', 'is_pt_test_not_performed', 'RESPONSEDATE' => "DATE_FORMAT(spm.shipment_test_report_date,'%Y-%m-%d')", 'RESPONSE' => new Zend_Db_Expr('CASE WHEN ' . Application_Service_Evaluation::sqlResponseSubmitted('spm') . " THEN 'View' ELSE 'Enter Result' END"), 'REPORT' => new Zend_Db_Expr("CASE  WHEN spm.report_generated='yes' AND s.status='finalized' THEN 'Report' END")])
            ->join(['p' => 'participant'], 'p.participant_id=spm.participant_id', ['p.unique_identifier', 'p.first_name', 'p.last_name', 'email', 'participantName' => new Zend_Db_Expr(Application_Model_DbTable_Participants::participantNameGroupConcatExpr('p'))])
            ->where("s.status='shipped' OR s.status='evaluated' OR s.status='finalized'");
        $sQuery = $sQuery->where('s.shipment_id = ?', $shipmentId);

        $rResult = $dbAdapter->fetchAll($sQuery);
        $labsEmailed = [];
        foreach ($rResult as $aRow) {
            if ($aRow['is_excluded'] != 'yes' && isset($aRow['REPORT']) && $aRow['REPORT'] != '') {
                $summaryFilePath = (DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . $aRow['shipment_code'] . DIRECTORY_SEPARATOR . $aRow['shipment_code'] . '-summary.pdf');
                $invididualFilePath = (DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . $aRow['shipment_code'] . DIRECTORY_SEPARATOR . $aRow['shipment_code'] . '-' . $aRow['map_id'] . '.pdf');
                if (!file_exists($invididualFilePath)) {
                    $files = glob(DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . $aRow['shipment_code'] . DIRECTORY_SEPARATOR . '*' . '-' . $aRow['map_id'] . '.pdf');
                    $invididualFilePath = isset($files[0]) ? $files[0] : '';
                }
                if (!file_exists(DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . $aRow['shipment_code'] . DIRECTORY_SEPARATOR . $aRow['shipment_code'] . '-summary.pdf') && $aRow['status'] == 'finalized') {
                    $summaryFiles = glob(DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . $aRow['shipment_code'] . DIRECTORY_SEPARATOR . '*-summary.pdf');
                    $summaryFilePath = $summaryFiles[0] ?? '';
                }
                if (file_exists($invididualFilePath) && file_exists($summaryFilePath)) {
                    $commonServices = new Application_Service_Common();
                    $newShipmentMailContent = $commonServices->getEmailTemplate('send_participant_report_mail');
                    $indLink = '<a href=' . $domain . DIRECTORY_SEPARATOR . 'd' . DIRECTORY_SEPARATOR . base64_encode($invididualFilePath) . '>' . $conf->domain . DIRECTORY_SEPARATOR . 'd' . DIRECTORY_SEPARATOR . base64_encode($invididualFilePath) . '</a>';
                    $sumLink = '<a href=' . $domain . DIRECTORY_SEPARATOR . 'd' . DIRECTORY_SEPARATOR . base64_encode($summaryFilePath) . '>' . $conf->domain . DIRECTORY_SEPARATOR . 'd' . DIRECTORY_SEPARATOR . base64_encode($summaryFilePath) . '</a>';
                    $search = ['##NAME##', '##SHIPCODE##', '##SHIPTYPE##', '##IND_REPORT_LINK##', '##SUM_REPORT_LINK##'];
                    $replace = [$aRow['participantName'], $aRow['shipment_code'], $aRow['scheme_name'], $indLink, $sumLink];
                    $content = $newShipmentMailContent['mail_content'];
                    $message = str_replace($search, $replace, $content);
                    $subject = str_replace($search, $replace, $newShipmentMailContent['mail_subject']);
                    $fromEmail = $newShipmentMailContent['mail_from'];
                    $fromFullName = $newShipmentMailContent['from_name'];
                    $toEmail = $aRow['email'];
                    $cc = $newShipmentMailContent['mail_cc'];
                    $bcc = $newShipmentMailContent['mail_bcc'];
                    $commonServices->insertTempMail($toEmail, $cc, $bcc, $subject, $message, $fromEmail, $fromFullName);
                    $labsEmailed[] = (string) $aRow['unique_identifier'];
                }
            }
        }
        if ($rResult !== []) {
            $shipmentCode = (string) $rResult[0]['shipment_code'];
            Application_Model_DbTable_AuditLog::record('Sent report emails to participants - ' . $shipmentCode, 'shipment', [
                'entity' => ['type' => 'shipment', 'id' => (int) $shipmentId, 'label' => $shipmentCode],
                'facts' => ['Emails queued' => count($labsEmailed)],
                'list' => ['title' => 'Labs emailed', 'rows' => $labsEmailed],
            ]);
        }
        return $rResult;
    }

    public function updateAdminEvaluateEditShipments($params)
    {
        $this->captureAdminEvaluation($params);

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $authNameSpace = new Zend_Session_Namespace('administrators');
        $admin = $authNameSpace->admin_id;
        $updateArray = [
            'evaluation_comment' => $params['comment'],
            'optional_eval_comment' => $params['optionalComments'],
            'is_followup' => $params['isFollowUp'],
            'is_excluded' => (isset($params['isExcluded']) && !empty($params['isExcluded']) && trim($params['isExcluded']) != '') ? $params['isExcluded'] : 'no',
            'updated_by_admin' => $admin,
            'updated_on_admin' => new Zend_Db_Expr('now()'),
        ];
        if ($params['isExcluded'] == 'yes') {
            $updateArray['final_result'] = 3;
        }
        if (($params['manualOverride'] ?? '') === 'yes') {
            $updateArray = array_merge($updateArray, $this->manualOverrideFields($params));
        }
        $updateArray['manual_override'] = (isset($params['manualOverride']) && $params['manualOverride'] != '') ? $params['manualOverride'] : 'no';
        // Before the update: it reads the findings the update overwrites.
        $this->clearUntickedCorrectiveActions($params);
        $updated = $db->update('shipment_participant_map', $updateArray, ['map_id = ?' => $params['smid']]);
        $this->clearPassedOverrideCorrectiveActions($updateArray, (int) $params['smid']);
        return $updated;
    }

    public function generateTbPdf($sid, $pid)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!empty($pid) && !empty($sid)) {
            $sQuery = $db->select()
                ->from(['s' => 'shipment'], ['s.shipment_id', 'issuing_authority', 'shipment_code'])
                ->joinLeft(['spm' => 'shipment_participant_map'], 's.shipment_id=spm.shipment_id', ['spm.map_id'])
                ->joinLeft(['p' => 'participant'], 'p.participant_id=spm.participant_id', ['p.participant_id', 'unique_identifier'])
                ->joinLeft(['c' => 'countries'], 'p.country=c.id', ['c.iso_name'])
                ->where('s.shipment_id = ?', $sid)
                ->where('p.participant_id = ?', $pid)
                ->group('p.participant_id');
            $tbResult = $db->fetchRow($sQuery);
            $GLOBALS['issuingAuthority'] = $tbResult['issuing_authority'] ?? null;
            return [
                // 'file' => $tbDb->generateFormPDF($tbResult['shipment_id'], $tbResult['participant_id'], true, true),
                'result' => $tbResult,
            ];
        }
    }

    public function runTbFormCron($sid)
    {
        $authNameSpace = new Zend_Session_Namespace('administrators');
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        // TB forms are an MTBEPT-only feature; don't queue generation elsewhere
        // even if the request reaches this method directly.
        if (empty($sid) || Application_Service_Common::getConfig('instance') !== 'mtbept') {
            return null;
        }
        // A run is already queued/in flight — don't stack a duplicate job even if
        // a stale grid (or a double-click) fires the request again.
        $alreadyQueued = $db->fetchOne(
            'SELECT tb_form_generated FROM shipment WHERE shipment_id = ?',
            [$sid]
        );
        if ($alreadyQueued == 'queued') {
            return 0;
        }
        $db->beginTransaction();
        try {
            $db->insert(
                'scheduled_jobs',
                [
                    'job' => "generate-tb-forms.php -s $sid",
                    'requested_on' => new Zend_Db_Expr('now()'),
                    'requested_by' => $authNameSpace->admin_id,
                    'initated_by' => $authNameSpace->admin_id,
                    'status' => 'pending',
                ]
            );
            $lastId = $db->lastInsertId();
            if ($lastId > 0) {
                $db->update(
                    'shipment',
                    [
                        'tb_form_generated' => 'queued',
                        'updated_on_admin' => new Zend_Db_Expr('now()'),
                        'updated_by_admin' => $authNameSpace->admin_id,
                    ],
                    "shipment_id = $sid"
                );
            }
            $db->commit();
            return $lastId;
        } catch (Throwable $e) {
            $db->rollBack();
            Pt_Commons_LoggerUtility::logError('runTbFormCron rolled back: ' . $e->getMessage(), [
                'sid' => $sid,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 8000),
            ]);
            throw $e;
        }
    }

    /**
     * The shipment_participant_map fields that an administrator's manual override sets:
     * the scores they entered, the result those scores give against the pass mark of the
     * response's own scheme, and the findings they kept ticked. Unticking every finding
     * clears them, because the form then sends no manualCorrective at all.
     *
     * A ticked finding posts its token, not its text. The kept findings are the stored
     * ones, so they keep their reason codes and parameters, and a crafted post cannot
     * add a finding.
     *
     * @param array<string, mixed> $params the posted response form
     * @return array<string, mixed>
     */
    private function manualOverrideFields(array $params): array
    {
        $shipmentScore = (isset($params['shipmentScore']) && $params['shipmentScore'] != '') ? $params['shipmentScore'] : 0;
        $docScore = (isset($params['documentationScore']) && $params['documentationScore'] != '') ? $params['documentationScore'] : 0;
        [$kept] = $this->splitOverrideFindings($params);
        // The exact sum, as the evaluations compare it: 79.6 does not pass a mark of 80.
        $grandTotal = (float) $shipmentScore + (float) $docScore;
        $finalResult = $grandTotal < $this->overridePassMark((int) ($params['smid'] ?? 0)) ? 2 : 1;
        return [
            'shipment_score' => $shipmentScore,
            'documentation_score' => $docScore,
            'final_result' => $finalResult,
            // A passing override clears the findings, so the report does not list
            // reasons for a fail it no longer shows. The server clears them even if the page does not.
            'failure_reason' => json_encode($finalResult === 1 ? [] : $kept),
        ];
    }

    /**
     * The response's stored findings, split by the manual-override form into the ones
     * the administrator kept ticked and the ones they unticked. Reads failure_reason
     * as it is before the save, so call it before the save overwrites it.
     *
     * @param array<string, mixed> $params the posted response form
     * @return array{0: list<mixed>, 1: list<mixed>} [kept, dropped]
     */
    private function splitOverrideFindings(array $params): array
    {
        $ticked = array_flip(array_map('strval', (array) ($params['manualCorrective'] ?? [])));
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $stored = json_decode((string) $db->fetchOne(
            $db->select()->from('shipment_participant_map', ['failure_reason'])->where('map_id = ?', (int) ($params['smid'] ?? 0))
        ), true);
        $kept = [];
        $dropped = [];
        foreach (is_array($stored) ? $stored : [] as $key => $finding) {
            if (isset($ticked[self::overrideFindingToken($key, $finding)])) {
                $kept[] = $finding;
            } else {
                $dropped[] = $finding;
            }
        }
        return [$kept, $dropped];
    }

    /**
     * The corrective action IDs of one stored finding: its correctiveActionId when it
     * has one, or else the IDs whose English text is the finding's correctiveAction,
     * which is all most DTS findings store.
     *
     * @return list<int> empty when the finding's text matches no current corrective action
     */
    private static function findingActionIds(mixed $finding): array
    {
        if (!is_array($finding)) {
            return [];
        }
        if (!empty($finding['correctiveActionId'])) {
            return [(int) $finding['correctiveActionId']];
        }
        return array_keys(Pt_Evaluation_Dts_CorrectiveAction::englishById(), $finding['correctiveAction'] ?? null, true);
    }

    /**
     * A manual override removes the DTS corrective actions that belong only to the
     * findings the administrator unticked, so the CAPA page and the corrective action
     * reports stop listing them. An action a kept finding also has stays, with its
     * "action taken" notes. A finding whose text matches no current action removes
     * nothing: no match is guessed.
     *
     * Reads the stored findings, so call it before the save overwrites failure_reason.
     *
     * @param array<string, mixed> $params the posted response form
     */
    private function clearUntickedCorrectiveActions(array $params): void
    {
        if (($params['manualOverride'] ?? '') !== 'yes') {
            return;
        }
        [$kept, $dropped] = $this->splitOverrideFindings($params);
        $keptIds = [];
        foreach ($kept as $finding) {
            $keptIds = array_merge($keptIds, self::findingActionIds($finding));
        }
        $droppedIds = [];
        foreach ($dropped as $finding) {
            $droppedIds = array_merge($droppedIds, self::findingActionIds($finding));
        }
        // Two findings can share one corrective action: a kept finding keeps it.
        $ids = array_values(array_unique(array_diff($droppedIds, $keptIds)));
        if ($ids === []) {
            return;
        }
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $db->delete('dts_shipment_corrective_action_map', [
            'shipment_map_id = ?' => (int) $params['smid'],
            'corrective_action_id IN (?)' => $ids,
        ]);
    }

    /**
     * DTS keeps its corrective actions in dts_shipment_corrective_action_map, not in
     * failure_reason. A passing override removes them too, so the CAPA page and the
     * corrective action reports no longer list them. Other schemes have no rows there.
     */
    private function clearPassedOverrideCorrectiveActions(array $updateArray, int $mapId): void
    {
        if (($updateArray['manual_override'] ?? '') !== 'yes' || ($updateArray['final_result'] ?? null) !== 1) {
            return;
        }
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $db->delete('dts_shipment_corrective_action_map', ['shipment_map_id = ?' => $mapId]);
    }

    /**
     * Identifies one stored finding in the manual-override form: its position and a
     * hash of its content. A finding that changed since the form loaded (the response
     * was evaluated again) no longer matches, so it is dropped, not mixed up.
     */
    public static function overrideFindingToken(int|string $key, mixed $finding): string
    {
        return $key . ':' . hash('sha256', (string) json_encode($finding));
    }

    /**
     * The pass mark of the scheme a response belongs to: the scheme config's
     * passPercentage for a built-in scheme, or the custom test's own passingScore,
     * as their evaluations use. 100 when none is set.
     */
    public function overridePassMark(int $mapId): float
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $scheme = $db->fetchRow(
            $db->select()
                ->from(['sp' => 'shipment_participant_map'], [])
                ->join(['s' => 'shipment'], 's.shipment_id = sp.shipment_id', ['scheme_type'])
                ->joinLeft(['sl' => 'scheme_list'], 'sl.scheme_id = s.scheme_type', ['is_user_configured', 'user_test_config'])
                ->where('sp.map_id = ?', $mapId)
        );
        if (!$scheme) {
            return 100.0;
        }
        if (($scheme['is_user_configured'] ?? '') === 'yes') {
            $config = json_decode((string) ($scheme['user_test_config'] ?? ''), true);
            $passMark = $config['passingScore'] ?? null;
        } else {
            $passMark = Pt_Commons_SchemeConfig::get($scheme['scheme_type'] . '.passPercentage');
        }
        return (is_numeric($passMark) && $passMark > 0) ? (float) $passMark : 100.0;
    }

    public function saveAdminData($params)
    {
        $this->captureAdminEvaluation($params);
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $authNameSpace = new Zend_Session_Namespace('administrators');
        $params['isFollowUp'] = (isset($params['isFollowUp']) && $params['isFollowUp'] != '') ? $params['isFollowUp'] : 'no';
        $updateArray = [
            'evaluation_comment' => $params['comment'],
            'optional_eval_comment' => $params['optionalComments'],
            'is_followup' => $params['isFollowUp'],
            'is_excluded' => (isset($params['isExcluded']) && !empty($params['isExcluded']) && trim($params['isExcluded']) != '') ? $params['isExcluded'] : 'no',
            'updated_by_admin' => $authNameSpace->admin_id,
            'updated_on_admin' => new Zend_Db_Expr('now()'),
        ];
        if ($params['isExcluded'] == 'yes') {
            $updateArray['final_result'] = 3;
        }
        if (($params['manualOverride'] ?? '') === 'yes') {
            $updateArray = array_merge($updateArray, $this->manualOverrideFields($params));
        }
        $updateArray['manual_override'] = (isset($params['manualOverride']) && $params['manualOverride'] != '') ? $params['manualOverride'] : 'no';
        // Before the update: it reads the findings the update overwrites.
        $this->clearUntickedCorrectiveActions($params);
        $db->update('shipment_participant_map', $updateArray, ['map_id = ?' => $params['smid']]);
        $this->clearPassedOverrideCorrectiveActions($updateArray, (int) $params['smid']);
    }

    public function checkTBRequiredFieldsValidations($params)
    {
        /* required fields extractions */
        $requiredFields = explode(',', $params['requiredFields']);

        /* Define variables */
        $responseStatus = 'responded';
        $nntf = [];
        $fields = $requiredFields;

        foreach ($requiredFields as $k => $field) {

            /* Check if the fields have array index */
            if ((!isset($params[$field]))) {
                /* If array index we have the index with samples */
                foreach ($params['sampleId'] as $i => $sample) {
                    /* Checking if array values present */
                    $key = substr($field, 0, strpos($field, '[' . $i . ']'));
                    if ($key) {
                        /* Remove the array fields */
                        unset($fields[$k]);
                        /* Just remove duplications using array */
                        $nntf[$key] = $key;
                    }
                }
            }
        }

        /* Validating the array required fields not null */
        foreach ($nntf as $shk) {
            foreach ($params['sampleId'] as $i => $sample) {
                if ((!isset($params[$shk][$i]))) {
                    $responseStatus = 'draft';
                }
            }
        }
        /* Validating the not array required fields not null */
        foreach ($fields as $f) {
            if ((!isset($params[$f]))) {
                $responseStatus = 'draft';
            }
        }
        /* Return back the Auto required fields check results */
        return $responseStatus;
    }

    public function getShipmentByDistributionId($distributionId)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from(['d' => 'distributions', ['distribution_code', 'distribution_date']])
            ->join(['s' => 'shipment'], 'd.distribution_id=s.distribution_id', ['shipment_id', 'shipment_code', 'status', 'number_of_samples'])
            ->where('s.distribution_id = ?', $distributionId)
            ->group('s.shipment_id');
        return $db->fetchAll($sql);
    }

    public function getShipmentFinalizedByParticipants($parameters)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        // A stray lab login must not narrow the admin list, so read the scoped id.
        $dmId = Application_Service_Common::getScopedDmId();
        $isAdmin = ($parameters['originatedFrom'] ?? '') === 'admin';
        $participantName = Application_Model_DbTable_Participants::participantNameExpr('p');
        // Search columns, and sort columns in the order the table shows them.
        $aColumns = ['p.unique_identifier', $participantName, 'distribution_code', "DATE_FORMAT(distribution_date,'%d-%b-%Y')", 'shipment_code', 'sl.scheme_name'];
        if ($isAdmin) {
            $orderColumns = ['p.unique_identifier', $participantName, 'distribution_code', 'distribution_date', 'shipment_code', 'shipment_date', 'response_deadline', 'sl.scheme_name', 'number_of_samples', 'spm.final_result', 'score', ''];
        } else {
            $orderColumns = ['p.unique_identifier', $participantName, 'distribution_code', 'distribution_date', 'shipment_code', 'response_deadline', 'sl.scheme_name', 'number_of_samples', 'spm.final_result', ''];
        }

        // One row per response that received a corrective action. Corrective
        // actions are recorded for DTS only, and the lab sees them once the
        // shipment is finalized. Non-responders never count, even when an older
        // evaluation gave them corrective actions.
        $sQuery = $db->select()->from(
            ['spm' => 'shipment_participant_map'],
            [
                'spm.shipment_score',
                'spm.documentation_score',
                'spm.final_result',
                'spm.map_id',
                'score' => new Zend_Db_Expr('IFNULL(spm.shipment_score, 0) + IFNULL(spm.documentation_score, 0)'),
            ]
        )
            ->join(['s' => 'shipment'], 'spm.shipment_id=s.shipment_id', ['shipment_id', 'shipment_date', 'scheme_type', 'shipment_code', 'shipment_attributes', 'number_of_samples', 'response_deadline'])
            ->join(['p' => 'participant'], 'spm.participant_id=p.participant_id', ['participant_id', 'unique_identifier', 'institute_name', 'department_name', 'participantName' => new Zend_Db_Expr($participantName)])
            ->join(['sl' => 'scheme_list'], 's.scheme_type=sl.scheme_id', ['SCHEME' => 'sl.scheme_name', 'is_user_configured'])
            ->join(['d' => 'distributions'], 's.distribution_id=d.distribution_id', ['distribution_code', 'distribution_date'])
            ->where("s.scheme_type = 'dts'")
            ->where("s.finalized_at IS NOT NULL OR s.status = 'finalized'")
            ->where('s.cancelled_at IS NULL')
            ->where("spm.response_status IN ('responded','late')")
            ->where('spm.map_id IN (?)', $db->select()->from(['cam' => 'dts_shipment_corrective_action_map'], ['cam.shipment_map_id']));
        if (!empty($dmId)) {
            $sQuery = $sQuery->join(['pmm' => 'participant_manager_map'], 'pmm.participant_id=p.participant_id', [])
                ->where('pmm.dm_id = ?', $dmId);
        }
        if (isset($parameters['scheme']) && $parameters['scheme'] != '') {
            $sQuery = $sQuery->where('s.scheme_type = ?', $parameters['scheme']);
        }
        if (isset($parameters['participantId']) && $parameters['participantId'] != '') {
            $sQuery = $sQuery->where('p.participant_id = ?', $parameters['participantId']);
        }

        if (isset($parameters['startDate']) && !empty($parameters['startDate']) && isset($parameters['endDate']) && !empty($parameters['endDate'])) {
            $sQuery = $sQuery->where('DATE(s.shipment_date) >= ?', Pt_Commons_DateUtility::isoDateFormat($parameters['startDate']));
            $sQuery = $sQuery->where('DATE(s.shipment_date) <= ?', Pt_Commons_DateUtility::isoDateFormat($parameters['endDate']));
        }

        // The grid has no per-column search. Every word of the search box must match one of $aColumns.
        Pt_Commons_DataTable::applySearch($sQuery, ['sSearch' => $parameters['sSearch'] ?? ''], $aColumns);
        Pt_Commons_DataTable::applyOrder($sQuery, $parameters, $orderColumns);
        $sQuerySession = new Zend_Session_Namespace('capaExcel');
        $sQuerySession->capaQuery = clone $sQuery;
        $iFilteredTotal = (int) $db->fetchOne($db->select()->from(['x' => (clone $sQuery)->reset(Zend_Db_Select::ORDER)], [new Zend_Db_Expr('COUNT(*)')]));
        $iTotal = $iFilteredTotal;
        Pt_Commons_DataTable::applyPaging($sQuery, $parameters);

        $rResult = $db->fetchAll($sQuery);

        /*
         * Output
         */
        $output = [
            'sEcho' => (int) ($parameters['sEcho'] ?? 0),
            'iTotalRecords' => $iTotal,
            'iTotalDisplayRecords' => $iFilteredTotal,
            'aaData' => [],
        ];

        $results = [1 => 'Pass', 2 => 'Fail', 3 => 'Excluded'];
        $translate = Zend_Registry::get('translate');
        foreach ($rResult as $aRow) {
            $row = [];
            $row[] = htmlspecialchars((string) $aRow['unique_identifier'], ENT_QUOTES, 'UTF-8');
            $row[] = htmlspecialchars((string) $aRow['participantName'], ENT_QUOTES, 'UTF-8');
            $row[] = htmlspecialchars((string) $aRow['distribution_code'], ENT_QUOTES, 'UTF-8');
            $row[] = Pt_Commons_DateUtility::humanReadableDateFormat($aRow['distribution_date']);
            $row[] = htmlspecialchars((string) $aRow['shipment_code'], ENT_QUOTES, 'UTF-8');
            if ($isAdmin) {
                $row[] = Pt_Commons_DateUtility::humanReadableDateFormat($aRow['shipment_date']);
            }
            $row[] = Pt_Commons_DateUtility::humanReadableDateFormat($aRow['response_deadline'], true);
            $row[] = htmlspecialchars((string) $aRow['SCHEME'], ENT_QUOTES, 'UTF-8');
            $row[] = $aRow['number_of_samples'];
            $row[] = htmlspecialchars($translate->_($results[(int) $aRow['final_result']] ?? 'Not evaluated'), ENT_QUOTES, 'UTF-8');
            if ($isAdmin) {
                $row[] = isset($results[(int) $aRow['final_result']]) ? round((float) $aRow['score'], 2) : '';
            }
            $href = ($isAdmin ? '/reports/corrective-preventive-actions/capa/id/' : '/capa/capa/id/') . base64_encode((string) $aRow['map_id']);
            $row[] = '<a class="btn btn-primary btn-xs" href="' . $href . '"><span><i class="icon-plus"></i> '
                . htmlspecialchars($translate->_('Action'), ENT_QUOTES, 'UTF-8') . '</span></a>';
            $output['aaData'][] = $row;
        }

        echo json_encode($output);
    }

    /**
     * The corrective actions of one response (shipment_participant_map row),
     * with the response, participant and shipment details on every row. With
     * $dmId, empty unless that data manager manages the participant.
     */
    public function getCorrectiveActionsByMapId(int $mapId, ?int $dmId = null): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from(['map' => 'dts_shipment_corrective_action_map'], ['action_id' => 'map.corrective_action_id', 'map.shipment_map_id', 'map.action_taken', 'map.action_date'])
            ->join(['spm' => 'shipment_participant_map'], 'map.shipment_map_id=spm.map_id', ['spm.final_result', 'spm.shipment_score', 'spm.documentation_score'])
            ->join(['p' => 'participant'], 'spm.participant_id=p.participant_id', ['institute_name', 'department_name', 'unique_identifier', 'participantName' => new Zend_Db_Expr(Application_Model_DbTable_Participants::participantNameExpr('p'))])
            ->join(['s' => 'shipment'], 'spm.shipment_id=s.shipment_id', ['s.shipment_id', 's.shipment_code', 's.shipment_date', 's.response_deadline'])
            ->join(['d' => 'distributions'], 's.distribution_id=d.distribution_id', ['distribution_code', 'distribution_date'])
            ->where('spm.map_id = ?', $mapId)
            ->group('map.corrective_action_id')
            ->order('map.corrective_action_id');
        if ($dmId !== null) {
            $sql = $sql->join(['pmm' => 'participant_manager_map'], 'pmm.participant_id=spm.participant_id', [])
                ->where('pmm.dm_id = ?', $dmId);
        }
        $sQuerySession = new Zend_Session_Namespace('capaViewExcel');
        $sQuerySession->capaQuery = $sql;
        return Pt_Evaluation_Dts_CorrectiveAction::fillRows($db->fetchAll($sql));
    }

    /**
     * Saves the action taken and its date for each corrective action of a
     * response. With $dmId, only the responses of that data manager's labs
     * are written, so a posted map id for another lab is ignored.
     */
    public function savePreventiveActions($params, ?int $dmId = null)
    {
        $alertMsg = new Zend_Session_Namespace('alertSpace');
        try {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            // The lab form posts actionTaken. Older admin forms posted actionToken.
            $actions = $params['actionTaken'] ?? $params['actionToken'] ?? [];
            $mapIds = array_map('intval', (array) ($params['shipmentMapId'] ?? []));
            if (!is_array($actions) || empty($actions) || empty($mapIds)) {
                return;
            }

            $allowed = null;
            if ($dmId !== null) {
                $allowed = array_flip(array_map('intval', $db->fetchCol(
                    $db->select()->from(['spm' => 'shipment_participant_map'], ['spm.map_id'])
                        ->join(['pmm' => 'participant_manager_map'], 'pmm.participant_id=spm.participant_id', [])
                        ->where('pmm.dm_id = ?', $dmId)
                        ->where('spm.map_id IN (?)', array_values($mapIds))
                )));
            }

            foreach ($actions as $cId => $taken) {
                $mapId = $mapIds[$cId] ?? 0;
                if ($mapId <= 0 || trim((string) $taken) === '' || ($allowed !== null && !isset($allowed[$mapId]))) {
                    continue;
                }
                $db->update('dts_shipment_corrective_action_map', [
                    'action_taken' => $taken,
                    'action_date' => Pt_Commons_DateUtility::isoDateFormat($params['actionDate'][$cId] ?? ''),
                ], ['shipment_map_id = ?' => $mapId, 'corrective_action_id = ?' => (int) $cId]);
            }
            $alertMsg->message = Zend_Registry::get('translate')->_('Saved successfully');
        } catch (Exception $e) {
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    public function exportCaPaReport($params)
    {
        $headings = ['PARTICIPANT ID', 'PARTICIPANT NAME', 'INSTITUTE / DEPARTMENT', 'PT SURVEY CODE', 'PT SURVEY DATE', 'SHIPMENT CODE', 'SHIPMENT DUE DATE', 'RESULT DUE DATE', 'SCHEME', 'NO OF SAMPLES', 'FINAL RESULTS', 'SCORE', 'CORRECTIVE ACTIONS', 'ACTION TAKEN', 'ACTION DATE'];
        try {
            $excel = new Spreadsheet();

            $output = [];
            $sheet = $excel->getActiveSheet();

            $colNo = 0;
            $sheet->mergeCells('A1:I1');
            $sheet->getCell(Coordinate::stringFromColumnIndex(1) . 1)
                ->setValueExplicit(html_entity_decode('CORRECTIVE ACTION PREVENTIVE ACTIONS', ENT_QUOTES, 'UTF-8'));
            $sheet->getStyle(Coordinate::stringFromColumnIndex(1) . 1, null, null)->getFont()->setBold(true);

            foreach ($headings as $value) {
                $sheet->getCell(Coordinate::stringFromColumnIndex($colNo + 1) . 3)
                    ->setValueExplicit(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
                $sheet->getStyle(Coordinate::stringFromColumnIndex($colNo + 1) . 3, null, null)->getFont()->setBold(true);
                $colNo++;
            }

            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $sQuerySession = new Zend_Session_Namespace('capaExcel');
            $sQuery = $sQuerySession->capaQuery;
            // One row per response and corrective action.
            $sQuery = $sQuery->join(['map' => 'dts_shipment_corrective_action_map'], 'map.shipment_map_id=spm.map_id', ['action_id' => 'map.corrective_action_id', 'map.action_taken', 'map.action_date'])
                ->group(['spm.map_id', 'map.corrective_action_id']);
            $rResult = Pt_Evaluation_Dts_CorrectiveAction::fillRows($db->fetchAll($sQuery));
            $results = [1 => 'Pass', 2 => 'Fail', 3 => 'Excluded'];

            foreach ($rResult as $aRow) {
                $row = [];
                $row[] = $aRow['unique_identifier'];
                $row[] = $aRow['participantName'];
                $row[] = $aRow['institute_name'] . ' / ' . $aRow['department_name'];
                $row[] = $aRow['distribution_code'];
                $row[] = Pt_Commons_DateUtility::humanReadableDateFormat($aRow['distribution_date']);
                $row[] = $aRow['shipment_code'];
                $row[] = Pt_Commons_DateUtility::humanReadableDateFormat($aRow['shipment_date']);
                $row[] = Pt_Commons_DateUtility::humanReadableDateFormat($aRow['response_deadline'], true);
                $row[] = $aRow['SCHEME'];
                $row[] = $aRow['number_of_samples'];
                $evaluated = isset($results[(int) $aRow['final_result']]);
                $row[] = $results[(int) $aRow['final_result']] ?? 'Not evaluated';
                $row[] = $evaluated ? round((float) $aRow['shipment_score'] + (float) $aRow['documentation_score'], 2) . '%' : '';
                $row[] = $aRow['corrective_action'];
                $row[] = $aRow['action_taken'];
                $row[] = Pt_Commons_DateUtility::humanReadableDateFormat($aRow['action_date']);
                $output[] = $row;
            }

            foreach ($output as $rowNo => $rowData) {
                $colNo = 0;
                foreach ($rowData as $value) {
                    if (!isset($value)) {
                        $value = '';
                    }
                    $sheet->getCell(Coordinate::stringFromColumnIndex($colNo + 1) . $rowNo + 4)
                        ->setValueExplicit(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
                    if ($colNo == (sizeof($headings) - 1)) {
                        $sheet->getColumnDimensionByColumn($colNo)->setWidth(150);
                        $sheet->getStyle(Coordinate::stringFromColumnIndex($colNo + 1) . $rowNo + 4, null, null)->getAlignment()->setWrapText(true);
                    }
                    $colNo++;
                }
            }
            foreach (range('A', 'Z') as $columnID) {
                $sheet->getColumnDimension($columnID)->setAutoSize(true);
            }
            if (!file_exists($this->tempUploadDirectory) && !is_dir($this->tempUploadDirectory)) {
                mkdir($this->tempUploadDirectory);
            }

            $writer = IOFactory::createWriter($excel, 'Xlsx');
            // Data managers make this too: the random part keeps two exports in one second apart
            $filename = 'CAPA-REPORT-' . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(4)) . '.xlsx';
            $writer->save($this->tempUploadDirectory . DIRECTORY_SEPARATOR . $filename);
            return $filename;
        } catch (Exception $exc) {
            Pt_Commons_LoggerUtility::logError('Failed to generate CAPA report (Excel): ' . $exc->getMessage(), [
                'file'  => $exc->getFile(),
                'line'  => $exc->getLine(),
                'trace' => $exc->getTraceAsString(),
            ]);

            return '';
        }
    }
    public function exportCaPaViewReport($params)
    {
        $headings = ['CORRECTIVE ACTIONS', 'DESCRIPTION', 'ACTIONS TAKEN', 'ACTIONS DATE'];
        try {
            $excel = new Spreadsheet();

            $output = [];
            $sheet = $excel->getActiveSheet();
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $sQuerySession = new Zend_Session_Namespace('capaViewExcel');
            $rResult = Pt_Evaluation_Dts_CorrectiveAction::fillRows($db->fetchAll($sQuerySession->capaQuery));
            $result = $rResult[0];

            $colNo = 0;
            $sheet->mergeCells('A1:I1');
            $sheet->getCell(Coordinate::stringFromColumnIndex(1) . 1)
                ->setValueExplicit(html_entity_decode('CORRECTIVE ACTION PREVENTIVE ACTIONS FOR ' . $result['shipment_code'], ENT_QUOTES, 'UTF-8'));
            $sheet->getStyle(Coordinate::stringFromColumnIndex(1) . 1)->getFont()->setBold(true);
            $dataRow = 3;
            // if(isset($params['originatedFrom']) && !empty($params['originatedFrom']) && $params['originatedFrom'] == 'admin'){
            $sheet->getCell(Coordinate::stringFromColumnIndex(1) . 2)
                ->setValueExplicit(html_entity_decode('Participant ID', ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(4) . 2)
                ->setValueExplicit(html_entity_decode('Participant Name', ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(1) . 3)
                ->setValueExplicit(html_entity_decode('Institute / Department', ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(4) . 3)
                ->setValueExplicit(html_entity_decode('PT Survey Code', ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(1) . 4)
                ->setValueExplicit(html_entity_decode('PT Survey Date', ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(4) . 4)
                ->setValueExplicit(html_entity_decode('Shipment Code', ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(1) . 5)
                ->setValueExplicit(html_entity_decode('Shipment Due Date', ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(4) . 5)
                ->setValueExplicit(html_entity_decode('Result Due Date', ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(1) . 6)
                ->setValueExplicit(html_entity_decode('Final Result', ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(4) . 6)
                ->setValueExplicit(html_entity_decode('Score', ENT_QUOTES, 'UTF-8'));
            foreach (range(2, 6) as $no) {
                $sheet->getStyle(Coordinate::stringFromColumnIndex(1) . $no)->getFont()->setBold(true);
                $sheet->getStyle(Coordinate::stringFromColumnIndex(4) . $no)->getFont()->setBold(true);
            }

            $sheet->getCell(Coordinate::stringFromColumnIndex(2) . 2)
                ->setValueExplicit(html_entity_decode($result['unique_identifier'], ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(5) . 2)
                ->setValueExplicit(html_entity_decode($result['participantName'], ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(2) . 3)
                ->setValueExplicit(html_entity_decode($result['institute_name'] . ' / ' . $result['department_name'], ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(5) . 3)
                ->setValueExplicit(html_entity_decode($result['distribution_code'], ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(2) . 4)
                ->setValueExplicit(html_entity_decode(Pt_Commons_DateUtility::humanReadableDateFormat($result['distribution_date']), ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(5) . 4)
                ->setValueExplicit(html_entity_decode($result['shipment_code'], ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(2) . 5)
                ->setValueExplicit(html_entity_decode(Pt_Commons_DateUtility::humanReadableDateFormat($result['shipment_date']), ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(5) . 5)
                ->setValueExplicit(html_entity_decode(Pt_Commons_DateUtility::humanReadableDateFormat($result['response_deadline'], true), ENT_QUOTES, 'UTF-8'));
            $sheet->getCell(Coordinate::stringFromColumnIndex(2) . 6)
                ->setValueExplicit([1 => 'Pass', 2 => 'Fail', 3 => 'Excluded'][(int) $result['final_result']] ?? 'Not evaluated');
            $sheet->getCell(Coordinate::stringFromColumnIndex(5) . 6)
                ->setValueExplicit(html_entity_decode(($result['shipment_score'] + $result['documentation_score']) . '%', ENT_QUOTES, 'UTF-8'));
            $dataRow = 8;
            foreach (range(2, 6) as $no) {
                $sheet->mergeCells('B' . $no . ':C' . $no);
                $sheet->mergeCells('E' . $no . ':F' . $no);
            }
            // }
            foreach ($headings as $value) {
                $sheet->getCell(Coordinate::stringFromColumnIndex($colNo + 1) . $dataRow)
                    ->setValueExplicit(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
                $sheet->getStyle(Coordinate::stringFromColumnIndex($colNo + 1) . $dataRow, null, null)->getFont()->setBold(true);
                $colNo++;
            }
            foreach ($rResult as $aRow) {
                $row = [];
                $row[] = $aRow['corrective_action'] ?? null;
                $row[] = $aRow['description'] ?? null;
                $row[] = $aRow['action_taken'] ?? null;
                $row[] = Pt_Commons_DateUtility::humanReadableDateFormat($aRow['action_date']) ?? null;

                $output[] = $row;
            }

            foreach ($output as $rowNo => $rowData) {
                $colNo = 0;
                foreach ($rowData as $value) {
                    if (!isset($value)) {
                        $value = '';
                    }
                    $sheet->getCell(
                        Coordinate::stringFromColumnIndex($colNo + 1) . $rowNo + ($dataRow + 1)
                    )->setValueExplicit(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
                    if ($colNo == (sizeof($headings) - 1)) {
                        $sheet->getColumnDimensionByColumn($colNo)->setWidth(150);
                        $sheet->getStyle(Coordinate::stringFromColumnIndex($colNo + 1) . $rowNo + 4, null, null)->getAlignment()->setWrapText(true);
                    }
                    $colNo++;
                }
            }
            foreach (range('A', 'Z') as $columnID) {
                $sheet->getColumnDimension($columnID)->setAutoSize(true);
            }
            if (!file_exists($this->tempUploadDirectory) && !is_dir($this->tempUploadDirectory)) {
                mkdir($this->tempUploadDirectory);
            }

            $writer = IOFactory::createWriter($excel, 'Xlsx');
            // Data managers make this too: the random part keeps two exports in one second apart
            $filename = 'CAPA-VIEW-REPORT-' . date('d-M-Y-H-i-s') . '-' . bin2hex(random_bytes(4)) . '.xlsx';
            $writer->save($this->tempUploadDirectory . DIRECTORY_SEPARATOR . $filename);
            return $filename;
        } catch (Exception $exc) {
            Pt_Commons_LoggerUtility::logError('Failed to generate CAPA view report (Excel): ' . $exc->getMessage(), [
                'file'  => $exc->getFile(),
                'line'  => $exc->getLine(),
                'trace' => $exc->getTraceAsString(),
            ]);

            return '';
        }
    }

    /**
     * Whether the signed-in admin may replace the summary report of a finalized
     * shipment. The button is hidden without it, and FinalizeController refuses
     * the request, so a known URL is not enough.
     */
    public static function canReplaceFinalizedSummary(): bool
    {
        $adminSession = new Zend_Session_Namespace('administrators');
        $privileges = array_map('trim', explode(',', (string) ($adminSession->privileges ?? '')));
        return in_array('replace-finalized-summary-report', $privileges, true);
    }

    /**
     * The code of a finalized, not cancelled shipment, or null. The summary
     * report replacement works out the file name from this, never from the
     * code a form sends.
     */
    public static function finalizedShipmentCode(int $shipmentId): ?string
    {
        if ($shipmentId <= 0) {
            return null;
        }
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $code = $db->fetchOne(
            $db->select()->from('shipment', ['shipment_code'])
                ->where('shipment_id = ?', $shipmentId)
                ->where("status = 'finalized'")
                ->where('cancelled_at IS NULL')
        );
        return ($code === false || $code === null || $code === '') ? null : (string) $code;
    }

    public function replaceSummaryReport($params)
    {
        try {

            $alertMsg = new Zend_Session_Namespace('alertSpace');
            $file = Pt_Commons_Upload::fromFiles('replaceSummaryReport');
            if ($file !== null) {
                $folder = realpath($this->tempUploadDirectory) . DIRECTORY_SEPARATOR . 'replace-report';
                $stored = Pt_Commons_Upload::store($file, $folder, Pt_Commons_Upload::PDF, $params['shipmentCode'] . '-summary', $error);
                if ($stored === null) {
                    $alertMsg->message = sprintf(Zend_Registry::get('translate')->_('File not uploaded. %s'), $error);
                    return Pt_Commons_Upload::check($file, Pt_Commons_Upload::PDF) !== null ? 'format-wrong' : false;
                }
                return true;
            }
        } catch (Exception $e) {
            // If any of the queries failed and threw an exception,
            // we want to roll back the whole transaction, reversing
            // changes made in the transaction, even those that succeeded.
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    public function moveSummaryReport($params)
    {
        try {
            $downloadDirectory = realpath(DOWNLOADS_FOLDER);
            $pathComponents = ['reports', $params['shipmentCode']];
            $pathname = Application_Service_Common::buildSafePath($downloadDirectory, $pathComponents);
            $fileName = Application_Service_Common::cleanFileName($params['shipmentCode'] . '-summary.pdf');

            $from = $this->tempUploadDirectory . DIRECTORY_SEPARATOR . 'replace-report' . DIRECTORY_SEPARATOR . $fileName;
            $to = $pathname . DIRECTORY_SEPARATOR . $fileName;

            // Ensure destination directory exists
            if (!file_exists($pathname)) {
                if (!mkdir($pathname, 0777, true)) {
                    Pt_Commons_LoggerUtility::logError("Could not create directory: {$pathname}");
                    return 'permission-issue';
                }
            }

            if (file_exists($from)) {
                if (is_file($from)) {
                    if (copy($from, $to)) {
                        if (!unlink($from)) {
                            Pt_Commons_LoggerUtility::logWarning("Could not remove temp file: {$from}");
                        }
                        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
                        $shipmentId = $db->fetchOne($db->select()->from('shipment', ['shipment_id'])->where('shipment_code = ?', $params['shipmentCode']));
                        Application_Model_DbTable_AuditLog::record('Replaced summary report - ' . $params['shipmentCode'], 'shipment', [
                            'entity' => ['type' => 'shipment', 'id' => $shipmentId ?: null, 'label' => $params['shipmentCode']],
                            'facts' => ['File' => $fileName],
                            'important' => true,
                            'reason' => 'Replaces the summary report participants download',
                        ]);
                        return 1;
                    } else {
                        Pt_Commons_LoggerUtility::logError("File not copied from {$from} to {$to}");
                        return 'permission-issue';
                    }
                } else {
                    Pt_Commons_LoggerUtility::logError("{$from} is not a valid file");
                    return 'format-wrong';
                }
            } else {
                Pt_Commons_LoggerUtility::logError("File not found at {$from}");
                return 'file-not-found';
            }
        } catch (Exception $e) {
            // If any of the queries failed and threw an exception,
            // we want to roll back the whole transaction, reversing
            // changes made in the transaction, even those that succeeded.
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            return 'system-error';
        }
    }

    public function getFinalizedShipmentReportByDmId($dmId)
    {
        $shipmentDb = new Application_Model_DbTable_Shipments();
        return $shipmentDb->fetchFinalizedShipmentReportByDmId($dmId);
    }

    /**
     * Get button states for a shipment based on milestone timestamps.
     *
     * Returns an array with milestone states, display status, and button enable/disable flags.
     * Use this function in any view that needs to show shipment action buttons.
     *
     * @param array $shipment Shipment data with evaluated_at, reports_generated_at, finalized_at, shipment_status, updated_on_admin
     * @return array Button states including:
     *   - isEvaluated, hasReportsGenerated, isFinalized, isEphemeral: bool milestone/state flags
     *   - displayStatus: string - Status text (Evaluated, Reports Generated, Finalized, or raw status)
     *   - evaluateButtonText: string - "Evaluate" or "Re-Evaluate"
     *   - viewEnabled, evaluateEnabled, generateReportsEnabled, finalizeEnabled: bool button flags
     */
    /**
     * The button that opens a PT survey's shipments panel on the Evaluate,
     * Generate Reports and Finalize listings. The panel holds every shipment
     * action, so the label says what the button opens. It carries both labels
     * and CSS shows one: the page JS adds .is-open while the panel is open.
     *
     * @param string $onclick JS call that toggles the panel, built from trusted ids only
     */
    public static function shipmentsToggleHtml(string $onclick): string
    {
        return '<a class="btn btn-primary btn-xs shipments-toggle" href="javascript:void(0);" onclick="'
            . htmlspecialchars($onclick, ENT_QUOTES, 'UTF-8') . '">'
            . '<span class="when-closed"><i class="icon-chevron-down" aria-hidden="true"></i> '
            . Pt_Commons_TranslateUtility::htmlTranslate('View Shipments') . '</span>'
            . '<span class="when-open"><i class="icon-chevron-up" aria-hidden="true"></i> '
            . Pt_Commons_TranslateUtility::htmlTranslate('Hide Shipments') . '</span></a>';
    }

    /**
     * The Cancel or Stop button for the job queued or running for a shipment. It
     * sits in the Shipment Status cell, under the job it acts on. Cancel removes a
     * job that still waits in the queue. Stop ends a report job that a worker has
     * picked up. A running evaluation gets no button: stopping it would leave
     * half-updated scores.
     *
     * The button names its job: kind, id, state and run (the request time, because
     * report rows are reused). shipment-run-status.js compares that with the job
     * the server reports. It switches a queued report job's button to Stop when the
     * job starts, using the Stop label and question carried here. It redraws the
     * row when the job changed or ended. The server refuses a cancel whose job no
     * longer matches, so the confirmed question always fits.
     */
    public static function cancelJobButtonHtml(int $shipmentId, string $shipmentCode, string $encodedShipmentId): string
    {
        $job = Application_Service_Evaluation::activeShipmentJob($shipmentId);
        if ($job === null) {
            return '';
        }
        $running = $job['state'] === 'running';
        $runningQuestion = '';
        if ($job['kind'] === 'evaluation') {
            if ($running) {
                return '';
            }
            $queuedQuestion = Pt_Commons_TranslateUtility::safeTranslate('Remove the evaluation of shipment %s from the queue?');
        } elseif ($job['reportType'] === 'finalized') {
            $runningQuestion = Pt_Commons_TranslateUtility::safeTranslate('Stop finalizing shipment %s? It stays unfinalized.');
            $queuedQuestion = Pt_Commons_TranslateUtility::safeTranslate('Remove the finalization of shipment %s from the queue?');
        } else {
            $runningQuestion = Pt_Commons_TranslateUtility::safeTranslate('Stop generating reports for shipment %s? You can generate them again later.');
            $queuedQuestion = Pt_Commons_TranslateUtility::safeTranslate('Remove the report generation for shipment %s from the queue?');
        }
        $stopLabel = Pt_Commons_TranslateUtility::safeTranslate('Stop');
        $attrs = [
            'class' => 'rf-btn is-cancel run-status-cancel',
            'href' => 'javascript:void(0)',
            'data-sid' => $encodedShipmentId,
            'data-kind' => $job['kind'],
            'data-job-id' => (string) $job['id'],
            'data-state' => $job['state'],
            'data-run' => $job['run'],
            'data-confirm' => sprintf($running ? $runningQuestion : $queuedQuestion, $shipmentCode),
            'onclick' => 'cancelShipmentJob(this)',
        ];
        if (!$running && $runningQuestion !== '') {
            $attrs['data-confirm-running'] = sprintf($runningQuestion, $shipmentCode);
            $attrs['data-label-running'] = $stopLabel;
        }
        $html = '<a';
        foreach ($attrs as $name => $value) {
            $html .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
        }

        return $html . '><i class="' . ($running ? 'icon-stop' : 'icon-remove') . '" aria-hidden="true"></i> <span class="run-status-cancel-label">'
            . htmlspecialchars($running ? $stopLabel : Pt_Commons_TranslateUtility::safeTranslate('Cancel'), ENT_QUOTES, 'UTF-8') . '</span></a>';
    }

    /**
     * The Shipment Status cell on the Evaluate, Distribution and Finalize listings.
     *
     * A shipment that is queued or being processed gets a hook for
     * public/js/shipment-run-status.js, which polls the report job and shows live
     * progress ("Generating · 37% (480/1,309)"), then refreshes the row when the run
     * ends. The labels travel as data attributes so the script needs no page setup.
     */
    public static function statusCellHtml(array $shipment, string $label): string
    {
        $status = (string) ($shipment['shipment_status'] ?? $shipment['status'] ?? '');
        $translator = Zend_Registry::get('translate');
        if (empty($shipment['shipment_id'])) {
            return htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
        }
        // The Cancel or Stop button goes under the job it acts on.
        $control = '';
        if (in_array($status, SHIPMENT_EPHEMERAL_STATUSES, true)) {
            $button = self::cancelJobButtonHtml((int) $shipment['shipment_id'], (string) ($shipment['shipment_code'] ?? ''), base64_encode((string) $shipment['shipment_id']));
            $control = $button !== '' ? '<div class="run-status-control">' . $button . '</div>' : '';
        }
        if (!in_array($status, ['queued', 'processing'], true)) {
            return htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ($control !== '' ? $control : self::lastRunFailedHtml($shipment));
        }

        // Name the job, so a queued evaluation does not read like queued reports.
        // The live poller takes over the label once a report run starts.
        $job = Application_Service_Evaluation::activeShipmentJob((int) $shipment['shipment_id']);
        if ($job !== null && $job['kind'] === 'evaluation') {
            $label = $job['state'] === 'running' ? $translator->_('Evaluating') : $translator->_('Queued for evaluation');
        }
        $escapedLabel = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');

        $attrs = [
            'class' => 'shipment-run-status',
            'data-run-sid' => base64_encode((string) $shipment['shipment_id']),
            'data-label-queued' => $translator->_('Queued'),
            'data-label-generating' => $translator->_('Generating'),
            'data-label-finalizing' => $translator->_('Finalizing'),
            'data-label-evaluating' => $translator->_('Evaluating'),
        ];
        $html = '<span';
        foreach ($attrs as $name => $value) {
            $html .= ' ' . $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '"';
        }

        return $html . '>' . $escapedLabel . '</span>' . $control;
    }

    /**
     * A badge under the status when the shipment's most recent evaluation or report
     * run failed and nothing has succeeded since. The stored error shows on hover.
     */
    private static function lastRunFailedHtml(array $shipment): string
    {
        $shipmentId = (int) $shipment['shipment_id'];
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $translator = Zend_Registry::get('translate');
        $evaluatedAt = (string) ($shipment['evaluated_at'] ?? '');
        if ($evaluatedAt === '') {
            $evaluatedAt = (string) $db->fetchOne($db->select()->from('shipment', ['evaluated_at'])->where('shipment_id = ?', $shipmentId));
        }

        $badge = static fn (string $text, string $title): string => '<br><span class="run-failed-badge" title="'
            . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '"><i class="icon-warning-sign" aria-hidden="true"></i> '
            . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</span>';

        $evaluation = $db->fetchRow(
            $db->select()->from('scheduled_jobs', ['status', 'completed_on'])
                ->where(Application_Service_Evaluation::evaluationJobCondition($db, $shipmentId))
                ->where("status IN ('completed', 'failed')")
                ->order('job_id DESC')
                ->limit(1)
        );
        if ($evaluation && $evaluation['status'] === 'failed' && ($evaluatedAt === '' || (string) $evaluation['completed_on'] > $evaluatedAt)) {
            return $badge($translator->_('Evaluation failed'), $translator->_('The last evaluation stopped with an error. Evaluate the shipment again. Job Tracking shows the details.'));
        }

        $report = $db->fetchRow(
            $db->select()->from('queue_report_generation', ['status', 'report_type', 'error_message', 'completed_at'])
                ->where('shipment_id = ?', $shipmentId)
                ->where("status IN ('reports generated', 'finalized', 'failed')")
                ->order(new Zend_Db_Expr('COALESCE(completed_at, last_updated_on) DESC'))
                ->limit(1)
        );
        // A later evaluation clears the reports, so an older report failure no longer applies.
        if ($report && $report['status'] === 'failed' && ($evaluatedAt === '' || (string) $report['completed_at'] > $evaluatedAt)) {
            $text = $report['report_type'] === 'finalized' ? $translator->_('Finalization failed') : $translator->_('Report generation failed');
            $reason = trim((string) $report['error_message']);
            return $badge($text, $reason !== '' ? $reason : $translator->_('The last report job stopped with an error. Job Tracking shows the details.'));
        }

        return '';
    }

    public static function getShipmentButtonStates(array $shipment): array
    {
        // Determine milestone states from timestamps
        $isEvaluated = !empty($shipment['evaluated_at']);
        $translator = Zend_Registry::get('translate');

        $hasReportsGenerated = !empty($shipment['reports_generated_at']);
        $isFinalized = !empty($shipment['finalized_at']);

        // Get shipment status (handle both 'shipment_status' and 'status' column names)
        $shipmentStatus = $shipment['shipment_status'] ?? $shipment['status'] ?? '';

        // Check if status is ephemeral (temporary processing state)
        $isEphemeral = in_array($shipmentStatus, SHIPMENT_EPHEMERAL_STATUSES);

        // Derive display status from milestone timestamps
        if (!$isEphemeral && $isFinalized) {
            $displayStatus = $translator->_('Finalized');
        } elseif (!$isEphemeral && $hasReportsGenerated) {
            $displayStatus = $translator->_('Reports Generated');
        } elseif (!$isEphemeral && $isEvaluated) {
            $displayStatus = $translator->_('Evaluated');
        } else {
            $displayStatus = ucfirst($shipmentStatus);
        }

        // Button text based on evaluated_at timestamp
        $evaluateButtonText = $isEvaluated ? $translator->_('Re-Evaluate') : $translator->_('Evaluate');

        // Determine button enable/disable states based on milestones:
        // - evaluated_at blank: only Evaluate enabled
        // - evaluated_at set, reports_generated_at blank: Re-Evaluate, View, Generate Reports enabled
        // - reports_generated_at set: Re-Evaluate, View, Generate Reports, Finalize enabled
        // - finalized_at set: only View enabled
        if ($isFinalized) {
            $viewEnabled = true;
            $evaluateEnabled = false;
            $generateReportsEnabled = false;
            $finalizeEnabled = false;
        } elseif ($hasReportsGenerated) {
            $viewEnabled = true;
            $evaluateEnabled = true;
            $generateReportsEnabled = true;
            $finalizeEnabled = true;
        } elseif ($isEvaluated) {
            $viewEnabled = true;
            $evaluateEnabled = true;
            $generateReportsEnabled = true;
            $finalizeEnabled = false;
        } else {
            $viewEnabled = true;
            $evaluateEnabled = true;
            $generateReportsEnabled = false;
            $finalizeEnabled = false;
        }

        // A job is queued or running. Evaluate and Generate stay clickable: the server
        // finds the job and asks whether to replace it (Evaluation::busyAnswer()), so a
        // status left behind by a job that died no longer locks the shipment. Results
        // are being rewritten and Finalize would publish them, so both wait.
        $busyReason = '';
        if ($isEphemeral) {
            $viewEnabled = false;
            $evaluateEnabled = !$isFinalized;
            $generateReportsEnabled = $isEvaluated && !$isFinalized;
            $finalizeEnabled = false;
            $busyReason = $translator->_('Wait until the current job finishes, or cancel it.');
        }

        // Override: a shipment that promises participants a feedback form cannot be
        // finalized until that form exists. Finalizing is what opens the feedback
        // window, so an empty form would strand participants on a blank page.
        $awaitingFeedbackForm = false;
        if (!$isFinalized && !empty($shipment['shipment_id'])) {
            $awaitingFeedbackForm = Application_Service_FeedBack::isAwaitingFeedbackForm($shipment['shipment_id']);
            if ($awaitingFeedbackForm) {
                $finalizeEnabled = false;
            }
        }

        return [
            'isEvaluated' => $isEvaluated,
            'hasReportsGenerated' => $hasReportsGenerated,
            'isFinalized' => $isFinalized,
            'isEphemeral' => $isEphemeral,
            'displayStatus' => $displayStatus,
            'evaluateButtonText' => $evaluateButtonText,
            'viewEnabled' => $viewEnabled,
            'evaluateEnabled' => $evaluateEnabled,
            'generateReportsEnabled' => $generateReportsEnabled,
            'finalizeEnabled' => $finalizeEnabled,
            'awaitingFeedbackForm' => $awaitingFeedbackForm,
            'finalizeBlockedReason' => $awaitingFeedbackForm
                ? $translator->_('This shipment collects participant feedback but no feedback form has been created yet. Create the feedback form before finalizing.')
                : $busyReason,
        ];
    }

    /**
     * Participation & outcome breakdown for a single shipment.
     *
     * Returns a flat associative array of counts (plus derived rates and the
     * not-tested reason breakdown) suitable for a stats popup / expand row.
     *
     * NOTE on semantics — the raw columns are misleading and must NOT be used
     * directly:
     *   - final_result = 2 ("Fail") is auto-stamped on non-responders too, so
     *     "failed" is scoped to participants who actually responded & tested.
     *   - final_result = 3 ("Excluded") likewise covers auto-excluded
     *     non-responders; "excluded" here uses the explicit is_excluded flag.
     *   - response_status is the reliable signal of what the participant did:
     *     responded / late / nottested / noresponse / draft, and late_submitted /
     *     late_rejected for a late submission awaiting approval or rejected. Those
     *     two came back to us, so they count as responded and tested.
     *
     * The participation funnel is a clean partition:
     *   enrolled  = responded + not_responded
     *   responded = tested + unable_to_test
     *   tested    = passed + failed + not_scored + awaiting_eval
     *
     * "not_scored" is a response that arrived and was tested but cannot be scored --
     * the submission was incomplete (missing test kit name / expiry / lot number, no
     * algorithm reported) or arrived late, so evaluation set is_excluded. It is NOT
     * "awaiting_eval": no future evaluation run will ever score it. Keeping the two
     * apart matters because they were previously merged into a single residual, which
     * reported hundreds of permanently-unscorable responses as pending work.
     *
     * "excluded" is the is_excluded flag and cuts across the partition:
     *   excluded = excluded_no_response + excluded_unable_to_test + excluded_not_evaluable
     *
     * @param int $shipmentId
     * @return array
     */
    public static function getShipmentParticipationStats($shipmentId, bool $useCache = true): array
    {
        // The counts are constant for a shipment within a single request/run (report
        // generation is read-only and runs after evaluation is frozen), so memoize by
        // shipment id. Pass $useCache = false to force a re-read after a mutation.
        static $cache = [];
        $shipmentId = (int) $shipmentId;
        if ($useCache && isset($cache[$shipmentId])) {
            return $cache[$shipmentId];
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $sql = 'SELECT
                COUNT(*) AS enrolled,
                SUM(' . Application_Service_Evaluation::sqlResponseSubmitted('') . ") AS responded,
                SUM(response_status = 'nottested' OR is_pt_test_not_performed = 'yes') AS unable_to_test,
                SUM(" . Application_Service_Evaluation::sqlResponseSubmitted('') . " AND response_status <> 'nottested'
                    AND (is_pt_test_not_performed IS NULL OR is_pt_test_not_performed <> 'yes')) AS tested,
                SUM(" . Application_Service_Evaluation::sqlScoredAs(1, '') . ') AS passed,
                SUM(' . Application_Service_Evaluation::sqlScoredAs(2, '') . " AND response_status IN ('responded','late')) AS failed,
                SUM((shipment_score + documentation_score) = 100
                    AND response_status IN ('responded','late')
                    AND NOT " . Application_Service_Evaluation::sqlPendingLateSubmission('') . ") AS scored_full,
                SUM(is_excluded = 'yes') AS excluded,
                -- The three reasons a participant lands in `excluded`. Disjoint and exhaustive:
                -- never responded / responded but could not test / responded and tested but the
                -- submission could not be scored (missing test kit details, algorithm not
                -- reported, late). The third is derived rather than flagged, because is_excluded
                -- is set from many sites across the scheme models and none of them record why.
                SUM(is_excluded = 'yes'
                    AND NOT " . Application_Service_Evaluation::sqlResponseSubmitted('') . ") AS excluded_no_response,
                SUM(is_excluded = 'yes'
                    AND " . Application_Service_Evaluation::sqlResponseSubmitted('') . "
                    AND (response_status = 'nottested' OR is_pt_test_not_performed = 'yes')) AS excluded_unable_to_test,
                SUM(is_excluded = 'yes'
                    AND " . Application_Service_Evaluation::sqlResponseSubmitted('') . " AND response_status <> 'nottested'
                    AND (is_pt_test_not_performed IS NULL OR is_pt_test_not_performed <> 'yes')) AS excluded_not_evaluable,
                SUM(response_status IN ('late', 'late_submitted', 'late_rejected') OR is_response_late = 'yes') AS late_responses,
                SUM(individual_report_downloaded_on IS NOT NULL) AS reports_downloaded
            FROM shipment_participant_map
            WHERE shipment_id = ?";

        $row = $db->fetchRow($sql, [$shipmentId]) ?: [];

        $enrolled       = (int) ($row['enrolled'] ?? 0);
        $responded      = (int) ($row['responded'] ?? 0);
        $unableToTest   = (int) ($row['unable_to_test'] ?? 0);
        $tested         = (int) ($row['tested'] ?? 0);
        $passed         = (int) ($row['passed'] ?? 0);
        $failed         = (int) ($row['failed'] ?? 0);
        $scoredFull     = (int) ($row['scored_full'] ?? 0);
        $excluded       = (int) ($row['excluded'] ?? 0);
        $excNoResponse  = (int) ($row['excluded_no_response'] ?? 0);
        $excUnable      = (int) ($row['excluded_unable_to_test'] ?? 0);
        $excNotEvaluable = (int) ($row['excluded_not_evaluable'] ?? 0);
        $lateResponses  = (int) ($row['late_responses'] ?? 0);
        $reportsDownloaded = (int) ($row['reports_downloaded'] ?? 0);

        $notResponded = max(0, $enrolled - $responded);
        // A tested response that evaluation excluded can never be scored, so it must not sit
        // in the "still to be evaluated" residual -- otherwise the same participants surface
        // under two contradictory labels on every report surface that reads these counts.
        $notScored    = $excNotEvaluable;
        $awaitingEval = max(0, $tested - $passed - $failed - $notScored);

        $responseRate = $enrolled > 0 ? round(($responded / $enrolled) * 100, 1) : 0.0;
        $passRate     = $tested > 0 ? round(($passed / $tested) * 100, 1) : 0.0;

        $cache[$shipmentId] = [
            'enrolled'          => $enrolled,
            'responded'         => $responded,
            'not_responded'     => $notResponded,
            'unable_to_test'    => $unableToTest,
            'tested'            => $tested,
            'passed'            => $passed,
            'failed'            => $failed,
            'scored_full'       => $scoredFull,
            'not_scored'        => $notScored,
            'awaiting_eval'     => $awaitingEval,
            'excluded'          => $excluded,
            'excluded_no_response'   => $excNoResponse,
            'excluded_unable_to_test' => $excUnable,
            'excluded_not_evaluable' => $excNotEvaluable,
            'late_responses'    => $lateResponses,
            'reports_downloaded' => $reportsDownloaded,
            'response_rate'     => $responseRate,
            'pass_rate'         => $passRate,
        ];

        return $cache[$shipmentId];
    }

    public static function getShipmentAttributes($sid, $value = '')
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sQuery = $db->select()->from(['s' => 'shipment'], ['shipment_attributes', 'scheme_type'])
            ->where('s.shipment_id = ?', $sid);
        $result = $db->fetchRow($sQuery);
        $shipmentAttributes = [];
        if (!empty($result['shipment_attributes'])) {
            $shipmentAttributes = Pt_Commons_JsonUtility::safeDecode($result['shipment_attributes']);
        }
        if ($value != '') {
            return isset($shipmentAttributes[$value])
                ? $shipmentAttributes[$value]
                : (Pt_Commons_SchemeConfig::get($result['scheme_type'] . $value) ?? null);
        } else {
            return isset($shipmentAttributes['reportVersion'])
                ? $shipmentAttributes['reportVersion']
                : (Pt_Commons_SchemeConfig::get($result['scheme_type'] . 'reportVersion') ?? null);
        }
    }
}
