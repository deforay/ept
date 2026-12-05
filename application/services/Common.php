<?php

use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\Filesystem\Filesystem;

class Application_Service_Common
{
    public const MAIL_FAILURE_REASON_MAX = 1000;

    protected $db;

    /** @var Zend_Translate */
    protected $translator;

    public function __construct()
    {
        $this->translator = Zend_Registry::get('translate');
        $this->db = Zend_Db_Table_Abstract::getDefaultAdapter();
    }

    /**
     * The dm_id that a report query should be narrowed to, or null for no narrowing.
     *
     * `datamanagers` and `administrators` are independent session namespaces and can
     * both be live in one browser, so a participant login left open used to silently
     * filter the admin report grids down to that one data manager's labs — with no
     * indication on screen, and next to sibling pages that were never narrowed.
     *
     * Narrowing is therefore dropped only when an admin session is driving a request
     * inside the admin-gated areas (/admin, /reports). Impersonation browses
     * /participant/*, so it keeps the impersonated dm_id's scope; and the handful of
     * ungated controllers under /reports stay narrowed for anyone without an admin
     * session.
     */
    public static function getScopedDmId(): ?int
    {
        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        $dmId = (int) ($authNameSpace->dm_id ?? 0);
        if ($dmId <= 0) {
            return null;
        }

        $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if (preg_match('#^/(admin|reports)(/|$)#i', $path)) {
            $adminNameSpace = new Zend_Session_Namespace('administrators');
            if (!empty($adminNameSpace->admin_id)) {
                return null;
            }
        }

        return $dmId;
    }

    /**
     * Limits a participant-only query to the labs of the data manager in session.
     * With no data manager in session, the query returns no rows.
     *
     * Use this only where admin pages never run the query. Queries shared with
     * admin pages use getScopedDmId(), where no data manager means every lab.
     */
    public static function scopeToSessionDataManager(Zend_Db_Select $select, string $participantColumn = 'p.participant_id'): Zend_Db_Select
    {
        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        $dmId = (int) ($authNameSpace->dm_id ?? 0);
        if ($dmId <= 0) {
            return $select->where('1 = 0');
        }

        return $select->join(['pmm' => 'participant_manager_map'], "pmm.participant_id = $participantColumn", [])
            ->where('pmm.dm_id = ?', $dmId);
    }

    public static function isDateValid($date): bool
    {
        $date = trim($date ?? '');

        if (empty($date) || 'undefined' === $date || 'null' === $date || '0000-00-00' === $date) {
            $response = false;
        } else {
            // Same parser as DateTimeImmutable, but reports problems instead of throwing
            $parsed = date_parse($date);
            $response = empty($parsed['warning_count']) && empty($parsed['error_count']);
        }

        return $response;
    }

    public static function isoDateFormat($date, $includeTime = false)
    {
        return Pt_Commons_DateUtility::isoDateFormat($date, $includeTime);
    }

    // Returns the given date in d-M-Y format
    // (with or without time depending on the $includeTime parameter)
    public static function humanReadableDateFormat($date, $includeTime = false, $format = 'd-M-Y')
    {
        return Pt_Commons_DateUtility::humanReadableDateFormat($date, $includeTime, $format);
    }

    public static function getDateTime($returnFormat = 'Y-m-d H:i:s')
    {
        return Pt_Commons_DateUtility::getDateTime($returnFormat);
    }
    public static function generateRandomString($length = 32): string
    {
        return Pt_Commons_MiscUtility::generateRandomString($length);
    }

    public static function generateRandomNumber(int $length = 8): string
    {
        $result = '';
        for ($i = 0; $i < $length; $i++) {
            $result .= random_int(0, 9);
        }
        return $result;
    }

    /**
     * The web inbox of the dev mail trap, when email.devTrapDsn routes mail to
     * a catcher such as Mailpit. Null on a real instance (no trap) and when the
     * trap is set to block mail. email.devTrapWebUrl overrides the address;
     * otherwise it is the DSN's host on Mailpit's default web port, 8025.
     */
    public static function mailTrapWebUrl(): ?string
    {
        $conf = new Zend_Config_Ini(APPLICATION_PATH . '/configs/application.ini', APPLICATION_ENV);
        $dsn = trim((string) ($conf->email->devTrapDsn ?? ''));
        $parts = $dsn !== '' ? parse_url($dsn) : false;
        if (!$parts || ($parts['scheme'] ?? '') !== 'smtp' || empty($parts['host'])) {
            return null;
        }
        $webUrl = trim((string) ($conf->email->devTrapWebUrl ?? ''));
        return rtrim($webUrl !== '' ? $webUrl : "http://{$parts['host']}:8025", '/');
    }

