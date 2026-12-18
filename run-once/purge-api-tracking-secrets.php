<?php

// Remove passwords and auth tokens kept by API tracking before log redaction.
// Until then, uploads/track-api kept each API request and reply in full: the
// sign-in password ("key") and every auth token. This deletes those request and
// reply copies, and hides tokens in the stored track_api_requests.api_url.
// The track_api_requests rows stay, so the API history page still lists every
// call. Opening an old call shows an empty request and reply.
// Safe to re-run. A rerun also deletes copies written since, which are
// already redacted. api_url is rewritten only where redaction changes it.
// Exits non-zero when anything is left behind, so the next upgrade tries again.

require_once __DIR__ . '/../cli-bootstrap.php';

try {
    $db = Zend_Db_Table_Abstract::getDefaultAdapter();
    // Check the table first: a failure after deleting files would repeat the
    // deletion on every upgrade.
    $hasTable = (bool) $db->fetchOne(
        'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        ['track_api_requests']
    );

    $uploads = realpath(UPLOAD_PATH);
    $root = $uploads === false ? false : realpath($uploads . DIRECTORY_SEPARATOR . 'track-api');
    $leftBehind = 0;
    foreach (['requests', 'responses'] as $kind) {
        if ($root === false) {
            echo "track-api/$kind: no folder, nothing to delete" . PHP_EOL;
            continue;
        }
        $path = $root . DIRECTORY_SEPARATOR . $kind;
        if (!file_exists($path) && !is_link($path)) {
            echo "track-api/$kind: no folder, nothing to delete" . PHP_EOL;
            continue;
        }
        // Delete only inside uploads/track-api, never through a link to elsewhere.
        $dir = realpath($path);
        if (is_link($path) || $dir === false || !str_starts_with($dir, $root . DIRECTORY_SEPARATOR)) {
            echo "track-api/$kind: points outside uploads/track-api, left alone. Delete its copies by hand." . PHP_EOL;
            $leftBehind++;
            continue;
        }
        $handle = @opendir($dir);
        if ($handle === false) {
            echo "track-api/$kind: cannot be read. Check its owner." . PHP_EOL;
            $leftBehind++;
            continue;
        }
        $deleted = 0;
        $failed = 0;
        // One entry at a time, so a folder with millions of copies needs little memory.
        while (($name = readdir($handle)) !== false) {
            if (!str_ends_with($name, '.json.zip')) {
                continue;
            }
            $file = $dir . DIRECTORY_SEPARATOR . $name;
            if (is_file($file) && @unlink($file)) {
                $deleted++;
            } else {
                $failed++;
            }
        }
        closedir($handle);
        echo "track-api/$kind: $deleted copy(ies) deleted" . ($failed > 0 ? ", $failed could not be deleted" : '') . PHP_EOL;
        $leftBehind += $failed;
    }

    if ($hasTable) {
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
    } else {
        echo 'track_api_requests: no table, no stored URLs to check' . PHP_EOL;
    }

    if ($leftBehind > 0) {
        echo 'Some copies were left behind (see above). The next upgrade runs this script again.' . PHP_EOL;
        exit(1);
    }
} catch (Throwable $e) {
    Pt_Commons_LoggerUtility::logError('purge-api-tracking-secrets failed', ['exception' => $e]);
    echo 'purge-api-tracking-secrets failed: ' . Pt_Commons_Redact::logText($e->getMessage()) . PHP_EOL;
    exit(1);
}
