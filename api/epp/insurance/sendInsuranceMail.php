<?php
/*
 * Insurance: Send Mail (old insurance_sv.php?sendMail). For every employee of the list not
 * mailed yet for the year, with an e-mail address (office, else personal) and a letter: the
 * mail (old text) with the year's common documents for the company, the health card
 * (individual_health_card/<emp>.pdf of the year's old folder, when there) and the letter, in
 * BCS_MAILBOX_EPP, logged in BCS_INSURANCE_LOG. All or nothing. Only when EPP_INSURANCE_MAIL=1.
 * Request:  POST { site, groupFrom, groupTo }
 * Response: { queued, noEmail, noLetter, rows }
 */

require_once __DIR__ . "/insuranceCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_INS_PROC, EPP_INS_SCREEN, null, true);
if (($_ENV['EPP_INSURANCE_MAIL'] ?? '') !== '1') {
    apiResponse(false, "Sending insurance mails from the new EPP isn't switched on yet.", null, 503);
}

try {
    $fy = eppInsFy();
    [$site, $from, $to, $co] = eppInsScope($data, $empCode);
    if (!isset(EPP_INS_COMPANIES[$co])) {
        apiResponse(false, "No insurance letter is set up for the company of {$site}.", null, 400);
    }
    $letter = eppInsLetterGet($fy);
    $period = eppInsLongDate($letter['policyFrom']) . ' to ' . eppInsLongDate($letter['policyTo']);
    if ($letter['policyFrom'] === '' || $letter['policyTo'] === '') {
        apiResponse(false, "Please generate the letters first.", null, 400);
    }
    $common = eppInsCommonFiles($fy, $co);
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $company = EPP_INS_COMPANIES[$co]['name'];
    $insurer = htmlspecialchars($letter['insurer'], ENT_QUOTES, 'UTF-8');
    $queued = 0;
    $noEmail = [];
    $noLetter = [];
    foreach (eppInsEmployees($fy, $site, $from, $to) as $e) {
        if ($e['mailed']) {
            continue;
        }
        if ($e['emailId'] === '' || !filter_var($e['emailId'], FILTER_VALIDATE_EMAIL)) {
            $noEmail[] = $e['code'];
            continue;
        }
        $letterPath = eppInsLetterPath($fy, $e['code']);
        if ($letterPath === '') {
            $noLetter[] = $e['code'];
            continue;
        }
        $name = htmlspecialchars(ucwords(strtolower($e['first'])) . ' ' . ucwords(strtolower($e['last'])), ENT_QUOTES, 'UTF-8');
        $body = "Dear {$name},<br><br>Please find attached letter addressed to you outlining the details of your Insurance Coverage, "
            . "processing guidelines of {$insurer} and your E-Card.<br><br>Please take care and Be Safe.<br><br>With Best Regards,<br><br>"
            . "Admin<br><b>" . htmlspecialchars($company, ENT_QUOTES, 'UTF-8') . "</b><br><br><br><br>This is a computer generated mail. Please do not reply this mail.";
        $atts = $common;
        $card = EPP_INS_OLD_DIR . "/{$fy}/individual_health_card/{$e['code']}.pdf";
        $cardFull = eppUploadFullPath($card);
        if ($cardFull !== '' && is_file($cardFull)) {
            $atts[] = $card;
        }
        $atts[] = $letterPath;

        $mb = [':p_sub' => "GHI & GPA Insurance for the period {$period}", ':p_b0' => substr($body, 0, 3500), ':p_b1' => substr($body, 3500, 3500), ':p_user' => $by, ':o_id' => ''];
        eppTaskExec(
            "INSERT INTO BCS_MAILBOX_EPP (SUBJECT, MAIL_BODY, MAIL_BODY1, STATUS, CHG_ON, CHG_BY, MAIL_DESCR)
             VALUES (:p_sub, :p_b0, :p_b1, 'N', SYSDATE, :p_user, 'Insurance') RETURNING TO_CHAR(ID) INTO :o_id",
            $mb,
            [':o_id']
        );
        foreach ($atts as $a) {
            $ab = [':p_id' => $mb[':o_id'], ':p_att' => $a];
            eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_ATTACHMENT (MAIL_ID, ATTACHMENT) VALUES (TO_NUMBER(:p_id), :p_att)", $ab);
        }
        $db = [':p_id' => $mb[':o_id'], ':p_to' => $e['emailId']];
        eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_DETAILS (MAIL_ID, EMAIL_TO, EMAIL_CC, EMAIL_BCC) VALUES (TO_NUMBER(:p_id), :p_to, NULL, NULL)", $db);
        $lb = [':p_fy' => $fy, ':p_emp' => $e['code'], ':p_by' => $by];
        eppTaskExec("INSERT INTO BCS_INSURANCE_LOG (ACCT_PRD, EMP_CODE, DOCUMENT_ID, CHG_ON, CHG_BY) VALUES (:p_fy, :p_emp, NULL, SYSDATE, :p_by)", $lb);
        $queued++;
    }
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    $msg = $queued ? "{$queued} insurance mail(s) queued." : "No insurance mails to send.";
    if ($noEmail) {
        $msg .= " " . count($noEmail) . " employee(s) have no e-mail address.";
    }
    if ($noLetter) {
        $msg .= " " . count($noLetter) . " employee(s) have no letter yet.";
    }
    apiResponse(true, $msg, [
        'queued' => $queued, 'noEmail' => $noEmail, 'noLetter' => $noLetter,
        'rows'   => array_map(fn($r) => array_intersect_key($r, array_flip(['code', 'name', 'group', 'groupName', 'file', 'sizeKb', 'mailed', 'email'])),
            eppInsEmployees($fy, $site, $from, $to)),
    ]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("sendInsuranceMail: " . $e->getMessage());
    apiResponse(false, "Unable to send the insurance mails.", null, 500);
}
