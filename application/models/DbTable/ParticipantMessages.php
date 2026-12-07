<?php

class Application_Model_DbTable_ParticipantMessages extends Zend_Db_Table_Abstract
{
    protected $_name = 'participant_messages';
    protected $_primary = 'id';

    /** File types a participant may attach to a message: documents and images. */
    public const ATTACHMENT_EXTENSIONS = [...Pt_Commons_Upload::DOCUMENTS, ...Pt_Commons_Upload::IMAGES];

    /** Where message attachments are stored: outside the web root. */
    public static function attachmentFolder(): string
    {
        return DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'mail-attachments';
    }

    /**
     * Download links for a message's attachments. attached_file holds a JSON
     * list of stored names. Older messages kept theirs under public/uploads,
     * newer ones under downloads/, so both are looked up. Only allowed types
     * are linked, and only through signed /dl/ links.
     */
    public static function attachmentLinks(?string $attachedFile): string
    {
        $names = json_decode((string) $attachedFile, true);
        if (!is_array($names)) {
            $names = trim((string) $attachedFile) !== '' ? [(string) $attachedFile] : [];
        }
        $folders = [self::attachmentFolder(), UPLOAD_PATH . DIRECTORY_SEPARATOR . 'mail-attachments'];
        $links = [];
        foreach ($names as $i => $name) {
            $name = basename((string) $name);
            if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::ATTACHMENT_EXTENSIONS, true)) {
                continue;
            }
            foreach ($folders as $folder) {
                $path = $folder . DIRECTORY_SEPARATOR . $name;
                if (is_file($path)) {
                    $label = Pt_Commons_TranslateUtility::htmlTranslate('File') . ' ' . ($i + 1) . ' (' . strtoupper(pathinfo($name, PATHINFO_EXTENSION)) . ')';
                    $links[] = '<a href="' . htmlspecialchars(Pt_Commons_SignedDownload::url($path), ENT_QUOTES, 'UTF-8') . '" target="_blank">'
                        . '<i class="icon-paper-clip" aria-hidden="true"></i> ' . $label . '</a>';
                    break;
                }
            }
        }
        return $links ? implode('<br>', $links) : '<span style="color:#b3bcc7;">&ndash;</span>';
    }

    public function addParticipantMessage($params)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $common = new Application_Service_Common();
        $loggedUser = new Zend_Session_Namespace('loggedUser');
        $partcipant_id = $loggedUser->partcipant_id;
        $fromMail = $loggedUser->primary_email;
        $fromName = trim($loggedUser->first_name . ' ' . $loggedUser->last_name);
        $files = [];
        $attachedFiles = [];

        if (isset($params['subject']) && $params['subject'] != '') {
            // primary_email is often a login ID, not a mailbox. Use the address the
            // DM typed on the form, else the best one on file, so admins can reply.
            // A typo must be corrected, not silently swapped for a stored address.
            $typed = trim((string) ($params['replyEmail'] ?? ''));
            $replyTo = $typed !== ''
                ? Application_Service_Common::validateEmail($typed)
                : (new Application_Service_ParticipantMessages())->getReplyEmailForDm($partcipant_id);
            if (!$replyTo) {
                return ['status' => 'invalid-email'];
            }
            // Keep a typed address on file, but only to fill a blank secondary email or
            // replace one already flagged unusable; never clobber a working list or
            // reset the status of an address that has bounced.
            $secondary = $db->fetchRow($db->select()->from('data_manager', ['secondary_email', 'secondary_email_status'])->where('dm_id = ?', $partcipant_id));
            $storedSecondary = trim((string) ($secondary['secondary_email'] ?? ''));
            $secondaryUnusable = in_array($secondary['secondary_email_status'] ?? '', ['login_only', 'hard_bounce', 'invalid_syntax', 'invalid_domain'], true);
            if (strcasecmp($replyTo, (string) $fromMail) !== 0
                && ($storedSecondary === '' || ($secondaryUnusable && strcasecmp($replyTo, $storedSecondary) !== 0))) {
                $db->update('data_manager', [
                    'secondary_email' => $replyTo,
                    'secondary_email_status' => 'unknown',
                ], $db->quoteInto('dm_id = ?', $partcipant_id));
            }

            // Attachments are kept outside the web root and served only through
            // signed /dl/ links. Every file is checked before any is saved, so a
            // refused file means nothing is stored and nothing is sent.
            $uploads = [];
            foreach (array_keys((array) ($_FILES['attachment']['name'] ?? [])) as $key) {
                $file = Pt_Commons_Upload::fromFiles('attachment', $key);
                if ($file === null) {
                    continue;
                }
                if (Pt_Commons_Upload::check($file, self::ATTACHMENT_EXTENSIONS) !== null) {
                    return ['status' => 'invalid-attachment'];
                }
                $uploads[] = $file;
            }
            foreach ($uploads as $file) {
                $stored = Pt_Commons_Upload::store($file, self::attachmentFolder(), self::ATTACHMENT_EXTENSIONS);
                if ($stored !== null) {
                    $files[] = $stored;
                    $attachedFiles[] = self::attachmentFolder() . DIRECTORY_SEPARATOR . $stored;
                }
            }

            $data = [
                'participant_id' => $partcipant_id,
                'subject' => $params['subject'],
                'message' => $params['message'],
                'status' => 'pending',
                'attached_file' => (!empty($files)) ? json_encode($files) : null,
                'created_at' => new Zend_Db_Expr('now()'),
            ];

            $db->insert('participant_messages', $data);
            $e = fn ($v) => htmlspecialchars(trim((string) $v), ENT_QUOTES, 'UTF-8');
            $subject = $params['subject'];
            $labIds = $db->fetchCol(
                $db->select()->from(['pmm' => 'participant_manager_map'], [])
                    ->join(['p' => 'participant'], 'p.participant_id = pmm.participant_id', ['unique_identifier'])
                    ->where('pmm.dm_id = ?', $partcipant_id)
            );

            $message = '<p style="padding:10px 12px;background:#eef5ff;border-left:4px solid #2a6ebb;">'
                . 'To respond, reply to this email or write to '
                . '<a href="mailto:' . $e($replyTo) . '?subject=' . rawurlencode('Re: ' . $subject) . '"><strong>' . $e($replyTo) . '</strong></a>'
                . '</p>';
            $message .= 'From : ' . $e($fromName) . '<br/>';
            $message .= 'Login : ' . $e($fromMail) . '<br/>';
            if (!empty($labIds)) {
                $message .= 'Lab ID(s) : ' . $e(implode(', ', $labIds)) . '<br/>';
            }
            $message .= 'Subject : ' . $e($subject) . '<br/><br/>';
            $message .= nl2br($e($params['message']));

            $toMail = Application_Service_Common::getConfig('admin_email');
            $queued = $common->insertTempMail($toMail, null, null, $subject, $message, $fromMail, $fromName, $attachedFiles, $replyTo);
            return ['status' => $queued ? 'success' : 'failure'];
        }
    }

    public function getParticipantMessage($parameters)
    {

        /* Array of database columns which should be read and sent back to DataTables. Use a space where
         * you want to insert a non-database field (for example a counter or static image)
         */

        // Searched columns. pm. qualifies them because data_manager also has a status column.
        $aColumns = ["CONCAT_WS(' ', dm.first_name, dm.last_name)", 'pm.subject', 'pm.message', "DATE_FORMAT(pm.created_at,'%d-%b-%Y')", 'pm.attached_file'];
        // Sort columns, in the grid's display order: participant, subject, message, created at, attachments.
        $orderColumns = [null, 'pm.subject', 'pm.message', 'pm.created_at', null];

        $sIndexColumn = $this->_primary;

        $sQuery = $this->getAdapter()->select()
            ->from(['pm' => $this->_name]) // Main table
            // participant_id holds the sending data manager's dm_id. A left join keeps
            // messages whose sender has since been removed.
            ->joinLeft(['dm' => 'data_manager'], 'pm.participant_id = dm.dm_id', ['first_name', 'last_name']);

        Pt_Commons_DataTable::applySearch($sQuery, $parameters, $aColumns);

        Pt_Commons_DataTable::applyOrder($sQuery, $parameters, $orderColumns);

        Pt_Commons_DataTable::applyPaging($sQuery, $parameters);

        $rResult = $this->getAdapter()->fetchAll($sQuery);

        $iFilteredTotal = Pt_Commons_DataTable::countRows($sQuery);

        /* Total data set length */
        $sQuery = $this->getAdapter()->select()->from($this->_name, new Zend_Db_Expr("COUNT('" . $sIndexColumn . "')"));
        $aResultTotal = $this->getAdapter()->fetchCol($sQuery);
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

        foreach ($rResult as $aRow) {
            // Check if first_name or last_name is missing and set default if necessary
            $firstName = isset($aRow['first_name']) ? $aRow['first_name'] : '';
            $lastName = isset($aRow['last_name']) ? $aRow['last_name'] : '';

            // Concatenate first and last name for participant name
            $participantName = ucwords($firstName . ' ' . $lastName);

            $row = [];
            $row[] = self::escapeCell($participantName);
            $row[] = self::escapeCell(ucwords($aRow['subject']));
            $row[] = self::escapeCell(ucwords($aRow['message']));
            $row[] = Pt_Commons_DateUtility::humanReadableDateFormat($aRow['created_at']);
            $row[] = self::attachmentLinks($aRow['attached_file'] ?? null);
            $output['aaData'][] = $row;
        }

        // Add this code block for debugging and safe JSON encoding
        header('Content-Type: application/json'); // Set the response type to JSON

        try {
            $json = json_encode($output); // Encode the output array to JSON
            if ($json === false) {
                // JSON encoding error
                echo json_last_error_msg(); // Print error details
                exit;
            }
            echo $json; // Send the JSON response to the client
        } catch (Exception $e) {
            // Handle unexpected exceptions
            echo json_encode(['error' => $e->getMessage()]);
        }
        exit; // Ensure no additional output is sent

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