    /**
     * Link to one trapped message in Mailpit, found by its Message-ID. Mailpit
     * stores a message a moment after accepting it, so the lookup retries
     * briefly. If Mailpit still has not stored it, or its API cannot be
     * reached, this returns a search link instead, which finds the message
     * once it is stored.
     */
    public static function mailTrapMessageUrl(string $webUrl, string $messageId): string
    {
        $query = 'message-id:' . trim($messageId, '<> ');
        $context = stream_context_create(['http' => ['timeout' => 1]]);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $json = @file_get_contents($webUrl . '/api/v1/search?' . http_build_query(['query' => $query, 'limit' => 1]), false, $context);
            $id = json_decode((string) $json, true)['messages'][0]['ID'] ?? null;
            if (is_string($id) && $id !== '') {
                return $webUrl . '/view/' . rawurlencode($id);
            }
            usleep(200_000);
        }
        return $webUrl . '/search?' . http_build_query(['q' => $query]);
    }

    /**
     * Build the SMTP transport, with an opt-in dev mail trap.
     *
     * If application.ini sets `email.devTrapDsn` to a parseable smtp:// DSN,
     * outgoing mail is routed there (Mailpit/Mailhog) instead of the real
     * SMTP host — this defends against a cloned prod DB or stale config
     * delivering to real recipients from a dev box. Any other non-empty
     * value for the key blocks sending (returns null). Empty/unset means
     * normal delivery.
     */
    private static function buildSmtpTransport(Zend_Config_Ini $conf): ?Zend_Mail_Transport_Smtp
    {
        $devTrapDsn = trim((string) ($conf->email->devTrapDsn ?? ''));
        if ($devTrapDsn === '') {
            $s = self::getMailSettings();
            if ($s['host'] === '') {
                error_log('Common::buildSmtpTransport(): email.host is empty in application.ini; mail is not configured.');
                return null;
            }
            $smtpCfg = ['port' => (int) ($s['port'] ?: 587)];
            if ($s['username'] !== '') {
                $smtpCfg['auth'] = in_array($s['auth'], ['login', 'plain', 'crammd5'], true) ? $s['auth'] : 'login';
                $smtpCfg['username'] = $s['username'];
                $smtpCfg['password'] = $s['password'];
            }
            $ssl = strtolower($s['ssl']);
            if (in_array($ssl, ['tls', 'starttls', 'ssl'], true)) {
                $smtpCfg['ssl'] = $ssl === 'ssl' ? 'ssl' : 'tls';
            }
            return new Zend_Mail_Transport_Smtp($s['host'], $smtpCfg);
        }

        $parts = parse_url($devTrapDsn);
        if (!$parts || ($parts['scheme'] ?? '') !== 'smtp' || empty($parts['host'])) {
            error_log("Common::buildSmtpTransport(): email.devTrapDsn='{$devTrapDsn}' is not a valid smtp:// DSN; blocking mail.");
            return null;
        }

        $smtpCfg = [];
        if (!empty($parts['port'])) {
            $smtpCfg['port'] = (int) $parts['port'];
        }
        if (!empty($parts['user'])) {
            $smtpCfg['auth'] = 'login';
            $smtpCfg['username'] = urldecode($parts['user']);
            if (!empty($parts['pass'])) {
                $smtpCfg['password'] = urldecode($parts['pass']);
            }
        }
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $qs);
            if (!empty($qs['encryption']) && in_array($qs['encryption'], ['ssl', 'tls'], true)) {
                $smtpCfg['ssl'] = $qs['encryption'];
            }
        }
        return new Zend_Mail_Transport_Smtp($parts['host'], $smtpCfg);
    }

    public function sendMail($to, $cc, $bcc, $subject, $message, $fromMail = null, $fromName = null, $attachments = [])
    {
        // Normalize scalars/arrays to strings for parseRecipients()
        $toStr = is_array($to) ? implode(',', array_values($to)) : (string) $to;
        $ccStr = is_array($cc) ? implode(',', array_values($cc)) : (string) $cc;
        $bccStr = is_array($bcc) ? implode(',', array_values($bcc)) : (string) $bcc;

        $conf = new Zend_Config_Ini(APPLICATION_PATH . '/configs/application.ini', APPLICATION_ENV);
        $smtpTransportObj = self::buildSmtpTransport($conf);
        if ($smtpTransportObj === null) {
            return false;
        }

        $mailSettings = self::getMailSettings();
        $fromMail = $fromMail ?: $mailSettings['fromEmail'];
        $fromName = $fromName ?: ($mailSettings['fromName'] ?: 'ePT System');

        $systemMail = new Zend_Mail();

        $originalMessage = html_entity_decode((string) $message, ENT_QUOTES, 'UTF-8');
        $originalMessage = str_replace(['&nbsp;', '&amp;nbsp;'], '', $originalMessage);

        $systemMail->setSubject((string) $subject);
        $systemMail->setBodyHtml($originalMessage);
        $systemMail->setFrom($fromMail, $fromName);
        $systemMail->setReplyTo($fromMail, $fromName);

        // NEW: unified parsing/validation + dedupe
        $recips = self::parseRecipients(trim($toStr), trim($ccStr) ?: null, trim($bccStr) ?: null);

        if (!empty($recips['invalid'])) {
            Pt_Commons_LoggerUtility::logWarning('Invalid emails in sendMail(): ' . implode(', ', $recips['invalid']));
        }
        if (empty($recips['to'])) {
            Pt_Commons_LoggerUtility::logWarning("sendMail(): no valid 'To' recipients; aborting send.");
            return false;
        }

        foreach ($recips['to'] as $addr) {
            $systemMail->addTo($addr);
        }
        foreach ($recips['cc'] as $addr) {
            $systemMail->addCc($addr);
        }
        foreach ($recips['bcc'] as $addr) {
            $systemMail->addBcc($addr);
        }

        // Attach files if any
        if (!empty($attachments)) {
            foreach ($attachments as $filePath) {
                if (file_exists($filePath)) {
                    $attachment = file_get_contents($filePath);
                    $fileName = basename($filePath);
                    $systemMail->createAttachment(
                        $attachment,
                        Zend_Mime::TYPE_OCTETSTREAM,
                        Zend_Mime::DISPOSITION_ATTACHMENT,
                        Zend_Mime::ENCODING_BASE64,
                        $fileName
                    );
                } else {
                    Pt_Commons_LoggerUtility::logWarning('Attachment file does not exist: ' . $filePath);
                }
            }
        }

        try {
            $systemMail->send($smtpTransportObj);
            return true;
        } catch (Exception $exc) {
            Pt_Commons_LoggerUtility::logError('Mail sending failed: ' . $exc->getMessage(), [
                'file'  => $exc->getFile(),
                'line'  => $exc->getLine(),
                'trace' => $exc->getTraceAsString(),
            ]);
            return false;
        }
    }

    /**
     * Single front door for settings. Since 7.6.14 report_config is merged into
     * global_config, with `context` naming the admin page that owns a row
     * ('global' or 'report'). Names are unique across contexts, so $context is
     * optional — pass it only to assert which page a setting belongs to.
     */
    public static function getSetting($name, $context = null)
    {
        $gc = new Application_Model_DbTable_GlobalConfig();
        return $gc->getValue($name, $context);
    }

    public static function getConfig($name)
    {
        return self::getSetting($name);
    }

    /**
     * Whether this deployment is $name (for example 'zimbabwe', 'malawi',
     * 'mtbept'), read from the instance setting in global_config. Use this,
     * not report-layout, to decide country behaviour: report-layout only picks
     * the PDF template folder and an admin may change it freely. When instance
     * is empty, report-layout is compared instead so servers that were never
     * migrated keep working.
     */
    public static function isInstance(string $name): bool
    {
        $instance = trim((string) self::getSetting('instance'));
        if ($instance === '') {
            $instance = trim((string) self::getSetting('report-layout'));
        }
        return $instance === $name;
    }

    /** Whether participants may pick only approved test kits (ePT Global Settings, off by default). */
    public static function participantTestkitsApprovedOnly(): bool
    {
        return self::getSetting('participant_testkits_approved_only') === 'yes';
    }

    /** The minimum password length the web forms enforce: the global setting, or 8 when unset. */
    public static function minimumPasswordLength(): int
    {
        $length = (int) self::getSetting('participant_login_password_length');
        return $length > 0 ? $length : 8;
    }

    /**
     * Where participants send questions: support_email when set, else admin_email.
     * Either may hold several addresses. Unusable entries are dropped (see
     * usableEmails()) and the rest come back as "a@x.org, b@y.org".
     */
    public static function getSupportEmail(): string
    {
        foreach (['support_email', 'admin_email'] as $name) {
            $usable = self::usableEmails((string) self::getSetting($name));
            if ($usable !== '') {
                return $usable;
            }
        }
        return '';
    }

    /**
     * The addresses in a comma, semicolon or space separated list that can receive
     * mail, as "a@x.org, b@y.org". Drops bad syntax and domains without a mail
     * server, such as a placeholder exampleadmin@example.com left in Global Config.
     * Configured addresses get no free pass here, because a placeholder is
     * configured too.
     */
    public static function usableEmails(string $list): string
    {
        return implode(', ', self::partitionEmails($list)['usable']);
    }

    /**
     * Split a comma, semicolon or space separated address list by usableEmails()'s rule.
     *
     * @return array{usable: string[], unusable: string[]}
     */
    public static function partitionEmails(string $list): array
    {
        $parts = ['usable' => [], 'unusable' => []];
        foreach (preg_split('/[,;\s]+/', $list, -1, PREG_SPLIT_NO_EMPTY) as $email) {
            $usable = filter_var($email, FILTER_VALIDATE_EMAIL) !== false && !self::isUndeliverableEmail($email, false);
            $parts[$usable ? 'usable' : 'unusable'][strtolower($email)] = $email;
        }
        return ['usable' => array_values($parts['usable']), 'unusable' => array_values($parts['unusable'])];
    }

    // Returns true iff the session holds a passed captcha, then clears it so
    // the same solve can't be replayed across multiple POSTs.
    public static function consumeCaptcha(): bool
    {
        $captchaSession = new Zend_Session_Namespace('DACAPTCHA');
        $passed = isset($captchaSession->captchaStatus) && $captchaSession->captchaStatus === 'success';
        $captchaSession->captchaStatus = 'fail';
        $captchaSession->code = null;
        return $passed;
    }

    // Build a timestamp.HMAC token for a form render. Verified by consumeFormToken().
    public static function generateFormToken(): string
    {
        $timestamp = time();
        $hash = hash_hmac('sha256', (string) $timestamp, self::getFormSecret());
        return $timestamp . '.' . $hash;
    }

    // Verify an incoming form token and burn it (single-use per session-namespaced bucket).
    // $namespace keeps buckets separate so a token from form A can't be replayed on form B.
    // $minAgeSeconds: set >0 to reject sub-second bot submissions (use on public spam-prone
    // forms). Leave at 0 for auth forms where password managers can submit very quickly.
    public static function consumeFormToken(?string $token, string $namespace, int $minAgeSeconds = 0): bool
    {
        if (empty($token) || !is_string($token) || !str_contains($token, '.')) {
            return false;
        }
        [$timestamp, $hash] = explode('.', $token, 2);
        $expected = hash_hmac('sha256', $timestamp, self::getFormSecret());
        if (!hash_equals($expected, $hash)) {
            return false;
        }
        $elapsed = time() - (int) $timestamp;
        if ($elapsed < $minAgeSeconds || $elapsed > 3600) {
            return false;
        }
        $ns = new Zend_Session_Namespace($namespace);
        $used = is_array($ns->used ?? null) ? $ns->used : [];
        // Drop expired entries so this bucket can't grow unbounded.
        $used = array_filter($used, static fn ($ts) => $ts > time() - 3600);
        if (isset($used[$hash])) {
            return false;
        }
        $used[$hash] = time();
        $ns->used = $used;
        return true;
    }

    public static function getFormSecret(): string
    {
        $envFile = APPLICATION_PATH . '/configs/.env';
        $secret = null;

        if (file_exists($envFile)) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (str_starts_with(trim($line), '#')) {
                    continue;
                }
                [$key, $val] = explode('=', $line, 2);
                if (trim($key) === 'FORM_SECRET') {
                    $secret = trim($val);
                    break;
                }
            }
        }

        if (empty($secret)) {
            $secret = bin2hex(random_bytes(32));
            file_put_contents($envFile, "FORM_SECRET=$secret" . PHP_EOL, FILE_APPEND | LOCK_EX);
        }

        return $secret;
    }

    /**
     * Plain text from a public form: no HTML tags, no control characters other than
     * line breaks and tabs, at most $maxLength characters. Output must still be escaped.
     */
    public static function cleanSubmittedText(mixed $value, int $maxLength): string
    {
        $text = strip_tags(is_scalar($value) ? (string) $value : '');
        $text = (string) preg_replace('/[^\P{C}\n\t]/u', '', str_replace("\r\n", "\n", $text));
        return mb_substr(trim($text), 0, $maxLength);
    }

    /**
     * Make web addresses in visitor text impossible to open by a click: http becomes
     * hxxp and dots in the address become [.] (https://evil.example/a becomes
     * hxxps://evil[.]example/a), so neither the browser nor a mail client links them.
     * Returns plain text, so escape it before output.
     */
    public static function defangLinks(string $text): string
    {
        return (string) preg_replace_callback(
            '~\b(?:(?:https?|ftp)://\S+|(?:[a-z0-9-]+\.)+[a-z]{2,}\b(?:/\S*)?)~iu',
            fn ($m) => str_replace('.', '[.]', (string) preg_replace(['~^http(?=s?://)~i', '~^ftp(?=://)~i'], ['hxxp', 'fxp'], $m[0])),
            $text
        );
    }

    public function contactForm($params)
    {
        // Visitor text: keep it plain. Display code escapes it and defangs links.
        foreach (['firstName' => 255, 'lastName' => 255, 'participantId' => 255, 'subject' => 255, 'country' => 255, 'message' => 5000] as $field => $maxLength) {
            $params[$field] = self::cleanSubmittedText($params[$field] ?? '', $maxLength);
        }
        $name = (isset($params['firstName']) && !empty($params['firstName'])) ? true : false;
        $id = (isset($params['participantId']) && !empty($params['participantId'])) ? true : false;
        $subject = (isset($params['subject']) && !empty($params['subject'])) ? true : false;
        // The submitter's address becomes the Reply-To; an invalid one would make the
        // queue silently fall back to the system address and leave us unable to reply.
        $replyTo = self::validateEmail((string) ($params['email'] ?? ''));
        if ($name && $id && $subject && !$replyTo) {
            return 'invalid-email';
        }
        if ($name && $id && $subject) {
            $params['email'] = $replyTo;
            $e = fn ($key) => htmlspecialchars(trim((string) ($params[$key] ?? '')), ENT_QUOTES, 'UTF-8');
            // Visitor text, with links that a mail client cannot turn into clickable ones
            $inert = fn ($key) => htmlspecialchars(self::defangLinks(trim((string) ($params[$key] ?? ''))), ENT_QUOTES, 'UTF-8');
            $fullName = trim($inert('firstName') . ' ' . $inert('lastName'));

            $message = '<p style="padding:10px 12px;background:#eef5ff;border-left:4px solid #2a6ebb;">'
                . 'To respond, reply to this email or write to '
                . '<a href="mailto:' . $e('email') . '?subject=' . rawurlencode('Re: ' . trim((string) $params['subject'])) . '"><strong>' . $e('email') . '</strong></a>'
                . '</p>';
            $message .= '<h3>The following details were entered by ' . $inert('participantId') . '</h3>';
            $message .= 'Name : ' . $fullName . '<br/>';
            $message .= 'ID : ' . $inert('participantId') . '<br/>';
            $message .= 'Email : <a href="mailto:' . $e('email') . '">' . $e('email') . '</a><br/>';
            $message .= 'Subject : ' . $inert('subject') . '<br/>';
            $message .= 'Country Name : ' . $inert('country') . '<br/>';
            $message .= 'Message : ' . nl2br($inert('message')) . '<br/>';

            $db = new Application_Model_DbTable_ContactUs();

            $data = [
                'first_name' => $params['firstName'],
                'last_name' => $params['lastName'],
                'email' => $params['email'],
                'country' => $params['country'],
                'subject' => $params['subject'],
                'message' => $params['message'],
                'participant_id' => $params['participantId'],
                'contacted_on' => new Zend_Db_Expr('now()'),
                'ip_address' => $_SERVER['REMOTE_ADDR'],
            ];
            $db->addContact($data);

            $fromEmail = Application_Service_Common::getConfig('admin_email');
            $fromName = 'Online PT Team';

            $toArray[] = Application_Service_Common::getConfig('admin_email');
            $authNameSpace = new Zend_Session_Namespace('datamanagers');
            if (isset($authNameSpace->ptcc) && $authNameSpace->ptcc == 1) {
                $toArray[] = $authNameSpace->email;
            }

            $mailSent = $this->insertTempMail(implode(',', $toArray), null, null, $params['subject'], $message, $fromEmail, $fromName, null, $params['email']);
            if ($mailSent) {
                return 1;
            } else {
                return 0;
            }
        } else {
            return 0;
        }
    }
    public function checkDuplicate($params): int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $tableName = trim($params['tableName'], "'");
        $fieldName = trim($params['fieldName'], "'");
        $value = trim(trim($params['value']), "'");
        $fnct = $params['fnct'];

        // Table and column names arrive from the browser, so only known lookups are allowed
        $allowedTables = [
            'data_manager', 'distributions', 'participant', 'partners', 'r_covid19_gene_types',
            'r_eid_detection_assay', 'r_eid_extraction_assay', 'r_participant_feedback_form_question_map',
            'r_response_not_tested_reasons', 'r_test_type_covid19', 'r_testkitnames', 'r_vl_assay',
            'scheme_list', 'shipment', 'system_admin',
        ];
        $isIdentifier = static fn ($name): bool => is_string($name) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1;

        $data = 0;
        // no point in checking duplication if the value is null or empty
        if (empty($value) || empty($tableName) || empty($fieldName)) {
            $data = 0;
        } elseif (!in_array($tableName, $allowedTables, true) || !$isIdentifier($fieldName)) {
            $data = 0;
        } elseif ($fnct == 'null' || empty($fnct) || $fnct == 'undefined' || $fnct == '') {
            $sql = $db->select()->from($tableName)->where($db->quoteIdentifier($fieldName) . ' = ?', $value);
            $result = $db->fetchAll($sql);
            if (!empty($result)) {
                $data = count($result);
            }
        } else {
            $table = explode('##', $fnct);
            if (!$isIdentifier($table[0])) {
                return 0;
            }
            $sql = $db->select()->from($tableName)
                ->where($db->quoteIdentifier($fieldName) . ' = ?', $value)
                ->where($db->quoteIdentifier($table[0]) . ' != ?', $table[1] ?? '');
            $result = $db->fetchAll($sql);
            if (!empty($result)) {
                $data = count($result);
            }
        }
        return (int) $data;
    }

    public function getAllCountries($search)
    {
        $countriesDb = new Application_Model_DbTable_Countries();
        return $countriesDb->fetchAllCountries($search);
    }

    public function getCountriesList()
    {
        $countriesDb = new Application_Model_DbTable_Countries();
        return $countriesDb->getAllCountries();
    }
    public function getParticipantsProvinceList($cid = null, $list = null)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->distinct()->from(['p' => 'participant'], ['state'])->group(['state'])->order(['state']);
        if (isset($cid) && !empty($cid)) {
            $sql = $sql->where('p.country IN (?)', $cid);
        }
        $authNameSpace = new Zend_Session_Namespace('datamanagers');
        if (!empty($authNameSpace->dm_id)) {
            $sql = $sql->joinLeft(['pmm' => 'participant_manager_map'], 'pmm.participant_id=p.participant_id', [])
                ->where('pmm.dm_id = ?', $authNameSpace->dm_id);
        }
        $result = $db->fetchAll($sql);
        if (isset($list) && !empty($list) && $list == 'list') {
            $response = [];
            foreach ($result as $value) {
                if (isset($value['state']) && !empty($value['state'])) {
                    $response[] = $value['state'];
                }
            }
            return $response;
        }
        return $result;
    }
    public function getParticipantsDistrictList($sid = null, $list = null)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->distinct()->from('participant', ['district'])->group(['district'])->order(['district']);
        if (isset($sid) && !empty($sid)) {
            $sql = $sql->where('state IN (?)', $sid);
        }
        $result = $db->fetchAll($sql);
        if (isset($list) && !empty($list) && $list == 'list') {
            $response = [];
            foreach ($result as $value) {
                if (isset($value['district']) && !empty($value['district'])) {
                    $response[] = $value['district'];
                }
            }
            return $response;
        }
        return $result;
    }
    public function getAllnetwork()
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        return $db->fetchAll($db->select()->from('r_network_tiers'));
    }
    public function getAllParticipantAffiliates()
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        return $db->fetchAll($db->select()->from('r_participant_affiliates'));
    }

    public function getAllInstitutes($pid = null, $did = null)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->distinct()->from('participant', ['institute_name'])->group(['institute_name'])->order(['institute_name']);
        if (isset($pid) && !empty($pid)) {
            $sql = $sql->where('state like ?', $pid);
        }
        if (isset($did) && !empty($did)) {
            $sql = $sql->where('district like ?', $did);
        }

        return $db->fetchAll($sql);
    }
    public function getGlobalConfigDetails()
    {
        $db = new Application_Model_DbTable_GlobalConfig();
        return $db->getGlobalConfig();
    }
    public function getFullSchemesDetails()
    {
        $db = new Application_Model_DbTable_SchemeList();
        return $db->getFullSchemeList();
    }

    public function updateConfig($params)
    {
        $db = new Application_Model_DbTable_GlobalConfig();
        $db->updateConfigDetails($params);
    }

    // Current PHP application timezone, read from application.ini for the active
    // environment. This is the single source of truth for the app timezone.
    public function getApplicationTimezone(): string
    {
        try {
            $conf = new Zend_Config_Ini(APPLICATION_PATH . '/configs/application.ini', APPLICATION_ENV);
            return !empty($conf->timezone) ? (string) $conf->timezone : '';
        } catch (Throwable $e) {
            return '';
        }
    }

    /** application.ini keys behind each mail setting. */
    private const MAIL_INI_KEYS = [
        'host'      => 'email.host',
        'port'      => 'email.config.port',
        'ssl'       => 'email.config.ssl',
        'auth'      => 'email.config.auth',
        'username'  => 'email.config.username',
        'password'  => 'email.config.password',
        'fromName'  => 'email.fromName',
        'fromEmail' => 'email.fromEmail',
        'cc'        => 'email.cc',
        'bcc'       => 'email.bcc',
    ];

    /**
     * Every outgoing-mail setting, read from application.ini only. The database holds
     * none of it, so a production dump restored elsewhere carries no SMTP login and
     * cannot mail real people. fromEmail falls back to the SMTP username.
     */
    public static function getMailSettings(): array
    {
        $settings = array_fill_keys(array_keys(self::MAIL_INI_KEYS), '');
        try {
            $conf = new Zend_Config_Ini(APPLICATION_PATH . '/configs/application.ini', APPLICATION_ENV);
            $email = $conf->get('email');
            if ($email instanceof Zend_Config) {
                $config = $email->get('config');
                foreach (self::MAIL_INI_KEYS as $field => $iniKey) {
                    $leaf = substr($iniKey, strrpos($iniKey, '.') + 1);
                    $source = str_starts_with($iniKey, 'email.config.') ? $config : $email;
                    $settings[$field] = $source instanceof Zend_Config ? trim((string) $source->get($leaf, '')) : '';
                }
            }
        } catch (Throwable) {
            // unreadable ini: every setting stays empty, so nothing is sent
        }
        if ($settings['fromEmail'] === '') {
            $settings['fromEmail'] = $settings['username'];
        }
        return $settings;
    }

    /** Symfony Mailer DSN for the given settings (smtps for implicit SSL, require_tls for TLS). */
    public static function smtpDsn(array $s): string
    {
        $ssl = strtolower((string) ($s['ssl'] ?? ''));
        return sprintf(
            '%s://%s:%s@%s:%d%s',
            $ssl === 'ssl' ? 'smtps' : 'smtp',
            urlencode((string) ($s['username'] ?? '')),
            urlencode((string) ($s['password'] ?? '')),
            $s['host'] ?: 'localhost',
            (int) ($s['port'] ?: 587),
            in_array($ssl, ['tls', 'starttls'], true) ? '?require_tls=true' : ''
        );
    }

    /**
     * Save the Email Settings form into application.ini. A blank password keeps the
     * current one. When the connection details change, the new login is tried first
     * and nothing is written if the server refuses it, so a typo cannot stop mail.
     *
     * @return array{ok: bool, message: string}
     */
    public function updateMailSettings(array $input): array
    {
        $current = self::getMailSettings();
        $storedFromEmail = self::readIniValue(self::MAIL_INI_KEYS['fromEmail']);
        $new = [];
        foreach (array_keys(self::MAIL_INI_KEYS) as $field) {
            $new[$field] = trim((string) ($input[$field] ?? ''));
        }
        if ($new['password'] === '') {
            $new['password'] = $current['password'];
        }
        foreach ($new as $field => $value) {
            if (!self::isSafeIniValue($value)) {
                return ['ok' => false, 'message' => "The {$field} value cannot contain double quotes, backslashes, \${ or line breaks."];
            }
        }
        if ($new['port'] !== '' && !ctype_digit($new['port'])) {
            return ['ok' => false, 'message' => 'The SMTP port must be a number.'];
        }

        $transportFields = ['host', 'port', 'ssl', 'auth', 'username', 'password'];
        $transportChanged = false;
        foreach ($transportFields as $field) {
            if ($new[$field] !== $current[$field]) {
                $transportChanged = true;
            }
        }
        if ($transportChanged && $new['host'] !== '') {
            try {
                $transport = Symfony\Component\Mailer\Transport::fromDsn(self::smtpDsn($new));
                if ($transport instanceof Symfony\Component\Mailer\Transport\Smtp\SmtpTransport) {
                    $transport->start();
                    $transport->stop();
                }
            } catch (Throwable $e) {
                return ['ok' => false, 'message' => 'The mail server refused these settings, so they were not saved: ' . $e->getMessage()];
            }
        }

        // Keep fromEmail unset while it only mirrors the username (see getMailSettings()).
        if ($new['fromEmail'] === $new['username'] && $storedFromEmail === '') {
            $new['fromEmail'] = '';
        }
        $values = [];
        foreach (self::MAIL_INI_KEYS as $field => $iniKey) {
            $values[$iniKey] = $new[$field];
        }
        if (!self::writeProductionIniValues($values)) {
            return ['ok' => false, 'message' => 'Could not write application.ini. Make it writable by the web server user and save again.'];
        }
        if ($transportChanged) {
            self::saveSystemConfig(self::MAIL_SETTINGS_CHANGED_CONFIG, (string) time(), 'When the SMTP sign-in settings last changed');
        }
        return ['ok' => true, 'message' => $transportChanged ? 'Email settings saved; the mail server accepted the login.' : 'Email settings saved.'];
    }

    /** application.ini keys behind each bounce-inbox setting (bin/process-bounces.php). */
    private const BOUNCE_INI_KEYS = [
        'host'     => 'email.bounce.host',
        'port'     => 'email.bounce.port',
        'ssl'      => 'email.bounce.ssl',
        'folder'   => 'email.bounce.folder',
        'username' => 'email.bounce.username',
        'password' => 'email.bounce.password',
    ];

    /**
     * The bounce inbox settings as stored in application.ini. With $effective, empty
     * values get the processor's defaults (port 993, SSL, INBOX) and an empty username
     * falls back to the SMTP login, since bounces of app mail come back to that mailbox.
     */
    public static function getBounceSettings(bool $effective = false): array
    {
        $settings = [];
        foreach (self::BOUNCE_INI_KEYS as $field => $iniKey) {
            $settings[$field] = self::readIniValue($iniKey);
        }
        return $effective ? self::withBounceDefaults($settings) : $settings;
    }

    private static function withBounceDefaults(array $s): array
    {
        $s['port'] = $s['port'] !== '' ? $s['port'] : '993';
        $s['ssl'] = strtolower($s['ssl'] !== '' ? $s['ssl'] : 'ssl');
        $s['folder'] = $s['folder'] !== '' ? $s['folder'] : 'INBOX';
        if ($s['username'] === '') {
            $smtp = self::getMailSettings();
            $s['username'] = $smtp['username'];
            if ($s['password'] === '') {
                $s['password'] = $smtp['password'];
            }
        }
        return $s;
    }

    /**
     * What the bounce processor has done: its latest run (system_config.bounce_last_run,
     * null before the first run) and how many addresses are marked as bounced.
     *
     * @return array{lastRun: ?array, bounced: int, lastBounceAt: ?string}
     */
    public function getBounceStatus(): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $lastRun = json_decode((string) $db->fetchOne("SELECT `value` FROM system_config WHERE config = 'bounce_last_run'"), true);
        $row = $db->fetchRow(
            "SELECT
                (SELECT COUNT(*) FROM participant WHERE email_status = 'hard_bounce' OR additional_email_status = 'hard_bounce')
              + (SELECT COUNT(*) FROM data_manager WHERE primary_email_status = 'hard_bounce' OR secondary_email_status = 'hard_bounce') AS bounced,
                (SELECT MAX(t) FROM (SELECT MAX(last_bounce_at) AS t FROM participant
                                     UNION ALL SELECT MAX(last_bounce_at) FROM data_manager) latest) AS last_bounce_at"
        );
        return [
            'lastRun' => is_array($lastRun) ? $lastRun : null,
            'bounced' => (int) ($row['bounced'] ?? 0),
            'lastBounceAt' => $row['last_bounce_at'] ?? null,
        ];
    }

    /** Zend_Mail_Storage_Imap parameters for effective bounce settings. */
    public static function bounceImapParams(array $s): array
    {
        $params = [
            'host'     => $s['host'],
            'port'     => (int) $s['port'],
            'user'     => $s['username'],
            'password' => $s['password'],
            'folder'   => $s['folder'],
        ];
        if (in_array($s['ssl'], ['ssl', 'tls'], true)) {
            $params['ssl'] = strtoupper($s['ssl']);
        }
        return $params;
    }

    /**
     * Save the Bounce Inbox form into application.ini. A blank password keeps the
     * current one; a blank username means "use the SMTP login" and clears the bounce
     * password. When the inbox is set, it is opened first and nothing is written if
     * the login or the folder fails. Pointing at another mailbox or folder restarts
     * the processor from that folder's first message.
     *
     * @return array{ok: bool, message: string}
     */
    public function updateBounceSettings(array $input): array
    {
        $current = self::getBounceSettings();
        $new = [];
        foreach (array_keys(self::BOUNCE_INI_KEYS) as $field) {
            $new[$field] = trim((string) ($input[$field] ?? ''));
        }
        if ($new['username'] === '') {
            $new['password'] = '';
        } elseif ($new['password'] === '' && $new['username'] === $current['username']) {
            $new['password'] = $current['password'];
        }
        foreach ($new as $field => $value) {
            if (!self::isSafeIniValue($value)) {
                return ['ok' => false, 'message' => "The bounce {$field} value cannot contain double quotes, backslashes, \${ or line breaks."];
            }
        }
        if ($new['port'] !== '' && !ctype_digit($new['port'])) {
            return ['ok' => false, 'message' => 'The IMAP port must be a number.'];
        }
        // Nothing to save while bounce processing stays off (the Encryption list always posts a value).
        if ($new === $current || ($new['host'] === '' && $current['host'] === '')) {
            return ['ok' => true, 'message' => ''];
        }

        if ($new['host'] !== '') {
            $effective = self::withBounceDefaults($new);
            if ($effective['username'] === '') {
                return ['ok' => false, 'message' => 'Enter a bounce inbox username, or set the SMTP username first.'];
            }
            try {
                $storage = new Zend_Mail_Storage_Imap(self::bounceImapParams($effective));
                $storage->close();
            } catch (Throwable $e) {
                return ['ok' => false, 'message' => 'Could not open the bounce inbox, so the settings were not saved: ' . $e->getMessage()];
            }
        }

        $values = [];
        foreach (self::BOUNCE_INI_KEYS as $field => $iniKey) {
            $values[$iniKey] = $new[$field];
        }
        if (!self::writeProductionIniValues($values)) {
            return ['ok' => false, 'message' => 'Could not write application.ini. Make it writable by the web server user and save again.'];
        }

        // UIDs are per folder, so the high-water mark of the old folder means nothing here.
        $mailboxChanged = $new['host'] !== $current['host'] || $new['username'] !== $current['username'] || $new['folder'] !== $current['folder'];
        if ($mailboxChanged) {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $db->update('system_config', ['value' => '0'], ['config = ?' => 'bounce_last_uid']);
            $db->delete('system_config', ['config = ?' => 'bounce_last_run']);
        }
        if ($new['host'] === '') {
            return ['ok' => true, 'message' => 'Bounce processing is turned off.'];
        }
        return ['ok' => true, 'message' => 'Bounce inbox saved; the mail server accepted the login and the folder.'];
    }

    /** The instance URL from application.ini (links, generated login addresses). */
    public function getApplicationDomain(): string
    {
        return self::readIniValue('domain');
    }

    /** Save the instance URL into application.ini; only a changed, valid http(s) URL is written. */
    public function updateApplicationDomain($domain): bool
    {
        $domain = rtrim(trim((string) $domain), '/');
        if ($domain === '' || $domain === rtrim($this->getApplicationDomain(), '/')) {
            return true;
        }
        $scheme = strtolower((string) parse_url($domain, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true) || !parse_url($domain, PHP_URL_HOST) || !self::isSafeIniValue($domain)) {
            return false;
        }
        return self::writeProductionIniValues(['domain' => $domain]);
    }

    private static function readIniValue(string $key): string
    {
        try {
            $node = new Zend_Config_Ini(APPLICATION_PATH . '/configs/application.ini', APPLICATION_ENV);
            foreach (explode('.', $key) as $part) {
                $node = $node instanceof Zend_Config ? $node->get($part) : null;
            }
            return is_scalar($node) ? trim((string) $node) : '';
        } catch (Throwable) {
            return '';
        }
    }

    /** INI double-quoted values cannot escape ", and PHP expands ${...} inside them. */
    private static function isSafeIniValue(string $value): bool
    {
        return strpbrk($value, "\"\\\r\n") === false && strpos($value, '${') === false;
    }

    /**
     * Set keys inside application.ini's [production] section (the other sections inherit
     * it), one line each so comments and section inheritance survive; a missing key is
     * added at the end of that section. Returns false if the file cannot be rewritten.
     */
    public static function writeProductionIniValues(array $values): bool
    {
        $iniPath = APPLICATION_PATH . '/configs/application.ini';
        if (!is_writable($iniPath)) {
            return false;
        }
        $contents = @file_get_contents($iniPath);
        if ($contents === false || !preg_match('/^\[production\][^\r\n]*\r?\n/m', $contents, $m, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        $start = $m[0][1] + strlen($m[0][0]);
        $end = preg_match('/^\[/m', $contents, $next, PREG_OFFSET_CAPTURE, $start) ? $next[0][1] : strlen($contents);
        $section = substr($contents, $start, $end - $start);

        foreach ($values as $key => $value) {
            $line = $key . ' = "' . $value . '"';
            $pattern = '/^[ \t]*' . preg_quote($key, '/') . '[ \t]*=.*$/m';
            $count = 0;
            $section = preg_replace_callback($pattern, fn () => $line, $section, 1, $count);
            if ($count === 0) {
                $section = rtrim($section, "\r\n") . "\n" . $line . "\n";
            }
        }
        // One blank line before the next section, so repeated saves do not add more
        $section = rtrim($section, "\r\n") . "\n";
        $updated = substr($contents, 0, $start) . $section . ($end < strlen($contents) ? "\n" . ltrim(substr($contents, $end), "\r\n") : '');
        if ($updated === $contents) {
            return true;
        }
        return @file_put_contents($iniPath, $updated, LOCK_EX) !== false;
    }

    // Persists the PHP application timezone into application.ini's [production]
    // base section (the other env sections inherit it). Validated against the IANA
    // list so an invalid zone can never be written. Uses a targeted single-line
    // replace to preserve comments and the section-inheritance structure that a
    // full Zend_Config_Writer rewrite would flatten. Returns true on success.
    public function updateApplicationTimezone($timezone): bool
    {
        $timezone = trim((string) $timezone);
        if ($timezone === '' || !in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            return false;
        }
        $iniPath = APPLICATION_PATH . '/configs/application.ini';
        if (!is_writable($iniPath)) {
            return false;
        }
        $contents = @file_get_contents($iniPath);
        if ($contents === false) {
            return false;
        }
        $count = 0;
        $updated = preg_replace('/^(\s*timezone\s*=\s*).*$/m', '${1}"' . $timezone . '"', $contents, 1, $count);
        if ($count < 1) {
            // No timezone line exists yet (instances deployed before this setting
            // never had one — the reason the picker kept falling back to the first
            // zone, Africa/Abidjan). Insert it into the [production] base section so
            // every env section inherits it; prepend as a last resort if that header
            // isn't found.
            $updated = preg_replace('/^(\[production\][^\r\n]*\r?\n)/m', '${1}timezone = "' . $timezone . "\"\n", $contents, 1, $count);
            if ($count < 1) {
                $updated = 'timezone = "' . $timezone . "\"\n" . $contents;
            }
        }
        if ($updated === null) {
            return false;
        }
        if ($updated === $contents) {
            return true;
        }
        return @file_put_contents($iniPath, $updated, LOCK_EX) !== false;
    }
    public function getEmailTemplate($purpose, string $audience = 'participant')
    {
        $db = new Application_Model_DbTable_MailTemplate();
        return $db->getEmailTemplateDetails($purpose, $audience);
    }
    public function getAllEmailTemplateDetails()
    {
        $db = new Application_Model_DbTable_MailTemplate();
        return $db->fetchAllEmailTemplateDetails();
    }
    public function updateTemplate($params)
    {
        $filterRules = [
            '*' => 'StripTags',
            '*' => 'StringTrim',
        ];

        $filter = new Zend_Filter_Input($filterRules, null, $params);

        if ($filter->isValid()) {

            $params = $filter->getEscaped();
            $db = new Application_Model_DbTable_MailTemplate();
            $db->getAdapter()->beginTransaction();

            try {
                $db->updateMailTemplateDetails($params);
                $db->getAdapter()->commit();
            } catch (Exception $exc) {
                $db->getAdapter()->rollBack();
                Pt_Commons_LoggerUtility::logError($exc->getMessage(), [
                    'file'  => $exc->getFile(),
                    'line'  => $exc->getLine(),
                    'trace' => $exc->getTraceAsString(),
                ]);
            }
        }
    }
    public function insertTempMail($to, $cc, $bcc, $subject, $message, $fromMail = null, $fromName = null, $attachedFile = null, $replyTo = null, ?int $emailParticipantId = null)
    {
        $db = new Application_Model_DbTable_TempMail();
        $replyTo ??= $fromMail;
        return $db->insertTempMailDetails($to, $cc, $bcc, $subject, $message, $fromMail, $fromName, $attachedFile, $replyTo, $emailParticipantId);
    }

    public function getAllModeOfReceipt()
    {
        $db = new Application_Model_DbTable_ModeOfReceipt();
        return $db->fetchAllModeOfReceipt();
    }

    public function updateHomeBanner($params)
    {
        $filterRules = [
            '*' => 'StripTags',
            '*' => 'StringTrim',
        ];

        $filter = new Zend_Filter_Input($filterRules, [], $params);

        if ($filter->isValid()) {

            $params = $filter->getEscaped();
            $db = new Application_Model_DbTable_HomeBanner();
            $db->getAdapter()->beginTransaction();

            try {
                $db->updateHomeBannerDetails($params);
                $db->getAdapter()->commit();
            } catch (Exception $exc) {
                $db->getAdapter()->rollBack();
                Pt_Commons_LoggerUtility::logError($exc->getMessage(), [
                    'file'  => $exc->getFile(),
                    'line'  => $exc->getLine(),
                    'trace' => $exc->getTraceAsString(),
                ]);
            }
        }
    }

    public function getHomeBannerDetails()
    {
        $db = new Application_Model_DbTable_HomeBanner();
        return $db->fetchHomeBannerDetails();
    }

    public function getHomeBanner()
    {
        $db = new Application_Model_DbTable_HomeBanner();
        return $db->fetchHomeBanner();
    }

    public function sendTempMail()
    {
        $tempMailDb = new Application_Model_DbTable_TempMail();
        $conf = new Zend_Config_Ini(APPLICATION_PATH . '/configs/application.ini', APPLICATION_ENV);
        $smtpTransportObj = self::buildSmtpTransport($conf);
        if ($smtpTransportObj === null) {
            return;
        }

        $limit = '10';
        $sQuery = $tempMailDb->getAdapter()->select()
            ->from(['tm' => 'temp_mail'])
            ->where("status='pending'")
            ->limit($limit);

        $mailResult = $tempMailDb->getAdapter()->fetchAll($sQuery);
        if (count($mailResult) <= 0) {
            return; // nothing to do
        }

        foreach ($mailResult as $result) {
            $id = $result['temp_id'];
            // mark picked
            $tempMailDb->updateTempMailStatus($id);

            $fromEmail = $result['from_mail'];
            $fromFullName = $result['from_full_name'];
            $subject = $result['subject'];
            $bodyHtml = html_entity_decode((string) $result['message'], ENT_QUOTES, 'UTF-8');
            $bodyHtml = str_replace(['&nbsp;', '&amp;nbsp;'], '', $bodyHtml);

            $mail = new Zend_Mail();
            $mail->setSubject((string) $subject);
            $mail->setBodyHtml($bodyHtml);
            $mail->setFrom($fromEmail, $fromFullName);
            $mail->setReplyTo($fromEmail, $fromFullName);

            // NEW: use parseRecipients for To/CC/BCC
            $recips = self::parseRecipients(
                trim((string) ($result['to_email'] ?? '')),
                isset($result['cc']) ? trim((string) $result['cc']) : null,
                isset($result['bcc']) ? trim((string) $result['bcc']) : null
            );

            if (!empty($recips['invalid'])) {
                Pt_Commons_LoggerUtility::logWarning("Invalid emails in sendTempMail(temp_id={$id}): " . implode(', ', $recips['invalid']));
            }
            if (empty($recips['to'])) {
                Pt_Commons_LoggerUtility::logWarning("sendTempMail(temp_id={$id}): no valid 'To' recipients; marking failed.");
                // mark failed and continue
                self::markTempMailFailed(
                    (int) $id,
                    'No valid To recipients'
                );
                continue;
            }

            foreach ($recips['to'] as $addr) {
                $mail->addTo($addr);
            }
            foreach ($recips['cc'] as $addr) {
                $mail->addCc($addr);
            }
            foreach ($recips['bcc'] as $addr) {
                $mail->addBcc($addr);
            }

            try {
                $mail->send($smtpTransportObj);
                $tempMailDb->deleteTempMail($id);
                // keep looping: do not return early so we can send up to $limit emails
            } catch (Exception $exc) {
                Pt_Commons_LoggerUtility::logError("Mail sending failed (temp_id={$id}): " . $exc->getMessage(), [
                    'file'  => $exc->getFile(),
                    'line'  => $exc->getLine(),
                    'trace' => $exc->getTraceAsString(),
                ]);
                // mark failed and continue to next
                self::markTempMailFailed(
                    (int) $id,
                    $exc->getMessage()
                );
                continue;
            }
        }
    }

    /**
     * The latest notifications for the admin header, newest first, and how many
     * are unread in the whole table. The header shows only the latest few, so the
     * table is never read in full on a page load.
     *
     * @return array{items: array<int, array<string, mixed>>, unread: int}
     */
    public function fetchNotify(int $limit = 10): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $items = $db->fetchAll(
            $db->select()->from('notify')->order(['created_on DESC', 'id DESC'])->limit($limit)
        );
        $unread = (int) $db->fetchOne(
            $db->select()->from('notify', [new Zend_Db_Expr('COUNT(*)')])->where("status = 'unread'")
        );
        return ['items' => self::resolveNotifyLinks($db, $items), 'unread' => $unread];
    }

    /**
     * Sets each notification's 'href' to the page it should open now.
     *
     * A stored link goes stale when the shipment moves on. The draft reports
     * page sends a finalized shipment back to its list, and older rows hold
     * links from earlier versions (/reports/distribution, /reports/shipments,
     * absolute URLs). So the target comes from the notification type and the
     * shipment's current status. The shipment is read from /sid/ in the link,
     * or from the shipment code in the description when the link has no sid.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private static function resolveNotifyLinks(Zend_Db_Adapter_Abstract $db, array $items): array
    {
        $ids = [];
        $codes = [];
        foreach ($items as $i => $row) {
            $link = (string) ($row['link'] ?? '');
            // Finalize runs were saved as "Reports Generated" with a link to the
            // generic /reports/shipments list until Dec 2026. Show them as
            // finalized, as the job now saves them.
            if (strtolower(trim((string) ($row['title'] ?? ''))) === 'reports generated' && self::sitePath($link) === '/reports/shipments') {
                $items[$i]['title'] = $row['title'] = 'Shipment Finalized';
            }
            $id = 0;
            if (preg_match('#/sid/([A-Za-z0-9+=]+)#', $link, $m)) {
                $id = (int) base64_decode($m[1], true);
            }
            $code = '';
            if ($id <= 0 && preg_match('/\bShipment\s+(.+?)\s+(?:has been|are ready)\b/i', (string) ($row['description'] ?? ''), $m)) {
                $code = $m[1];
                $codes[$code] = true;
            }
            $items[$i]['_sid'] = $id;
            $items[$i]['_code'] = $code;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        $byId = [];
        $byCode = [];
        if ($ids !== [] || $codes !== []) {
            $select = $db->select()->from('shipment', ['shipment_id', 'shipment_code', 'status', 'cancelled_at']);
            if ($ids !== []) {
                $select->where('shipment_id IN (?)', array_keys($ids));
            }
            if ($codes !== []) {
                $ids !== []
                    ? $select->orWhere('shipment_code IN (?)', array_keys($codes))
                    : $select->where('shipment_code IN (?)', array_keys($codes));
            }
            foreach ($db->fetchAll($select) as $shipment) {
                $byId[(int) $shipment['shipment_id']] = $shipment;
                // A code used by two shipments is ambiguous. Leave it unresolved.
                $byCode[$shipment['shipment_code']] = isset($byCode[$shipment['shipment_code']]) ? false : $shipment;
            }
        }

        foreach ($items as $i => $row) {
            $items[$i]['gone'] = '';
            if ($row['_sid'] > 0) {
                $shipment = $byId[$row['_sid']] ?? null;
                $missing = $shipment === null;
            } elseif ($row['_code'] !== '') {
                // false = two shipments share the code, so the row stays unresolved.
                $shipment = $byCode[$row['_code']] ?? null;
                $missing = !array_key_exists($row['_code'], $byCode);
                $shipment = $shipment ?: null;
            } else {
                $shipment = null;
                $missing = false;
            }
            unset($items[$i]['_sid'], $items[$i]['_code']);

            // A deleted or cancelled shipment has no page to open. The row stays,
            // as a record of what happened, but it is not a link.
            if ($missing) {
                $items[$i]['href'] = '';
                $items[$i]['gone'] = 'deleted';
            } elseif ($shipment !== null && !empty($shipment['cancelled_at'])) {
                $items[$i]['href'] = '';
                $items[$i]['gone'] = 'cancelled';
            } elseif ($shipment !== null) {
                $items[$i]['href'] = self::notifyTarget(strtolower(trim((string) $row['title'])), $shipment);
            } else {
                $items[$i]['href'] = self::sitePath((string) ($row['link'] ?? ''));
            }
        }
        return $items;
    }

    /** The page a notification about this shipment opens, given the shipment's status now. */
    private static function notifyTarget(string $title, array $shipment): string
    {
        $sid = base64_encode((string) $shipment['shipment_id']);
        $finalized = ($shipment['status'] ?? '') === 'finalized';
        if ($finalized) {
            return '/reports/finalize/view-finalized-shipment/sid/' . $sid;
        }
        if ($title === 'shipment evaluated') {
            return '/admin/evaluate/shipment/sid/' . $sid;
        }
        // Reports Generated, and any other shipment notification: the page
        // where the reports are downloaded.
        return '/reports/generate-reports/shipment/sid/' . $sid;
    }

    /**
     * A stored link as a path on this site, or '' when it is not one. Older rows
     * hold absolute URLs to the instance itself. Only their path is kept, so a
     * link can never send the admin to another host.
     */
    private static function sitePath(string $link): string
    {
        $link = trim($link);
        if (preg_match('#^https?://#i', $link)) {
            $path = (string) parse_url($link, PHP_URL_PATH);
            $query = parse_url($link, PHP_URL_QUERY);
            $link = $path . ($query ? '?' . $query : '');
        }
        return ($link !== '' && $link[0] === '/' && !str_starts_with($link, '//')) ? $link : '';
    }

    public function saveNotifyStatus($id)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if ($id == 'all') {
            return $db->update('notify', ['status' => 'read'], "status = 'unread'");
        }
        return $db->update('notify', ['status' => 'read'], $db->quoteInto('id = ?', $id));
    }

    public function generateSelectOptions($optionList, $selectedOptions = [], $emptySelectText = false)
    {

        if (empty($optionList)) {
            return '';
        }
        $response = '';
        if ($emptySelectText !== false) {
            $response .= '<option value="">' . $emptySelectText . '</option>';
        }

        foreach ($optionList as $optId => $optName) {
            $selectedText = '';
            if (!empty($selectedOptions)) {
                if (is_array($selectedOptions) && in_array($optId, $selectedOptions)) {
                    $selectedText = 'selected="selected"';
                } elseif ($optId == $selectedOptions) {
                    $selectedText = 'selected="selected"';
                }
            }
            $response .= '<option value="' . addslashes($optId) . '" ' . $selectedText . '>' . addslashes($optName) . '</option>';
        }
        return $response;
    }

    public function getIPAddress()
    {
        $ipaddress = '';
        if (getenv('HTTP_CLIENT_IP')) {
            $ipaddress = getenv('HTTP_CLIENT_IP');
        } elseif (getenv('HTTP_X_FORWARDED_FOR')) {
            $ipaddress = getenv('HTTP_X_FORWARDED_FOR');
        } elseif (getenv('HTTP_X_FORWARDED')) {
            $ipaddress = getenv('HTTP_X_FORWARDED');
        } elseif (getenv('HTTP_FORWARDED_FOR')) {
            $ipaddress = getenv('HTTP_FORWARDED_FOR');
        } elseif (getenv('HTTP_FORWARDED')) {
            $ipaddress = getenv('HTTP_FORWARDED');
        } elseif (getenv('REMOTE_ADDR')) {
            $ipaddress = getenv('REMOTE_ADDR');
        } else {
            $ipaddress = 'UNKNOWN';
        }
        return $ipaddress;
    }

    public static function getOperatingSystem($userAgent = null)
    {
        $osPlatform = 'Unknown OS - ' . $userAgent;

        $osArray = [
            '/windows nt 6.3/i' => 'Windows 8.1',
            '/windows nt 6.2/i' => 'Windows 8',
            '/windows nt 6.1/i' => 'Windows 7',
            '/windows nt 6.0/i' => 'Windows Vista',
            '/windows nt 5.2/i' => 'Windows Server 2003/XP x64',
            '/windows nt 5.1/i' => 'Windows XP',
            '/windows xp/i' => 'Windows XP',
            '/windows nt 5.0/i' => 'Windows 2000',
            '/windows me/i' => 'Windows ME',
            '/win98/i' => 'Windows 98',
            '/win95/i' => 'Windows 95',
            '/win16/i' => 'Windows 3.11',
            '/macintosh|mac os x/i' => 'Mac OS X',
            '/mac_powerpc/i' => 'Mac OS 9',
            '/linux/i' => 'Linux',
            '/ubuntu/i' => 'Ubuntu',
            '/iphone/i' => 'iPhone',
            '/ipod/i' => 'iPod',
            '/ipad/i' => 'iPad',
            '/android/i' => 'Android',
            '/blackberry/i' => 'BlackBerry',
            '/webos/i' => 'Mobile',
        ];

        foreach ($osArray as $regex => $value) {
            if (preg_match($regex, $userAgent)) {
                $osPlatform = $value;
            }
        }
        return $osPlatform;
    }

    public function getBrowser($userAgent = null)
    {

        $browser = 'Unknown Browser - ' . $userAgent;
        $browserArray = [
            '/msie/i' => 'Internet Explorer',
            '/firefox/i' => 'Firefox',
            '/safari/i' => 'Safari',
            '/chrome/i' => 'Chrome',
            '/opera/i' => 'Opera',
            '/netscape/i' => 'Netscape',
            '/maxthon/i' => 'Maxthon',
            '/konqueror/i' => 'Konqueror',
            '/mobile/i' => 'Handheld Browser',
        ];

        foreach ($browserArray as $regex => $value) {

            if (preg_match($regex, $userAgent)) {
                $browser = $value;
            }
        }

        return $browser;
    }

    public function insertMultiple($table, array $data, $addIgnore = false)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // Ensure there is data to insert
        if (empty($data)) {
            throw new Exception('No data provided for insertion');
        }

        // Get a list of columns from the first row of data
        $cols = array_keys(reset($data));

        // Quote the column names
        $quotedCols = array_map(function ($col) use ($db) {
            return $db->quoteIdentifier($col);
        }, $cols);

        // Start building the SQL statement
        $ignoreString = $addIgnore ? ' IGNORE ' : '';
        $sql = 'INSERT' . $ignoreString . ' INTO ' . $db->quoteIdentifier($table) . ' (' . implode(', ', $quotedCols) . ') VALUES ';

        // Build the VALUES part of the SQL statement
        $valuesList = [];
        foreach ($data as $row) {
            $quotedValues = array_map(function ($value) use ($db) {
                return $db->quote($value); // Assumes $db->quote() properly quotes strings; adjust as needed
            }, $row);
            $valuesList[] = '(' . implode(', ', $quotedValues) . ')';
        }
        $sql .= implode(', ', $valuesList);

        // Execute the query
        return $db->query($sql);
    }

    public function insertIgnore($table, array $data)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // Quote the table name
        $quotedTable = $db->quoteIdentifier($table);

        // Quote and prepare columns and values
        $columns = array_map(function ($col) use ($db) {
            return $db->quoteIdentifier($col);
        }, array_keys($data));

        $values = array_map(function ($value) use ($db) {
            return $db->quote($value);
        }, array_values($data));

        // Construct the SQL statement
        $sql = sprintf(
            'INSERT IGNORE INTO %s (%s) VALUES (%s)',
            $quotedTable,
            implode(', ', $columns),
            implode(', ', $values)
        );

        try {
            return $db->query($sql);
        } catch (Zend_Db_Adapter_Exception $e) {
            Pt_Commons_LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            return false;
        }
    }

    public function getOptionsByValue($params)
    {
        // Table and column names arrive from the browser, and this endpoint answers
        // without a login. Only the participant location cascade is allowed.
        $locationColumns = ['country', 'region', 'state', 'district'];
        if (
            ($params['table'] ?? '') !== 'participant' ||
            !in_array($params['returnfield'] ?? '', $locationColumns, true) ||
            !in_array($params['searchfield'] ?? '', $locationColumns, true) ||
            !isset($params['searchvalue'])
        ) {
            return [];
        }

        // Cascading location filters may send one parent value or several
        // (multi-select country/region/state), as an array or a comma-joined
        // string depending on how jQuery serialised it.
        $searchValues = is_array($params['searchvalue'])
            ? $params['searchvalue']
            : explode(',', (string) $params['searchvalue']);
        $searchValues = array_values(array_filter(array_map('trim', $searchValues), function ($v) {
            return $v !== '';
        }));
        if (empty($searchValues)) {
            return [];
        }
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from([$params['table']], [$params['returnfield']])
            ->where($params['returnfield'] . ' IS NOT NULL')
            ->where($params['returnfield'] . " not like ''")
            ->where($params['searchfield'] . ' IS NOT NULL')
            ->where($params['searchfield'] . " not like ''")
            ->where($params['searchfield'] . ' IN (?)', $searchValues)
            ->group($params['returnfield'])
            ->order($params['returnfield']);
        return $db->fetchAll($sql);
    }

    public function generatePassword()
    {
        // Never shorter than the configured participant password minimum,
        // or the admin reset form would reject its own generated value.
        $minLength = (int) self::getConfig('participant_login_password_length');
        return Pt_Commons_MiscUtility::generateTempPassword(null, max(10, $minLength));
    }

    public function checkAssayInvalid($sid = null, $pid = null, $status = false)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from(['r' => 'r_vl_assay'])->where('r.allow_invalid = "yes"');
        if ($status) {
            $sql = $sql->join(['rvl' => 'response_result_vl'], 'r.id=rvl.vl_assay', ['shipment_map_id']);
            $sql = $sql->join(['spm' => 'shipment_participant_map'], 'rvl.shipment_map_id=spm.map_id', ['shipment_id', 'participant_id']);
            $sql = $sql->where('spm.shipment_id = ?', $sid)->where('spm.participant_id = ?', $pid);
            $sql = $sql->group('rvl.shipment_map_id');
        }
        return $db->fetchOne($sql);
    }
    // For accessing location details based on dm id
    public function ptccLocationMapByDmid($dmId)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from(['pcm' => 'ptcc_countries_map'])->where('ptcc_id = ?', $dmId)->group('district, state, country_id');
        $result = $db->fetchAll($sql);
        $locations = [];
        if (isset($result) && !empty($result)) {
            foreach ($result as $row) {
                if (isset($row['district']) && !empty($row['district']) && $row['district'] != '' && !in_array($row['district'], $locations['district'])) {
                    $locations['district'][] = $row['district'];
                }
                if (isset($row['state']) && !empty($row['state']) && $row['state'] != '' && !in_array($row['state'], $locations['state'])) {
                    $locations['state'][] = $row['state'];
                }
                if (isset($row['country_id']) && !empty($row['country_id']) && $row['country_id'] != '' && !in_array($row['country_id'], $locations['countries'])) {
                    $locations['countries'][] = $row['country_id'];
                }
            }
        }
        return $locations;
    }

    public function applyBordersToSheet(Worksheet $sheet)
    {
        // Retrieve the highest row and highest column
        $highestRow = $sheet->getHighestRow();
        $highestColumn = $sheet->getHighestColumn();

        // Define border style
        $borderStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['argb' => '000000'],
                ],
            ],
        ];

        // Calculate the range that covers all your data
        $range = "A1:{$highestColumn}{$highestRow}";

        // Apply border style to the range
        $sheet->getStyle($range)->applyFromArray($borderStyle);

        return $sheet;
    }

    public function setAllColumnWidthsInSheet(Worksheet $sheet, $width = 20)
    {
        // Set the default width for all columns in the sheet
        $sheet->getDefaultColumnDimension()->setWidth($width);

        return $sheet;
    }

    public function centerAndBoldRowInSheet(Worksheet $sheet, $startCell = 'A1')
    {
        // Extract the row number from the start cell
        $startRow = preg_replace('/[^0-9]/', '', $startCell);

        // Retrieve the highest column
        $highestColumn = $sheet->getHighestColumn();

        // Calculate the range for the entire row
        $range = "$startCell:$highestColumn$startRow";

        // Set alignment to center and font to bold for the range
        $sheet->getStyle($range)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle($range)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle($range)->getFont()->setBold(true);

        return $sheet;
    }

    public function centerColumnsInSheet(Worksheet $sheet, ...$columns)
    {
        foreach ($columns as $column) {
            // Retrieve the highest row number for the current column
            $highestRow = $sheet->getHighestRow($column);

            // Define the range for the entire column
            $range = "{$column}1:$column$highestRow";

            // Apply center alignment to the range
            $sheet->getStyle($range)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }
    }

    public static function dumpToErrorLog($object = null, $useVarDump = true): void
    {
        ob_start();
        if ($useVarDump) {
            var_dump($object);
            $output = ob_get_clean();
            // Remove newline characters
            $output = str_replace("\n", '', $output);
        } else {
            print_r($object);
            $output = ob_get_clean();
        }

        // Additional context
        $timestamp = date('Y-m-d H:i:s');
        $output = "[{$timestamp}] " . $output;

        Pt_Commons_LoggerUtility::logInfo($output);
    }

    public function getAllTestKitBySearch($text)
    {
        $db = new Application_Model_DbTable_Testkitnames();
        $sql = $db->select()->from(['r_testkitnames'], ['TESTKITNAMEID' => 'TestKitName_ID', 'TESTKITNAME' => 'TestKit_Name'])->where('TESTKIT_NAME LIKE ?', '%' . $text . '%');
        $cResult = $db->fetchAll($sql);
        $echoResult = [];
        if (count($cResult) > 0) {
            foreach ($cResult as $row) {
                $echoResult[] = ['id' => $row['TESTKITNAMEID'], 'text' => ucwords((string) $row['TESTKITNAME'])];
            }
        } else {
            $echoResult[] = ['id' => $text, 'text' => ucwords((string) $text)];
        }

        return ['result' => $echoResult];
    }

    public function getMappedTestKits($pid, $sid = '')
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from('participant_testkit_map', ['testkit_id'])
            ->where('participant_id = ?', $pid)
            ->group('testkit_id');
        if (isset($sid) && !empty($sid)) {
            $sql = $sql->where('shipment_id = ?', $sid);
        }

        return $db->fetchCol($sql);
    }

    public function getFeedBackQuestions($shipmentId, $headings)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $query = $db->select()->from(['pff' => 'r_participant_feedback_form_question_map'], ['pff.question_id'])
            ->join(['fq' => 'r_feedback_questions'], 'fq.question_id = pff.question_id', ['question_text'])
            ->where('pff.shipment_id = ?', $shipmentId);
        $result = $db->fetchAll($query);
        $questionId = [];
        foreach ($result as $res) {
            $questionId[$res['question_id']] = $res['question_id'];
            array_push($headings, $res['question_text']);
        }
        return ['heading' => $headings, 'question' => $questionId];
    }

    /**
     * Validate the required fields in a form submission
     * @param array $formData
     * @param array $requiredFields
     * @return bool
     */
    public function validateRequiredFields(array $formData, array $requiredFields): bool
    {
        if (empty($formData)) {
            return false;  // No form data to validate
        }

        if (empty($requiredFields)) {
            return true;  // No required fields specified
        }

        foreach ($requiredFields as $field) {
            if (preg_match('/([^\[]+)\[([^\]]*)\]/', $field, $matches)) {
                $baseFieldName = $matches[1];
                $index = $matches[2];

                // Check that the field is set and is an array if no specific index is provided
                if ($index === '' && (!isset($formData[$baseFieldName]) || !is_array($formData[$baseFieldName]))) {
                    return false;  // Field not set or not an array as expected
                }

                if ($index === '') {
                    // Check all indices under the base field name
                    foreach ($formData[$baseFieldName] as $value) {
                        if ($value === '' || $value === null) {
                            return false; // An entry in the array is empty
                        }
                    }
                } else {
                    // Handling specific indexed arrays
                    if (!isset($formData[$baseFieldName][$index]) || $formData[$baseFieldName][$index] === '') {
                        return false; // Specific indexed field is empty
                    }
                }
            } else {
                // Regular field, not an array
                if (!isset($formData[$field]) || $formData[$field] === '') {
                    return false; // The field is empty or not set
                }
            }
        }

        return true;  // All required fields are correctly filled
    }

    public static function removeEmpty($array)
    {
        if (is_array($array) && !empty($array)) {
            return array_filter($array, function ($value) {
                return $value !== null && $value !== '';
            });
        } else {
            return $array;
        }
    }

    public static function parseRecipients(string $to = '', ?string $cc = null, ?string $bcc = null): array
    {
        $buckets = ['to' => $to, 'cc' => $cc, 'bcc' => $bcc];
        $out = ['to' => [], 'cc' => [], 'bcc' => [], 'invalid' => []];
        $seen = [];

        $split = static function (?string $list): array {
            if ($list === null || trim($list) === '') {
                return [];
            }
            return preg_split('/[;,]+/', $list) ?: [];
        };

        foreach ($buckets as $bucket => $rawList) {
            foreach ($split($rawList) as $raw) {
                $normalized = self::validateEmail($raw); // returns normalized or null
                if ($normalized !== null && self::isUndeliverableEmail($normalized)) {
                    $normalized = null;
                }
                if ($normalized !== null) {
                    $key = strtolower($normalized);
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;              // cross-bucket dedupe
                        $out[$bucket][] = $normalized;   // already normalized
                    }
                } else {
                    $out['invalid'][] = $raw;           // keep original for logging
                }
            }
        }

        return $out;
    }

    /**
     * Addresses that can never receive mail: any domain without an MX record. That covers
     * the login-only addresses bulk import makes up (<id>@<instance host>) whenever the
     * instance host takes no mail, and ones generated under an earlier instance domain.
     * $trustConfigured lets the SMTP login, the sender and admin_email through without a
     * lookup. Pass false to check admin_email itself.
     */
    public static function isUndeliverableEmail(string $email, bool $trustConfigured = true): bool
    {
        static $domainCache = [];
        static $dnsWorks = null;

        $at = strrpos($email, '@');
        $domain = $at === false ? '' : strtolower(substr($email, $at + 1));
        if ($domain === '') {
            return true;
        }
        if ($trustConfigured && in_array(strtolower(trim($email)), self::configuredMailboxes(), true)) {
            return false;
        }
        if (isset($domainCache[$domain])) {
            return $domainCache[$domain];
        }
        // The instance host can be a real mail domain too (mtbept.com: support@ is a real
        // mailbox next to made-up <id>@mtbept.com logins), so the host alone decides
        // nothing; its made-up logins are skipped through their login_only status instead.
        // Only when DNS is unreachable does the host rule stand in for the MX check.
        $dnsWorks ??= checkdnsrr('gmail.com', 'MX');
        if (!$dnsWorks) {
            return $domainCache[$domain] = Pt_Commons_MiscUtility::isGeneratedEmail($email);
        }
        return $domainCache[$domain] = !self::domainReceivesMail($domain);
    }

    /**
     * Whether a domain has a mail server (MX record). A lookup that times out also reads
     * as "no record", so a miss is tried once more: a flaky resolver must not drop a
     * real address (earl.mantes@ritm.gov.ph on mtbept, Oct 2026). A domain with only an
     * address record still counts as taking no mail: older imports made up logins on
     * such domains, and this check is what keeps mail away from them.
     *
     * A "null MX" record (RFC 7505, an empty host) says the domain takes no mail.
     * example.com publishes one, and checkdnsrr() alone counted it as a mail server.
     * The reserved test names (RFC 2606, RFC 6761) never take mail, so they skip DNS.
     */
    public static function domainReceivesMail(string $domain): bool
    {
        $domain = strtolower(rtrim($domain, '.'));
        if (
            in_array($domain, ['example.com', 'example.org', 'example.net', 'localhost'], true)
            || preg_match('/\.(test|example|invalid|localhost)$/', $domain)
        ) {
            return false;
        }
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $hosts = [];
            if (getmxrr($domain, $hosts)) {
                return array_filter($hosts, fn ($host) => rtrim((string) $host, '.') !== '') !== [];
            }
        }
        return false;
    }

    /**
     * Addresses this instance sends as or authenticates with (SMTP login and sender from
     * application.ini, admin email from global_config). Mail is sent from them, so they exist.
     */
    private static function configuredMailboxes(): array
    {
        static $list = null;
        if ($list !== null) {
            return $list;
        }
        $mailSettings = self::getMailSettings();
        $candidates = [$mailSettings['username'], $mailSettings['fromEmail']];
        try {
            $candidates[] = self::getConfig('admin_email');
        } catch (Throwable) {
            // no global_config yet
        }
        $list = [];
        foreach ($candidates as $address) {
            $address = strtolower(trim((string) $address));
            if ($address !== '' && strpos($address, '@') !== false) {
                $list[] = $address;
            }
        }
        return $list = array_values(array_unique($list));
    }

    public static function formatMailFailureReason(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        $normalized = trim(preg_replace('/\s+/', ' ', (string) $reason));
        if ($normalized === '') {
            return null;
        }

        if (function_exists('mb_substr')) {
            return mb_substr($normalized, 0, self::MAIL_FAILURE_REASON_MAX);
        }

        return substr($normalized, 0, self::MAIL_FAILURE_REASON_MAX);
    }

    /**
     * Classify a mail failure reason into a coarse failure type
     * (smtp-auth, connectivity, bad-recipient, rate-limit, content, other).
     */
    public static function classifyMailFailure(string $reason): string
    {
        $r = strtolower($reason);

        if (strpos($r, 'authentication') !== false || strpos($r, 'authenticat') !== false) {
            return 'smtp-auth';
        }
        if (
            strpos($r, 'connection timed out') !== false ||
            strpos($r, 'unable to connect') !== false ||
            strpos($r, 'could not connect') !== false
        ) {
            return 'connectivity';
        }
        if (
            strpos($r, 'recipient') !== false &&
            (strpos($r, 'rejected') !== false || strpos($r, 'invalid') !== false)
        ) {
            return 'bad-recipient';
        }
        if (strpos($r, 'quota') !== false || strpos($r, 'too many messages') !== false) {
            return 'rate-limit';
        }
        if (strpos($r, 'spam') !== false || strpos($r, 'blocked') !== false) {
            return 'content';
        }

        return 'other';
    }

    /**
     * Why ePT cannot send email right now, or null when it can.
     *
     * Returns ['reason' => 'not_configured'] when no SMTP host is set (or a
     * dev-trap value blocks sending), and ['reason' => 'failing', 'type' => ...,
     * 'when' => ..., 'source' => ...] when the latest server-side failure (bad
     * login, no connection, unusable settings) is newer than the latest successful
     * send. 'source' is 'verify' when Verify Email Setup or the automatic check
     * confirmed the failure, and 'queue' when only a queued send hit it.
     * A failure older than the last change to the SMTP sign-in settings in Global
     * Config does not count, so fixing them re-enables sending without waiting
     * for a send. A fix made by editing application.ini by hand counts once the
     * automatic check passes, within 10 minutes.
     */
    public static function mailDeliveryProblem(): ?array
    {
        try {
            $conf = new Zend_Config_Ini(APPLICATION_PATH . '/configs/application.ini', APPLICATION_ENV);
            $devTrapDsn = trim((string) ($conf->email->devTrapDsn ?? ''));
            if ($devTrapDsn !== '') {
                $parts = parse_url($devTrapDsn);
                if (!$parts || ($parts['scheme'] ?? '') !== 'smtp' || empty($parts['host'])) {
                    return ['reason' => 'not_configured'];
                }
            } elseif (self::getMailSettings()['host'] === '') {
                return ['reason' => 'not_configured'];
            }

            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $failedAt = 0;
            $failureType = '';
            // 'queue' when a queued send failed last, 'verify' when a check confirmed it
            $source = 'queue';
            $lastFailure = $db->fetchRow(
                "SELECT failure_type, updated_at FROM temp_mail
                  WHERE failure_type IN ('smtp-auth', 'connectivity', 'invalid_dsn')
                  ORDER BY updated_at DESC LIMIT 1"
            );
            if ($lastFailure) {
                $failedAt = (int) strtotime((string) $lastFailure['updated_at']);
                $failureType = (string) $lastFailure['failure_type'];
            }
            // Verify Email Setup counts as a send: a pass clears older failures, a fail is one
            $verifiedAt = 0;
            $verify = self::lastMailVerification();
            if ($verify !== null && !empty($verify['ok'])) {
                $verifiedAt = (int) $verify['at'];
            } elseif ($verify !== null && !empty($verify['broken']) && (int) $verify['at'] > $failedAt) {
                $failedAt = (int) $verify['at'];
                $failureType = $verify['type'];
                $source = 'verify';
            }
            if ($failedAt === 0) {
                return null;
            }
            $lastSent = (int) strtotime((string) $db->fetchOne("SELECT MAX(sent_at) FROM temp_mail WHERE status = 'sent'"));
            // Not the application.ini mtime: saving any Global Config setting can rewrite that file
            $settingsChanged = (int) $db->fetchOne('SELECT `value` FROM system_config WHERE config = ?', [self::MAIL_SETTINGS_CHANGED_CONFIG]);
            if ($failedAt > max($lastSent, $settingsChanged, $verifiedAt)) {
                return ['reason' => 'failing', 'type' => $failureType, 'when' => $failedAt, 'source' => $source];
            }
        } catch (Throwable) {
            // Without an answer, leave email available as before
        }
        return null;
    }

    /** Seconds the admin warning bar reuses one mailDeliveryProblem() answer. */
    private const MAIL_PROBLEM_CACHE_SECONDS = 120;

    /**
     * mailDeliveryProblem() for the admin warning bar, kept in the admin session
     * for two minutes so each page load does not repeat the queries. Saving or
     * verifying the email settings calls forgetMailDeliveryProblem().
     */
    public static function cachedMailDeliveryProblem(): ?array
    {
        $session = new Zend_Session_Namespace('administrators');
        $cached = $session->mailProblemCache;
        if (is_array($cached) && ($cached['at'] ?? 0) > time() - self::MAIL_PROBLEM_CACHE_SECONDS) {
            return $cached['problem'];
        }
        $problem = self::mailDeliveryProblem();
        $session->mailProblemCache = ['at' => time(), 'problem' => $problem];
        return $problem;
    }

    public static function forgetMailDeliveryProblem(): void
    {
        $session = new Zend_Session_Namespace('administrators');
        unset($session->mailProblemCache);
    }

    /** Days of contact messages counted while email was never set up, since there is no failure time. */
    public const UNEMAILED_CONTACT_DAYS = 30;

    /**
     * Contact form messages that reached no one by email, for the dashboard email bar.
     * The form saves every message to contact_us, so admins can still read them in
     * Contact Messages. Counts the messages since $problem['when'] while email is
     * failing, or from the last UNEMAILED_CONTACT_DAYS days while it is not set up.
     */
    public static function unemailedContactMessages(array $problem): int
    {
        // contacted_on is written with MySQL now(), so compare in MySQL's time zone too
        $failing = ($problem['reason'] ?? '') === 'failing';
        try {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            return (int) ($failing
                ? $db->fetchOne('SELECT COUNT(*) FROM contact_us WHERE contacted_on >= FROM_UNIXTIME(?)', [(int) $problem['when']])
                : $db->fetchOne('SELECT COUNT(*) FROM contact_us WHERE contacted_on >= NOW() - INTERVAL ? DAY', [self::UNEMAILED_CONTACT_DAYS]));
        } catch (Throwable) {
            return 0;
        }
    }

    /** system_config row that keeps the latest Verify Email Setup result. */
    private const MAIL_VERIFY_CONFIG = 'mail_last_verify';

    /** system_config row with the time updateMailSettings() last changed the SMTP sign-in settings. */
    private const MAIL_SETTINGS_CHANGED_CONFIG = 'mail_settings_changed';

    private static function saveSystemConfig(string $config, string $value, string $displayName): void
    {
        try {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            if ($db->fetchOne('SELECT 1 FROM system_config WHERE config = ?', [$config])) {
                $db->update('system_config', ['value' => $value], ['config = ?' => $config]);
            } else {
                $db->insert('system_config', ['config' => $config, 'value' => $value, 'display_name' => $displayName]);
            }
        } catch (Throwable $e) {
            Pt_Commons_LoggerUtility::logWarning("Could not save system_config {$config}: " . $e->getMessage());
        }
    }

    /**
     * The latest Verify Email Setup result, or null if it has never run.
     *
     * @return ?array{at: int, ok: bool, broken: bool, type: string, by: string, steps: array}
     */
    public static function lastMailVerification(): ?array
    {
        try {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $value = json_decode((string) $db->fetchOne('SELECT `value` FROM system_config WHERE config = ?', [self::MAIL_VERIFY_CONFIG]), true);
            return is_array($value) && isset($value['at']) ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Verify Email Setup: test the saved mail settings in three steps and keep the result.
     *
     * 1. login: connect to the SMTP server (or the dev mail trap) and sign in.
     * 2. send: send one test email straight to $recipient, not through the queue.
     * 3. bounce: open the bounce inbox folder. Skipped when bounce processing is off.
     *
     * $by names who ran it. The automatic check (scheduled-jobs/check-mail-setup.php)
     * passes $automatic and runs the login step only, so it needs no recipient.
     *
     * Each step is ['status' => pass|fail|skip, 'message' => translated text]. The
     * result passes when login passes and send does not fail. The bounce inbox does
     * not affect sending.
     *
     * @return array{ok: bool, at: int, steps: array<string, array{status: string, message: string}>, trapUrl: ?string}
     */
    public static function verifyMailSetup(string $recipient, string $by, bool $automatic = false): array
    {
        $steps = [];
        $failureType = '';
        $trapUrl = null;
        $dsn = null;
        $settings = self::getMailSettings();
        $conf = new Zend_Config_Ini(APPLICATION_PATH . '/configs/application.ini', APPLICATION_ENV);
        $devTrapDsn = trim((string) ($conf->email->devTrapDsn ?? ''));
        $server = '';
        if ($devTrapDsn !== '') {
            $parts = parse_url($devTrapDsn);
            if (!$parts || ($parts['scheme'] ?? '') !== 'smtp' || empty($parts['host'])) {
                $steps['login'] = ['status' => 'fail', 'message' => Pt_Commons_TranslateUtility::safeTranslate('email.devTrapDsn in application.ini is not a valid smtp:// address, so ePT sends no email.')];
                $failureType = 'invalid_dsn';
            } else {
                $dsn = $devTrapDsn;
                $server = $parts['host'] . (empty($parts['port']) ? '' : ':' . $parts['port']);
                $trapUrl = self::mailTrapWebUrl();
            }
        } elseif ($settings['host'] === '') {
            $steps['login'] = ['status' => 'fail', 'message' => Pt_Commons_TranslateUtility::safeTranslate('No SMTP host is set. Enter the mail server details and save them first.')];
            $failureType = 'not_configured';
        } else {
            $dsn = self::smtpDsn($settings);
            $server = $settings['host'] . ':' . ((int) $settings['port'] ?: 587);
        }

        $transport = null;
        if ($dsn !== null) {
            try {
                $transport = Symfony\Component\Mailer\Transport::fromDsn($dsn);
                if ($transport instanceof Symfony\Component\Mailer\Transport\Smtp\SmtpTransport) {
                    $stream = $transport->getStream();
                    if ($stream instanceof Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream) {
                        $stream->setTimeout(20);
                    }
                    $transport->start();
                }
                if ($devTrapDsn !== '') {
                    $message = sprintf(Pt_Commons_TranslateUtility::safeTranslate('Connected to the dev mail trap at %s. Mail from this server goes there, not to real inboxes.'), $server);
                } elseif ($settings['username'] === '') {
                    $message = sprintf(Pt_Commons_TranslateUtility::safeTranslate('Connected to %s. No username is set, so ePT sends without signing in.'), $server);
                } else {
                    $message = sprintf(Pt_Commons_TranslateUtility::safeTranslate('Connected to %s and signed in as %s.'), $server, $settings['username']);
                }
                $steps['login'] = ['status' => 'pass', 'message' => $message];
            } catch (Throwable $e) {
                $transport = null;
                $failureType = self::classifyMailFailure($e->getMessage());
                $steps['login'] = ['status' => 'fail', 'message' => self::mailFailureHint($failureType) . ' ' . sprintf(Pt_Commons_TranslateUtility::safeTranslate('The server said: %s'), $e->getMessage())];
            }
        }

        if ($automatic) {
            $steps['send'] = ['status' => 'skip', 'message' => Pt_Commons_TranslateUtility::safeTranslate('Not sent. The automatic check only signs in to the mail server.')];
        } elseif ($transport === null) {
            $steps['send'] = ['status' => 'skip', 'message' => Pt_Commons_TranslateUtility::safeTranslate('Not tried, because ePT could not sign in to the mail server.')];
        } elseif (self::validateEmail($recipient) === null) {
            $steps['send'] = ['status' => 'skip', 'message' => Pt_Commons_TranslateUtility::safeTranslate('Not tried, because no valid address was given for the test email.')];
        } elseif ($settings['fromEmail'] === '' && $devTrapDsn === '') {
            $steps['send'] = ['status' => 'fail', 'message' => Pt_Commons_TranslateUtility::safeTranslate('No From Email is set. Enter one and save it first.')];
            $failureType = 'other';
        } else {
            $fromEmail = $settings['fromEmail'] !== '' ? $settings['fromEmail'] : 'ept@localhost';
            $fromName = $settings['fromName'] !== '' ? $settings['fromName'] : 'ePT';
            $domain = rtrim(self::readIniValue('domain'), '/');
            $html = '<p>' . htmlspecialchars(Pt_Commons_TranslateUtility::safeTranslate('This is a test email from ePT. It confirms that ePT can send email with the saved mail settings.'), ENT_QUOTES, 'UTF-8') . '</p>'
                . '<p>' . htmlspecialchars(sprintf(Pt_Commons_TranslateUtility::safeTranslate('Sent from %s by Verify Email Setup in Global Config on %s.'), $domain !== '' ? $domain : 'ePT', date('d-M-Y H:i T')), ENT_QUOTES, 'UTF-8') . '</p>'
                . '<p>' . htmlspecialchars(Pt_Commons_TranslateUtility::safeTranslate('No action is needed.'), ENT_QUOTES, 'UTF-8') . '</p>';
            try {
                $email = (new Symfony\Component\Mime\Email())
                    ->from(new Symfony\Component\Mime\Address($fromEmail, $fromName))
                    ->to($recipient)
                    ->subject(Pt_Commons_TranslateUtility::safeTranslate('ePT test email'))
                    ->html($html)
                    ->text(html_entity_decode(strip_tags(str_replace('</p>', "\n\n", $html)), ENT_QUOTES, 'UTF-8'));
                $transport->send($email);
                $steps['send'] = ['status' => 'pass', 'message' => $devTrapDsn !== ''
                    ? sprintf(Pt_Commons_TranslateUtility::safeTranslate('Sent a test email to %s. The dev mail trap caught it.'), $recipient)
                    : sprintf(Pt_Commons_TranslateUtility::safeTranslate('Sent a test email to %s. Check that it arrives. If it is not in the inbox, look in the spam folder.'), $recipient)];
            } catch (Throwable $e) {
                $failureType = self::classifyMailFailure($e->getMessage());
                $steps['send'] = ['status' => 'fail', 'message' => self::mailFailureHint($failureType) . ' ' . sprintf(Pt_Commons_TranslateUtility::safeTranslate('The server said: %s'), $e->getMessage())];
            }
        }
        try {
            if ($transport instanceof Symfony\Component\Mailer\Transport\Smtp\SmtpTransport) {
                $transport->stop();
            }
        } catch (Throwable) {
            // the test email has gone or failed already
        }

        $bounce = self::getBounceSettings(true);
        if ($automatic) {
            $steps['bounce'] = ['status' => 'skip', 'message' => Pt_Commons_TranslateUtility::safeTranslate('Not checked. The automatic check only signs in to the mail server.')];
        } elseif ($bounce['host'] === '') {
            $steps['bounce'] = ['status' => 'skip', 'message' => Pt_Commons_TranslateUtility::safeTranslate('Bounce processing is off, because no IMAP Host is set.')];
        } else {
            try {
                $storage = new Zend_Mail_Storage_Imap(self::bounceImapParams($bounce));
                $count = $storage->countMessages();
                $storage->close();
                $steps['bounce'] = ['status' => 'pass', 'message' => sprintf(Pt_Commons_TranslateUtility::safeTranslate('Opened the %s folder on %s as %s. It holds %d messages.'), $bounce['folder'], $bounce['host'], $bounce['username'], $count)];
            } catch (Throwable $e) {
                $steps['bounce'] = ['status' => 'fail', 'message' => sprintf(Pt_Commons_TranslateUtility::safeTranslate('Could not open the bounce inbox: %s'), $e->getMessage())];
            }
        }

        // A skipped send (automatic check, no recipient) still leaves a working login
        $ok = $steps['login']['status'] === 'pass' && $steps['send']['status'] !== 'fail';
        $result = [
            'at' => time(),
            'ok' => $ok,
            // A rejected admin address says nothing about the mail settings themselves
            'broken' => !$ok && !in_array($failureType, ['', 'not_configured', 'bad-recipient'], true),
            'type' => $failureType,
            'by' => $by,
            'auto' => $automatic,
            'steps' => $steps,
        ];
        $value = (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::saveSystemConfig(self::MAIL_VERIFY_CONFIG, $value, 'Latest Verify Email Setup result');
        return $result + ['trapUrl' => $trapUrl];
    }

    /** What to check first for a failure type from classifyMailFailure(). */
    private static function mailFailureHint(string $type): string
    {
        return match ($type) {
            'smtp-auth' => Pt_Commons_TranslateUtility::safeTranslate('The mail server refused the username or password. Gmail and Microsoft 365 need an app password, not the account password.'),
            'connectivity' => Pt_Commons_TranslateUtility::safeTranslate('ePT could not reach the mail server. Check the host, port and encryption, and that this server allows outgoing connections on that port.'),
            'bad-recipient' => Pt_Commons_TranslateUtility::safeTranslate('The mail server refused the recipient address.'),
            'rate-limit' => Pt_Commons_TranslateUtility::safeTranslate('The mail server has hit its sending limit. Try again later.'),
            default => Pt_Commons_TranslateUtility::safeTranslate('The mail server refused the request.'),
        };
    }

    /**
     * Mark a temp_mail row as failed with an optional failure reason.
     */
    public static function markTempMailFailed(
        int $tempId,
        string $failureReason
    ): void {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $failureReason = mb_substr($failureReason, 0, 1024); // keep it bounded
        $failureType = self::classifyMailFailure($failureReason);

        $db->update(
            'temp_mail',
            [
                'status' => 'failed',
                'failure_reason' => $failureReason,
                'failure_type' => $failureType,
                'updated_at' => new Zend_Db_Expr('NOW()'),
            ],
            ['temp_id = ?' => $tempId]
        );
    }

    /**
     * Validate and normalize an email address
     *
     * Requires a valid TLD (e.g., .com, .org, .net) in the domain
     * Rejects single-word domains without TLD (e.g., user@ept, user@localhost)
     *
     * @param string $email The email address to validate
     * @return string|null Normalized email on success, null on failure
     */
    public static function validateEmail(string $email): ?string
    {
        static $cache = []; // Memoize results per-process for performance

        $original = trim($email);
        if ($original === '') {
            return null;
        }

        try {
            // Extract email from "Name <user@host>" format
            if (preg_match('/<([^>]+)>/', $original, $m)) {
                $original = trim($m[1]);
            }

            // Strip wrapping quotes and whitespace
            $email = trim($original, " \t\n\r\0\x0B\"'");

            // Split into local and domain parts
            $at = strrpos($email, '@');
            if ($at === false || $at === 0 || $at === strlen($email) - 1) {
                // No @ sign, or @ is at start/end
                return null;
            }

            $local = substr($email, 0, $at);
            $domain = substr($email, $at + 1);

            // Validate local part is not empty
            if ($local === '') {
                return null;
            }

            // Normalize domain using IDN (Internationalized Domain Names) if available
            if (function_exists('idn_to_ascii')) {
                try {
                    // PHP 8.1+ requires INTL_IDNA_VARIANT_UTS46
                    if (defined('INTL_IDNA_VARIANT_UTS46')) {
                        $ascii = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
                    } else {
                        $ascii = idn_to_ascii($domain, IDNA_DEFAULT);
                    }
                    if ($ascii !== false) {
                        $domain = $ascii;
                    }
                } catch (Throwable $e) {
                    // IDN conversion failed, continue with original domain
                    Pt_Commons_LoggerUtility::logWarning("IDN conversion failed for domain '{$domain}': " . $e->getMessage(), [
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                    ]);
                }
            }

            // Normalize domain to lowercase
            $domain = strtolower($domain);

            // CRITICAL: Require domain to have at least one dot (to have a TLD)
            // This rejects emails like user@ept, user@localhost
            // This accepts emails like user@example.com, user@mail.ept.com
            if (strpos($domain, '.') === false) {
                Pt_Commons_LoggerUtility::logWarning("Email rejected - no TLD found: {$email}");
                return null;
            }

            // Validate domain has valid TLD (at least 2 characters after last dot)
            $lastDot = strrpos($domain, '.');
            if ($lastDot === false || $lastDot === strlen($domain) - 1) {
                Pt_Commons_LoggerUtility::logWarning("Email rejected - invalid TLD position: {$email}");
                return null;
            }

            $tld = substr($domain, $lastDot + 1);
            if (strlen($tld) < 2 || !preg_match('/^[a-z]{2,}$/', $tld)) {
                Pt_Commons_LoggerUtility::logWarning("Email rejected - invalid TLD '{$tld}': {$email}");
                return null;
            }

            $normalized = $local . '@' . $domain;
            $key = strtolower($normalized);

            // Use cache to avoid revalidating the same email multiple times
            if (!isset($cache[$key])) {
                // Use PHP's built-in filter which now will pass because domain has TLD
                $isValid = filter_var($normalized, FILTER_VALIDATE_EMAIL) !== false;

                // Additional validation checks
                if ($isValid) {
                    // RFC 5321 length limits
                    if (strlen($local) > 64 || strlen($domain) > 255) {
                        $isValid = false;
                    }

                    // Check for consecutive dots in local part
                    if (strpos($local, '..') !== false) {
                        $isValid = false;
                    }

                    // Check if local part starts or ends with a dot
                    if ($local[0] === '.' || $local[strlen($local) - 1] === '.') {
                        $isValid = false;
                    }
                }

                $cache[$key] = $isValid;
            }

            return $cache[$key] ? $normalized : null;
        } catch (Throwable $e) {
            // Log unexpected errors and return null
            Pt_Commons_LoggerUtility::logWarning("Error validating email '{$email}': " . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return null;
        }
    }

    public static function makeDirectory($path, $mode = 0755, $recursive = true): bool
    {
        $filesystem = new Filesystem();

        if ($filesystem->exists($path)) {
            return true; // Directory already exists
        }

        try {
            $filesystem->mkdir($path, $mode); // Handles recursive creation automatically
            return true;
        } catch (Throwable $exception) {
            return false; // Directory creation failed
        }
    }

    public static function removeDirectory($dirname): bool
    {
        if (!file_exists($dirname)) {
            return false;
        }

        if (is_file($dirname) || is_link($dirname)) {
            return unlink($dirname);
        }

        $dir = dir($dirname);
        while (false !== ($entry = $dir->read())) {
            if ($entry == '.' || $entry == '..') {
                continue;
            }

            $fullPath = $dirname . DIRECTORY_SEPARATOR . $entry;
            if (!self::removeDirectory($fullPath)) {
                $dir->close(); // Close the directory handle if a recursive delete fails.
                return false;
            }
        }

        $dir->close();
        return rmdir($dirname);
    }

    public function svgRectPertangeToHeightConverter($score, $svgHeight = 100, $topOffset = 20)
    {
        return $svgHeight + $topOffset - $score;
    }
    public static function flattenPdf($inputFilePath, $outputFilePath, $deleteOriginal = true)
    {
        $command = 'pdftk ' . escapeshellarg($inputFilePath) . ' output ' . escapeshellarg($outputFilePath) . ' flatten 2>&1';

        // exec() returns pdftk's own exit status. The old code ran `echo $?` in a fresh
        // shell, which is always 0, so a failed flatten went unnoticed and the report
        // was left missing or unflattened.
        $output = [];
        $returnCode = 0;
        exec($command, $output, $returnCode);
        if ($returnCode !== 0 || !is_file($outputFilePath)) {
            throw new RuntimeException('pdftk error (exit ' . $returnCode . '): ' . implode("\n", $output));
        }

        // Check the unescaped path: the escaped one has quotes in it and never exists,
        // so the temporary file was never removed here.
        if ($deleteOriginal && is_file($inputFilePath)) {
            unlink($inputFilePath);
        }
    }

    /**
     * bcrypt hash of DEFAULT_PASSWORD. At cost 14 one hash takes ~0.8s, so it is
     * made once and kept for the request, and for the login session when one is open.
     */
    public static function defaultPasswordHash(): string
    {
        static $hash = null;
        if ($hash !== null) {
            return $hash;
        }
        if (!Zend_Session::isStarted() || !Zend_Session::isWritable()) {
            return $hash = self::passwordHash(DEFAULT_PASSWORD);
        }
        $session = new Zend_Session_Namespace('defaultPassword');
        return $hash = $session->hash ??= self::passwordHash(DEFAULT_PASSWORD);
    }

    public static function passwordHash($password)
    {
        if (empty($password)) {
            return null;
        }

        // Check if the password appears to be already hashed
        if (self::isBcryptHash($password)) {
            return $password;
        }

        $options = ['cost' => 14];
        return password_hash((string) $password, PASSWORD_BCRYPT, $options);
    }

    /**
     * Check if the given string is a BCRYPT hash
     */
    private static function isBcryptHash($string)
    {
        return preg_match('/^\$2[ayb]\$\d{2}\$.{53}$/', $string);
    }

    public function validatePassword($password, $name = null, $email = null, $minLength = 8, $requireSymbols = false)
    {
        // Validate input types
        if (!is_string($password)) {
            return $this->translator->_('Password must be a string.');
        }

        // Check length - use mb_strlen for proper multibyte character support
        if (mb_strlen($password, 'UTF-8') < $minLength) {
            return $this->translator->_("Password must be at least {$minLength} characters long.");
        }

        // Check maximum length to prevent DoS attacks
        if (mb_strlen($password, 'UTF-8') > 128) {
            return $this->translator->_('Password must not exceed 128 characters.');
        }

        // Check for at least one letter
        if (!preg_match('/[a-zA-Z]/', $password)) {
            return $this->translator->_('Password must contain at least one letter.');
        }

        // Check for at least one number
        if (!preg_match('/[0-9]/', $password)) {
            return $this->translator->_('Password must contain at least one number.');
        }

        // Check for symbols if required
        if ($requireSymbols && !preg_match('/[\W_]/', $password)) {
            return $this->translator->_('Password must contain at least one symbol.');
        }

        // Check against name parts (minimum 3 characters to avoid false positives)
        if (!empty($name) && is_string($name)) {
            $nameParts = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);

            foreach ($nameParts as $part) {
                // Only check parts that are 3+ characters
                if (mb_strlen($part, 'UTF-8') >= 3) {
                    if (stripos($password, $part) !== false) {
                        return $this->translator->_('Password must not contain parts of your name.');
                    }
                }
            }
        }

        // Check against email local part (minimum 3 characters)
        if (!empty($email) && is_string($email)) {
            $emailParts = explode('@', $email, 2);

            if (isset($emailParts[0]) && !empty($emailParts[0])) {
                $emailLocal = $emailParts[0];

                // Split email local part by common separators
                $localParts = preg_split('/[._\-+]/', $emailLocal, -1, PREG_SPLIT_NO_EMPTY);

                foreach ($localParts as $part) {
                    // Only check parts that are 3+ characters
                    if (mb_strlen($part, 'UTF-8') >= 3) {
                        if (stripos($password, $part) !== false) {
                            return $this->translator->_('Password must not contain parts of your email address.');
                        }
                    }
                }
            }
        }

        // Check for common weak patterns
        $weakPatterns = [
            '/^(.)\1+$/',           // All same character (e.g., "aaaaaaaa")
            '/^(..+)\1+$/',         // Repeating patterns (e.g., "abcabcabc")
            '/^(?:0123|1234|2345|3456|4567|5678|6789|7890)+/', // Sequential numbers
            '/^(?:abcd|bcde|cdef|defg|efgh|fghi|ghij|hijk|ijkl|jklm|klmn|lmno|mnop|nopq|opqr|pqrs|qrst|rstu|stuv|tuvw|uvwx|vwxy|wxyz)+/i', // Sequential letters
        ];

        foreach ($weakPatterns as $pattern) {
            if (preg_match($pattern, $password)) {
                return $this->translator->_('Password is too weak. Please choose a more complex password.');
            }
        }

        return 'success';
    }

    public static function displayProgressBar($current, $total = null, $size = 30)
    {
        static $startTime;

        // Start the timer
        if (empty($startTime)) {
            $startTime = time();
        }

        // Calculate elapsed time
        $elapsed = time() - $startTime;

        if ($total !== null) {
            // Calculate the percentage
            $progress = $current / $total;
            $bar = floor($progress * $size);

            // Generate the progress bar string
            $progressBar = str_repeat('=', $bar) . str_repeat(' ', $size - $bar);

            // Output the progress bar
            printf("\r[%s] %d%% Complete (%d/%d) - %d sec elapsed", $progressBar, $progress * 100, $current, $total, $elapsed);
        } else {
            // Output the current progress without percentage
            printf("\rProcessed %d items - %d sec elapsed", $current, $elapsed);
        }

        // Flush output
        if ($total !== null && $current === $total) {
            echo "\n";
        }
    }

    /**
     * True when the file may be uploaded, otherwise the reason. Kept for older
     * callers; the checks themselves live in Pt_Commons_Upload.
     *
     * @return bool|string
     */
    public static function isFileAllowedToUpload($file, array $allowedExtensions)
    {
        return Pt_Commons_Upload::check(is_array($file) ? $file : null, $allowedExtensions) ?? true;
    }

    /**
     * Stores participant response attachments with a server-generated name so public downloads
     * never depend on attacker-controlled filenames or unvalidated extensions.
     *
     * @param array $file The raw file array from $_FILES
     * @param string $baseFolder The scheme-specific upload folder under UPLOAD_PATH
     * @param string $schemeCode The sanitized scheme code
     * @param string $participantId The sanitized participant identifier
     * @param int $maxFileSize Maximum allowed file size in bytes
     * @return string Empty string on validation failure, otherwise the relative upload path
     */
    public static function storeParticipantResponseAttachment(
        array $file,
        string $baseFolder,
        string $schemeCode,
        string $participantId,
        int $maxFileSize = 5000000
    ): string {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return '';
        }

        if (($file['size'] ?? 0) > $maxFileSize) {
            return '';
        }

        $allowedExtensions = ['pdf', 'csv', 'txt', 'xls', 'xlsx', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'gif'];
        if (Pt_Commons_Upload::check($file, $allowedExtensions) !== null) {
            return '';
        }

        $relativeDirectory = $baseFolder . DIRECTORY_SEPARATOR . $schemeCode . DIRECTORY_SEPARATOR . $participantId;
        $targetDirectory = self::buildSafePath(UPLOAD_PATH, [$baseFolder, $schemeCode, $participantId]);
        if ($targetDirectory === false) {
            return '';
        }

        foreach (glob($targetDirectory . DIRECTORY_SEPARATOR . '*{,.}*', GLOB_BRACE) ?: [] as $existingFile) {
            if (is_file($existingFile)) {
                unlink($existingFile);
            }
        }

        $storedFilename = Pt_Commons_Upload::store($file, $targetDirectory, $allowedExtensions);
        if ($storedFilename === null) {
            return '';
        }

        return $relativeDirectory . DIRECTORY_SEPARATOR . $storedFilename;
    }

    /**
     * Safely constructs a file path by combining predefined and user-supplied components.
     * Recursively creates the folder structure if it doesn't exist.
     *
     * @param string $baseDirectory The predefined base directory.
     * @param array $pathComponents An array of path components, where some may be user-supplied.
     * @return string|bool Returns the constructed, sanitized path if valid, or false if the path is invalid.
     */
    public static function buildSafePath($baseDirectory, array $pathComponents)
    {
        if (!is_dir($baseDirectory) && !self::makeDirectory($baseDirectory)) {
            return false; // Failed to create the directory
        }

        // Normalize the base directory
        $baseDirectory = realpath($baseDirectory);

        // Clean and sanitize each component of the path
        $cleanComponents = [];
        foreach ($pathComponents as $component) {
            // Remove dangerous characters from user-supplied components
            $cleanComponent = preg_replace('/[^a-zA-Z0-9-_]/', '', $component);
            $cleanComponents[] = $cleanComponent;
        }

        // Join the base directory with the cleaned components to create the full path
        $fullPath = $baseDirectory . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $cleanComponents);

        // Check if the directory exists, if not, create it recursively
        if (!is_dir($fullPath) && !self::makeDirectory($fullPath)) {
            return false; // Failed to create the directory
        }

        return realpath($fullPath); // Clean and validated path
    }

    /**
     * Cleans up the input file name, removing any unsafe characters and returning the base file name with its extension.
     *
     * @param string $filePath The input file name or full path.
     * @return string The cleaned base file name with its extension.
     */
    public static function cleanFileName($filePath)
    {
        // Extract the base file name (removes the path if provided)
        $baseFileName = basename($filePath);

        // Separate the file name from its extension
        $extension = strtolower(pathinfo($baseFileName, PATHINFO_EXTENSION));
        $fileNameWithoutExtension = pathinfo($baseFileName, PATHINFO_FILENAME);

        // Clean the file name, keeping only alphanumeric characters, dashes, and underscores
        $cleanFileName = preg_replace('/[^a-zA-Z0-9-_]/', '', $fileNameWithoutExtension);

        // Reconstruct the file name with its extension
        return $cleanFileName . ($extension ? ".$extension" : '');
    }

    public function stringToCamelCase($string, $character = ' ')
    {
        // Split the string by underscores
        $words = explode($character, $string);

        // Convert the first word to lowercase (for lowerCamelCase)
        $camelCaseString = strtolower(array_shift($words));

        // Capitalize the first letter of each remaining word
        $camelCaseString .= implode('', array_map('ucfirst', $words));

        return $camelCaseString;
    }

    public function dataToZippedFile(string $stringData, string $fileName): bool
    {
        if (empty($stringData) || empty($fileName)) {
            return false;
        }

        $zip = new ZipArchive();
        $zipPath = "$fileName.zip";

        if ($zip->open($zipPath, ZipArchive::CREATE) === true) {
            $zip->addFromString(basename($fileName), $stringData);
            $result = $zip->status == ZipArchive::ER_OK;
            $zip->close();
            return $result;
        }

        return false;
    }

    private function maybeDecodeJson($value)
    {
        if (!is_string($value)) {
            return $value;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || !in_array($trimmed[0], ['[', '{'], true)) {
            return $value; // not JSON-shaped, leave as-is
        }
        $decoded = Pt_Commons_JsonUtility::safeDecode($value);
        // require a non-empty result, not just "not null"
        return (is_array($decoded) && !empty($decoded)) ? $decoded : $value;
    }

    public function fetchAjaxDropdownList($params)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // Table and column names arrive from the browser. Only the lookups the
        // admin pages use are allowed: table => columns.
        $allowedLookups = [
            'participant' => ['institute_name', 'region', 'state', 'district', 'city', 'network_tier', 'affiliation'],
            'countries' => ['id', 'iso_name'],
            'r_site_type' => ['r_stid', 'site_type'],
            'r_enrolled_programs' => ['r_epid', 'enrolled_programs'],
        ];
        $allowedColumns = $allowedLookups[$params['tableName'] ?? ''] ?? [];
        if (!in_array($params['returnId'] ?? '', $allowedColumns, true)) {
            return [];
        }

        if (isset($params['concat'])) {
            $params['concat'] = $this->maybeDecodeJson($params['concat']);
        }
        if (isset($params['fieldNames'])) {
            $params['fieldNames'] = $this->maybeDecodeJson($params['fieldNames']);
        }
        $params['fieldNames'] = array_values(array_intersect((array) ($params['fieldNames'] ?? []), $allowedColumns));

        // Handle concat fields properly
        $concat = [];
        $concatFields = is_array($params['concat'] ?? null) ? $params['concat'] : [$params['concat'] ?? ''];
        foreach ($concatFields as $field) {
            if (!in_array($field, $allowedColumns, true)) {
                continue;
            }
            $concat[] = "COALESCE(`$field`,'')";
        }

        if (empty($concat)) {
            return [];
        }

        // Build the SQL query
        $sql = $db->select()->from($params['tableName'], [
            $params['returnId'],
            'concat' => new Zend_Db_Expr('CONCAT(' . implode(", ' ', ", $concat) . ')'),
        ]);

        // Handle search across multiple fields properly
        if (isset($params['search']) && !empty($params['search'])) {
            // Escape the search term to prevent SQL injection
            $searchTerm = $db->quote('%' . $params['search'] . '%');

            // Search across the allowed fields
            $searchConditions = [];
            foreach ($params['fieldNames'] as $field) {
                $searchConditions[] = "`$field` LIKE $searchTerm";
            }
            if (!empty($searchConditions)) {
                $sql = $sql->where('(' . implode(' OR ', $searchConditions) . ')');
            }
        }

        // Group by primary key to avoid duplicates
        $sql = $sql->group($params['returnId']);

        // Add ordering for better UX
        $sql = $sql->order('concat ASC');

        // Add pagination if needed
        if (isset($params['page'])) {
            $page = (int) $params['page'];
            $limit = 10;
            $offset = ($page - 1) * $limit;
            $sql = $sql->limit($limit, $offset);
        }
        return $db->fetchAll($sql);
    }

    public static function isValidEmail(string $email, array $excludedDomains = []): bool
    {
        // Check email syntax
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        // Extract domain
        $domain = substr(strrchr($email, '@'), 1);

        // Check if the domain is in the excluded list
        if (in_array(strtolower($domain), array_map('strtolower', $excludedDomains), true)) {
            return false;
        }

        // Check DNS records for the domain
        if (!self::domainReceivesMail($domain)) {
            return false;
        }

        return true;
    }

    /**
     * Compute email sending health from temp_mail.
     *
     * @param Zend_Db_Adapter_Abstract $db
     * @param array $options {
     *      @type int   $days             Look-back window in days (default 7)
     *      @type int   $min_total        Min emails in window before we care (default 20)
     *      @type float $warn_threshold   Failure ratio for "warning" (default 0.05 = 5%)
     *      @type float $critical_threshold Failure ratio for "critical" (default 0.15 = 15%)
     * }
     * @return array {
     *      @type int    window_days
     *      @type string window_from
     *      @type string window_to
     *      @type int    sent
     *      @type int    failed
     *      @type int    pending
     *      @type int    in_flight
     *      @type int    total_considered   sent + failed
     *      @type float  failure_rate       0.0–1.0
     *      @type string severity           'ok'|'warning'|'critical'
     *      @type string summary            Human-readable summary
     *      @type array  breakdown          [ [ 'failure_type' => 'smtp-auth', 'count' => 10 ], ... ]
     * }
     */
    public static function getEmailQueueHealth(array $options = []): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $days = isset($options['days']) ? (int) $options['days'] : 7;
        $minTotal = isset($options['min_total']) ? (int) $options['min_total'] : 20;
        $warnThreshold = isset($options['warn_threshold']) ? (float) $options['warn_threshold'] : 0.05;
        $criticalThreshold = isset($options['critical_threshold']) ? (float) $options['critical_threshold'] : 0.15;

        if ($days < 1) {
            $days = 1;
        }

        // Time window (DB-side)
        $windowExpr = sprintf('NOW() - INTERVAL %d DAY', $days);

        // Totals
        $sqlTotals = "
            SELECT
                SUM(status = 'sent')                         AS sent_count,
                SUM(status IN ('failed','not-sent'))         AS failed_count,
                SUM(status = 'pending')                      AS pending_count,
                SUM(status = 'picked-to-process')            AS inflight_count
            FROM temp_mail
            WHERE queued_on >= {$windowExpr}
        ";

        $row = $db->fetchRow($sqlTotals) ?: [];

        $sent = (int) ($row['sent_count'] ?? 0);
        $failed = (int) ($row['failed_count'] ?? 0);
        $pending = (int) ($row['pending_count'] ?? 0);
        $inFlight = (int) ($row['inflight_count'] ?? 0);

        $totalConsidered = $sent + $failed;
        $failureRate = $totalConsidered > 0 ? ($failed / $totalConsidered) : 0.0;

        // Breakdown by failure_type
        $sqlBreakdown = "
            SELECT
                COALESCE(failure_type, 'other') AS failure_type,
                COUNT(*) AS cnt
            FROM temp_mail
            WHERE status IN ('failed','not-sent')
              AND queued_on >= {$windowExpr}
            GROUP BY failure_type
            ORDER BY cnt DESC
        ";
        $breakdown = $db->fetchAll($sqlBreakdown) ?: [];

        // Determine severity
        $severity = 'ok';
        if ($totalConsidered >= $minTotal && $failed > 0) {
            if ($failureRate >= $criticalThreshold) {
                $severity = 'critical';
            } elseif ($failureRate >= $warnThreshold) {
                $severity = 'warning';
            }
        }

        // Human-readable summary
        $percent = $failureRate * 100;
        if ($totalConsidered === 0 && $pending === 0 && $inFlight === 0) {
            $summary = sprintf(
                'No email activity in the last %d day(s).',
                $days
            );
        } elseif ($totalConsidered === 0) {
            $summary = sprintf(
                'No emails completed in the last %d day(s). Pending: %d, In-flight: %d.',
                $days,
                $pending,
                $inFlight
            );
        } else {
            $summary = sprintf(
                '%d of %d emails (%.1f%%) failed in the last %d day(s). Pending: %d, In-flight: %d.',
                $failed,
                $totalConsidered,
                $percent,
                $days,
                $pending,
                $inFlight
            );
        }

        // Window timestamps (PHP-side, for display)
        $now = new DateTimeImmutable('now');
        $from = $now->sub(new DateInterval('P' . $days . 'D'));

        return [
            'window_days' => $days,
            'window_from' => $from->format('Y-m-d H:i:s'),
            'window_to' => $now->format('Y-m-d H:i:s'),
            'sent' => $sent,
            'failed' => $failed,
            'pending' => $pending,
            'in_flight' => $inFlight,
            'total_considered' => $totalConsidered,
            'failure_rate' => $failureRate,
            'severity' => $severity,
            'summary' => $summary,
            'breakdown' => $breakdown,
            'config' => [
                'min_total' => $minTotal,
                'warn_threshold' => $warnThreshold,
                'critical_threshold' => $criticalThreshold,
            ],
        ];
    }

    public function getEmailFailureInGrid($search)
    {
        $db = new Application_Model_DbTable_TempMail();
        return $db->fetchEmailFailureInGrid($search);
    }

    public static function makeFileNameFriendly($str, $toLowerCase = false)
    {
        // Report data arrives HTML-escaped, so Murang&#039;a must name the file
        // MURANGA, not MURANG039A
        $str = html_entity_decode((string) $str, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Remove special characters except hyphens
        $str = preg_replace('/[^a-zA-Z0-9\-]/', '', trim($str));

        // Convert spaces to hyphens
        $str = str_replace(' ', '-', $str);

        // Convert multiple hyphens into one
        $str = preg_replace('/-+/', '-', $str);

        if ($toLowerCase === true) {
            // Convert to lowercase
            $str = strtolower($str);
        }

        return $str;
    }

    public static function fileExists($filePath): bool
    {
        return !empty($filePath) && file_exists($filePath) && !is_dir($filePath) && filesize($filePath) > 0;
    }

    public function saveConfigByName($value, $name)
    {
        $globalConfigDb = new Application_Model_DbTable_GlobalConfig();
        return $globalConfigDb->saveConfigByName($value, $name);
    }

    public function saveSchemeConfigByName($value, $name)
    {
        $sc = new Application_Model_DbTable_SchemeConfig();
        $sc->saveSchemeConfigByName($value, $name);
    }

    public static function getSchemeConfig($name)
    {
        return Pt_Commons_SchemeConfig::get($name);
    }

    public static function getEptOverview()
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $activeParticipants = (int) $db->fetchOne(
            $db->select()
                ->from('participant', new Zend_Db_Expr('COUNT(*)'))
                ->where('status = ?', 'active')
        );

        $shipmentTotals = $db->fetchRow(
            $db->select()
                ->from('shipment', [
                    'total' => new Zend_Db_Expr('COUNT(*)'),
                    'finalized' => new Zend_Db_Expr("SUM(status = 'finalized')"),
                    'this_year' => new Zend_Db_Expr('SUM(YEAR(shipment_date) = YEAR(CURDATE()))'),
                    'last_12_months' => new Zend_Db_Expr('SUM(shipment_date >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) AND shipment_date <= CURDATE())'),
                ])
                ->where('status != ?', 'pending')
        );

        $edgeShipmentCols = [
            'shipment_date',
            'shipment_code',
            'scheme_type',
        ];
        $edgeSelect = $db->select()
            ->from(['s' => 'shipment'], $edgeShipmentCols)
            ->joinLeft(['sl' => 'scheme_list'], 's.scheme_type = sl.scheme_id', ['scheme_name'])
            ->where('s.status != ?', 'pending')
            ->where('s.shipment_date IS NOT NULL')
            ->where("s.shipment_date != '0000-00-00'")
            ->limit(1);

        $oldestShipment = $db->fetchRow((clone $edgeSelect)->order('s.shipment_date ASC'));
        $latestShipment = $db->fetchRow((clone $edgeSelect)->order('s.shipment_date DESC'));

        $activeSchemes = $db->fetchAll(
            $db->select()
                ->from('scheme_list', ['scheme_id', 'scheme_name'])
                ->where('status = ?', 'active')
                ->order('scheme_name')
        );

        $shipmentsPerScheme = $db->fetchAll(
            $db->select()
                ->from(['s' => 'shipment'], [
                    'scheme_type' => 's.scheme_type',
                    'shipment_count' => new Zend_Db_Expr('COUNT(*)'),
                ])
                ->joinLeft(['sl' => 'scheme_list'], 's.scheme_type = sl.scheme_id', ['scheme_name'])
                ->where('s.status != ?', 'pending')
                ->group('s.scheme_type')
                ->order('sl.scheme_name')
        );

        $participantsPerScheme = $db->fetchAll(
            $db->select()
                ->from(['s' => 'shipment'], [
                    'scheme_type' => 's.scheme_type',
                    'participant_count' => new Zend_Db_Expr('COUNT(DISTINCT sp.participant_id)'),
                ])
                ->join(['sp' => 'shipment_participant_map'], 'sp.shipment_id = s.shipment_id', [])
                ->joinLeft(['sl' => 'scheme_list'], 's.scheme_type = sl.scheme_id', ['scheme_name'])
                ->where('s.status != ?', 'pending')
                ->group('s.scheme_type')
                ->order('sl.scheme_name')
        );

        $schemeRows = [];
        foreach ($shipmentsPerScheme as $row) {
            $key = $row['scheme_type'];
            $schemeRows[$key] = [
                'scheme_type' => $key,
                'scheme_name' => $row['scheme_name'] ?: strtoupper($key),
                'shipment_count' => (int) $row['shipment_count'],
                'participant_count' => 0,
            ];
        }
        foreach ($participantsPerScheme as $row) {
            $key = $row['scheme_type'];
            if (!isset($schemeRows[$key])) {
                $schemeRows[$key] = [
                    'scheme_type' => $key,
                    'scheme_name' => $row['scheme_name'] ?: strtoupper($key),
                    'shipment_count' => 0,
                    'participant_count' => 0,
                ];
            }
            $schemeRows[$key]['participant_count'] = (int) $row['participant_count'];
        }
        ksort($schemeRows);

        return [
            'active_participants' => $activeParticipants,
            'total_shipments' => (int) ($shipmentTotals['total'] ?? 0),
            'finalized_shipments' => (int) ($shipmentTotals['finalized'] ?? 0),
            'shipments_this_year' => (int) ($shipmentTotals['this_year'] ?? 0),
            'shipments_last_12_months' => (int) ($shipmentTotals['last_12_months'] ?? 0),
            'oldest_shipment' => $oldestShipment ?: null,
            'latest_shipment' => $latestShipment ?: null,
            'active_schemes' => $activeSchemes,
            'scheme_breakdown' => array_values($schemeRows),
        ];
    }

    public function getAllPossibleResultsInGrid($parameters)
    {
        $schemeDb = new Application_Model_DbTable_SchemeList();
        return $schemeDb->fetchAllPossibleResultsInGrid($parameters);
    }

    public function savePossibleResultsTest($params)
    {
        $schemeDb = new Application_Model_DbTable_SchemeList();
        return $schemeDb->savePossibleResultsTestDetails($params);
    }

    public function getPossibleResultById($id)
    {
        $schemeDb = new Application_Model_DbTable_SchemeList();
        return $schemeDb->fetchPossibleResultById($id);
    }

    public function saveDownloadedHistoryDetails($params, $userId)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        return $db->insert(
            'track_report_downloaded_history',
            [
            'report_type' => $params['report_type'] ?? null,
            'shipment_id' => is_array($params) && isset($params['shipment_id']) ? $params['shipment_id'] : null,
            'downloaded_by' => $userId,
            'downloaded_on' => new Zend_Db_Expr('NOW()'),
        ]
        );
    }
}
