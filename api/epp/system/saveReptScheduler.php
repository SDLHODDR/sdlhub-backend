<?php
/*
 * Report Scheduler: adds a schedule, or changes one.
 * Request:  POST { id?, label, site, status, type, mailType, nextDate (YYYY-MM-DD),
 *                  nextTime (HH:MM), url, fileName, mailFrom, mailFromName, recipients, cc,
 *                  subject, body, bodyUrl }   (no id = new schedule)
 * Response: { schedule, list }
 *
 * - The next run (date + time) must be in the future when the schedule is active and the
 *   time is new or changed: the mail job sends every run that is due, one each 5 minutes,
 *   so a past time would send a burst of old reports.
 * - Mail addresses: recipients and CC are lists (comma, semicolon or new line), saved
 *   comma-separated as the job reads them.
 * - The PDF file name (ZULIP_TOPIC) becomes part of a file name on the server, so only
 *   letters, digits, space, - _ and . are allowed.
 */

require_once __DIR__ . "/reptSchedulerCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $one = fn($v) => trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
    $id = trim((string)($data['id'] ?? ''));
    $isNew = $id === '';
    if (!$isNew && !ctype_digit($id)) {
        apiResponse(false, "This schedule no longer exists. Please reload.", null, 404);
    }
    $current = $isNew ? null : eppRsGet($id);
    if (!$isNew && !$current) {
        apiResponse(false, "This schedule no longer exists. Please reload.", null, 404);
    }

    $f = [
        'label'        => $one($data['label'] ?? ''),
        'site'         => strtoupper($one($data['site'] ?? '')),
        'status'       => strtoupper($one($data['status'] ?? '')),
        'type'         => strtoupper($one($data['type'] ?? '')),
        'mailType'     => strtoupper($one($data['mailType'] ?? '')),
        'nextDate'     => $one($data['nextDate'] ?? ''),
        'nextTime'     => $one($data['nextTime'] ?? ''),
        'url'          => $one($data['url'] ?? ''),
        'fileName'     => $one($data['fileName'] ?? ''),
        'mailFrom'     => $one($data['mailFrom'] ?? ''),
        'mailFromName' => $one($data['mailFromName'] ?? ''),
        'subject'      => $one($data['subject'] ?? ''),
        'body'         => trim((string)($data['body'] ?? '')),
        'bodyUrl'      => $one($data['bodyUrl'] ?? ''),
    ];

    /** "a@x.com; b@y.com\n c@z.com" -> ["a@x.com", "b@y.com", "c@z.com"] */
    $emails = fn($v) => array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string)($v ?? '')))));
    $recipients = $emails($data['recipients'] ?? '');
    $cc = $emails($data['cc'] ?? '');
    $f['recipients'] = implode(',', $recipients);
    $f['cc'] = implode(',', $cc);

    /* ---------- checks ---------- */
    $sizes = eppRsSizes();
    $errors = [];
    $need = function ($field, $value, $col, $name) use (&$errors, $sizes) {
        if ($value === '') {
            $errors[$field] = "Please enter the {$name}.";
        } elseif (!empty($sizes[$col]) && mb_strlen($value) > $sizes[$col]) {
            $errors[$field] = ucfirst($name) . " can be at most {$sizes[$col]} characters.";
        }
    };
    $fits = function ($field, $value, $col, $name) use (&$errors, $sizes) {
        if ($value !== '' && !empty($sizes[$col]) && mb_strlen($value) > $sizes[$col]) {
            $errors[$field] = ucfirst($name) . " can be at most {$sizes[$col]} characters.";
        }
    };

    $need('label', $f['label'], 'REPT_LABEL', 'report label');

    $siteCodes = array_column(eppRsSites(), 'value');
    if ($f['site'] === '') {
        $errors['site'] = "Please select the site.";
    } elseif (!in_array($f['site'], $siteCodes, true)) {
        $errors['site'] = "Please select a valid site.";
    }
    if (!isset(EPP_RS_STATUSES[$f['status']])) {
        $errors['status'] = "Please select the status.";
    }
    if (!isset(EPP_RS_TYPES[$f['type']])) {
        $errors['type'] = "Please select how often it runs.";
    }
    if (!isset(EPP_RS_MAIL_TYPES[$f['mailType']])) {
        $errors['mailType'] = "Please select the mail type.";
    }

    $dateOk = preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['nextDate'])
        && checkdate((int)substr($f['nextDate'], 5, 2), (int)substr($f['nextDate'], 8, 2), (int)substr($f['nextDate'], 0, 4));
    $timeOk = (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $f['nextTime']);
    if (!$dateOk) {
        $errors['nextDate'] = "Please select the next run date.";
    }
    if (!$timeOk) {
        $errors['nextTime'] = "Please select the time.";
    }

    $need('url', $f['url'], 'REPT_URL', 'report URL');
    $fits('fileName', $f['fileName'], 'ZULIP_TOPIC', 'file name');
    if ($f['fileName'] !== '' && !preg_match('/^[A-Za-z0-9 _.\-]+$/', $f['fileName'])) {
        $errors['fileName'] = "File name can have only letters, digits, spaces and - _ .";
    }

    $need('mailFrom', $f['mailFrom'], 'MAIL_FROM', 'sender mail ID');
    if (empty($errors['mailFrom']) && !filter_var($f['mailFrom'], FILTER_VALIDATE_EMAIL)) {
        $errors['mailFrom'] = "Please enter a valid mail ID.";
    }
    $need('mailFromName', $f['mailFromName'], 'MAIL_FROM_NAME', 'sender name');

    $need('recipients', $f['recipients'], 'MAIL_RCPNT', 'recipients');
    $fits('cc', $f['cc'], 'MAIL_CC', 'CC');
    foreach (['recipients' => $recipients, 'cc' => $cc] as $field => $list) {
        $bad = array_values(array_filter($list, fn($m) => !filter_var($m, FILTER_VALIDATE_EMAIL)));
        if ($bad && empty($errors[$field])) {
            $errors[$field] = "Not a valid mail ID: " . implode(', ', array_slice($bad, 0, 3));
        }
    }

    $need('subject', $f['subject'], 'MAIL_SUB', 'mail subject');
    $need('body', $f['body'], 'MAIL_BODY', 'mail body');
    $fits('bodyUrl', $f['bodyUrl'], 'MAIL_BODY_URL', 'body content URL');

    // A new, re-activated or re-timed active schedule must run in the future.
    if ($dateOk && $timeOk && $f['status'] === 'A') {
        $changed = $isNew
            || $current['status'] !== 'A'
            || $current['nextDate'] !== $f['nextDate']
            || $current['nextTime'] !== $f['nextTime'];
        if ($changed) {
            $future = multiRec(
                "SELECT CASE WHEN TO_DATE(:p_next, 'YYYY-MM-DD HH24:MI') > SYSDATE THEN 1 ELSE 0 END AS OK FROM DUAL",
                [':p_next' => $f['nextDate'] . ' ' . $f['nextTime']]
            );
            if ((int)($future[0]['OK'] ?? 0) !== 1) {
                $errors['nextTime'] = "The next run must be later than now.";
            }
        }
    }

    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---------- save ---------- */
    [$hh, $mi] = explode(':', $f['nextTime']);
    $binds = [
        ':p_site' => $f['site'], ':p_label' => $f['label'], ':p_url' => $f['url'], ':p_type' => $f['type'],
        ':p_hh' => $hh, ':p_mi' => $mi, ':p_next' => $f['nextDate'] . ' ' . $f['nextTime'],
        ':p_status' => $f['status'], ':p_rcpnt' => $f['recipients'], ':p_sub' => $f['subject'],
        ':p_body' => $f['body'], ':p_from' => $f['mailFrom'], ':p_from_name' => $f['mailFromName'],
        ':p_cc' => $f['cc'] === '' ? null : $f['cc'], ':p_mail_type' => $f['mailType'],
        ':p_file' => $f['fileName'] === '' ? null : $f['fileName'],
        ':p_body_url' => $f['bodyUrl'] === '' ? null : $f['bodyUrl'],
    ];

    if ($isNew) {
        // No ID trigger / sequence on this table: next number, with the table locked until commit.
        $noBinds = [];
        eppRsExec("LOCK TABLE BCS_REPT_SCHEDULER IN EXCLUSIVE MODE", $noBinds);
        $next = multiRec("SELECT NVL(MAX(ID), 0) + 1 AS NEW_ID FROM BCS_REPT_SCHEDULER");
        $id = (string)$next[0]['NEW_ID'];
        $binds[':p_id'] = $id;
        eppRsExec(
            "INSERT INTO BCS_REPT_SCHEDULER
                 (ID, SITE_CODE, REPT_LABEL, REPT_URL, REPT_TYPE, REPT_HH, REPT_MI, START_RUN, NEXT_RUN,
                  STATUS, MAIL_RCPNT, MAIL_SUB, MAIL_BODY, MAIL_FROM, MAIL_FROM_NAME, MAIL_CC, MAIL_TYPE,
                  ZULIP_TOPIC, MAIL_BODY_URL)
             VALUES
                 (:p_id, :p_site, :p_label, :p_url, :p_type, :p_hh, :p_mi,
                  TO_DATE(:p_next, 'YYYY-MM-DD HH24:MI'), TO_DATE(:p_next, 'YYYY-MM-DD HH24:MI'),
                  :p_status, :p_rcpnt, :p_sub, :p_body, :p_from, :p_from_name, :p_cc, :p_mail_type,
                  :p_file, :p_body_url)",
            $binds
        );
    } else {
        $binds[':p_id'] = $id;
        $changed = eppRsExec(
            "UPDATE BCS_REPT_SCHEDULER
                SET SITE_CODE = :p_site, REPT_LABEL = :p_label, REPT_URL = :p_url, REPT_TYPE = :p_type,
                    REPT_HH = :p_hh, REPT_MI = :p_mi, NEXT_RUN = TO_DATE(:p_next, 'YYYY-MM-DD HH24:MI'),
                    STATUS = :p_status, MAIL_RCPNT = :p_rcpnt, MAIL_SUB = :p_sub, MAIL_BODY = :p_body,
                    MAIL_FROM = :p_from, MAIL_FROM_NAME = :p_from_name, MAIL_CC = :p_cc,
                    MAIL_TYPE = :p_mail_type, ZULIP_TOPIC = :p_file, MAIL_BODY_URL = :p_body_url
              WHERE ID = TO_NUMBER(:p_id)",
            $binds
        );
        if ($changed !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This schedule no longer exists. Please reload.", null, 404);
        }
    }

    oci_commit($sql___func___con);

    apiResponse(true, $isNew ? "Schedule added successfully." : "Schedule updated successfully.", [
        'schedule' => eppRsGet($id),
        'list'     => eppRsList(),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveReptScheduler: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
