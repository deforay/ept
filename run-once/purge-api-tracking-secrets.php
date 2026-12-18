<?php

// Remove passwords and auth tokens kept by API tracking before log redaction.
// Until then, uploads/track-api kept each API request and reply in full: the
// sign-in password ("key") and every auth token. This deletes those request and
// reply copies, and hides tokens in the stored track_api_requests.api_url.
// The track_api_requests rows stay, so the API history page still lists every
// call. Opening an old call shows an empty request and reply.
// Safe to re-run. A rerun also deletes copies written since, which are
// already redacted. api_url is rewritten only where redaction changes it.

require_once __DIR__ . '/../cli-bootstrap.php';

try {
    $folder = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'track-api';
    $failedTotal = 0;
    foreach (['requests', 'responses'] as $kind) {
        $deleted = 0;
        $failed = 0;
        foreach (glob($folder . DIRECTORY_SEPARATOR . $kind . DIRECTORY_SEPARATOR . '*.json.zip') ?: [] as $file) {
            if (@unlink($file)) {
                $deleted++;
            } else {
                $failed++;
            }
        }
        echo "track-api/$kind: $deleted copy(ies) deleted" . ($failed > 0 ? ", $failed could not be deleted" : '') . PHP_EOL;
        $failedTotal += $failed;
    }

    $db = Zend_Db_Table_Abstract::getDefaultAdapter();
    $rewritten = 0;
    $lastId = 0;
    do {
        $rows = $db->fetchAll(
            $db->select()
                ->from('track_api_requests', ['api_track_id', 'api_url'])
                ->where('api_track_id > ?', $lastId)
                ->where('api_url IS NOT NULL')
                ->order('api_track_id')
                ->limit(1000)
        );
        foreach ($rows as $row) {
            $lastId = (int) $row['api_track_id'];
            $redacted = Pt_Commons_Redact::url((string) $row['api_url']);
            if ($redacted !== $row['api_url']) {
                $db->update('track_api_requests', ['api_url' => $redacted], ['api_track_id = ?' => $lastId]);
                $rewritten++;
            }
        }
    } while (count($rows) === 1000);
    echo "track_api_requests.api_url: $rewritten row(s) had a token hidden" . PHP_EOL;
    if ($failedTotal > 0) {
        // Exit non-zero, so the next upgrade runs this script again.
        echo 'Some copies could not be deleted. Check the owner of uploads/track-api.' . PHP_EOL;
        exit(1);
    }
} catch (Throwable $e) {
    Pt_Commons_LoggerUtility::logError('purge-api-tracking-secrets failed', ['exception' => $e]);
    echo 'purge-api-tracking-secrets failed: ' . Pt_Commons_Redact::logText($e->getMessage()) . PHP_EOL;
    exit(1);
}
