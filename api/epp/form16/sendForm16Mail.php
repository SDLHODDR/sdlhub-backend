<?php
/*
 * Form 16 Upload - Mail: Send Bulk Mail (old form16_sv.php?sendmail). For each ticked row with
 * Form 16 files and an e-mail address: the mail (old text) with its files, queued in
 * BCS_MAILBOX_EPP, and a line in the year's form16_flag.json. Only when EPP_FORM16_MAIL=1.
 * Request:  POST { type, groups, keys: ["<code>|<site>", ...] }
 * Response: { queued, skipped: [code], rows }
 */

require_once __DIR__ . "/form16Common.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_F16_PROC, EPP_F16_SCREEN, null, true);
if (($_ENV['EPP_FORM16_MAIL'] ?? '') !== '1') {
    apiResponse(false, "Sending Form 16 mails from the new EPP isn't switched on yet.", null, 503);
}
[$type, $groups] = eppF16Scope($data);
$keys = array_values(array_unique(array_map('strval', (array)($data['keys'] ?? []))));
if (!$keys) {
    apiResponse(false, "Please tick the rows to mail.", null, 400, ['keys' => "Please tick the rows to mail."]);
}

try {
    $y = eppF16Year();
    $files = eppF16Files($y);
    $people = [];
    foreach (eppF16People($type, $groups) as $p) {
        $people[$p['code'] . '|' . $p['site']] = $p;
    }
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $log = [];
    $queued = 0;
    $skipped = [];
    foreach ($keys as $k) {
        $p = $people[$k] ?? null;
        if (!$p) {
            apiResponse(false, "A ticked row is not in the list. Please reload.", null, 409);
        }
        $mine = eppF16FilesOf($files, $p['pan']);
        if (!$mine || $p['email'] === '' || !filter_var($p['email'], FILTER_VALIDATE_EMAIL)) {
            $skipped[] = $p['code'];
            continue;
        }
        $name = htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8');
        $body = "Dear {$name},<br><br>Please find attached herewith Form 16 for the financial year {$y['fy']}. "
            . "The same has been digitally signed and sent to you.<br><br>"
            . "In case of any queries, please write back to <a href=\"mailto:" . EPP_F16_CONTACT . "\">" . EPP_F16_CONTACT . "</a><br><br>"
            . "Regards<br>MIS Accounts<br>Shree Dhootapapeshwar Limited<br><br>Note: This is a system generated Email, please do not reply to it.<br><br>";
        $mb = [':p_sub' => "Form 16 for FY {$y['fy']}", ':p_b0' => substr($body, 0, 3500), ':p_b1' => substr($body, 3500, 3500), ':p_user' => $by, ':o_id' => ''];
        eppTaskExec(
            "INSERT INTO BCS_MAILBOX_EPP (SUBJECT, MAIL_BODY, MAIL_BODY1, STATUS, CHG_ON, CHG_BY, MAIL_DESCR)
             VALUES (:p_sub, :p_b0, :p_b1, 'N', SYSDATE, :p_user, 'MIS Accounts') RETURNING TO_CHAR(ID) INTO :o_id",
            $mb,
            [':o_id']
        );
        foreach ($mine as $f) {
            $ab = [':p_id' => $mb[':o_id'], ':p_att' => $files[$f]];
            eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_ATTACHMENT (MAIL_ID, ATTACHMENT) VALUES (TO_NUMBER(:p_id), :p_att)", $ab);
        }
        $db = [':p_id' => $mb[':o_id'], ':p_to' => $p['email']];
        eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_DETAILS (MAIL_ID, EMAIL_TO, EMAIL_CC, EMAIL_BCC) VALUES (TO_NUMBER(:p_id), :p_to, NULL, NULL)", $db);
        $log[$p['pan']][] = ['id' => $p['code'], 'date' => date('Y-m-d H:i:s'), 'value' => $mb[':o_id']];
        $queued++;
    }
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    if ($log) {
        $path = documentRootPath(eppF16Dir($y) . '/form16_flag.json');
        $fh = fopen($path, 'c+');
        if ($fh && flock($fh, LOCK_EX)) {
            $cur = json_decode((string)stream_get_contents($fh), true) ?: [];
            foreach ($log as $pan => $list) {
                $cur[$pan] = array_merge($cur[$pan] ?? [], $list);
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($cur, JSON_PRETTY_PRINT));
            flock($fh, LOCK_UN);
        } else {
            error_log("sendForm16Mail: unable to write the mail log");
        }
        if ($fh) {
            fclose($fh);
        }
    }
    $msg = $queued ? "{$queued} Form 16 mail(s) queued." : "No Form 16 mails to send.";
    if ($skipped) {
        $msg .= " " . count($skipped) . " skipped (no file or e-mail address).";
    }
    apiResponse(true, $msg, ['queued' => $queued, 'skipped' => $skipped, 'rows' => eppF16Rows($y, $type, $groups)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("sendForm16Mail: " . $e->getMessage());
    apiResponse(false, "Unable to send the Form 16 mails.", null, 500);
}
