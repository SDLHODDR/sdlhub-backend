<?php
/*
 * Send Mail: queues the payslip mail (old utility.php?sendPaySlipMail) for each employee of the
 * list not mailed yet who has an e-mail address (office, else personal), in BCS_MAILBOX_EPP with
 * the PDF as attachment, in one transaction. Only when EPP_PAYSLIP_MAIL=1 in .env (see
 * payslipGenCommon.php).
 * Request: POST { site, period, grpFrom, grpTo }
 * Response: { queued, noEmail: [emp code], rows }
 */

require_once __DIR__ . "/payslipGenCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPsgAccess($empCode);
    if (($_ENV['EPP_PAYSLIP_MAIL'] ?? '') !== '1') {
        apiResponse(false, "Sending payslip mails from the new EPP isn't switched on yet.", null, 503);
    }
    [$site, $period, $grpFrom, $grpTo] = eppPsgScope($data, $empCode);

    $month = eppPsgMonthName($period);
    $fin = trim((string)(multiRec("SELECT TRIM(FIN_ENTITY) AS F FROM BCS_SITE WHERE TRIM(SITE_CODE) = :p_site", [':p_site' => $site])[0]['F'] ?? ''));
    $contact = ['SHL' => 'vmz@solumiks.in', 'SDL' => 'brb@sdlindia.com'][$fin] ?? '';
    $by = mb_substr($empCode, 0, 10);

    $queued = 0;
    $noEmail = [];
    foreach (eppPsgFiles($site, $period, $grpFrom, $grpTo) as $r) {
        if ($r['mailed']) {
            continue;
        }
        $e = multiRec(
            "SELECT TRIM(EMP_FNAME) AS FN, TRIM(EMP_LNAME) AS LN, TRIM(NVL(EMAIL_ID_OFF, EMAIL_ID_PER)) AS EMAIL
               FROM BCS_EMPLOYEE WHERE TRIM(EMP_CODE) = :p_emp",
            [':p_emp' => $r['code']]
        )[0] ?? [];
        $email = (string)($e['EMAIL'] ?? '');
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $noEmail[] = $r['code'];
            continue;
        }
        $name = htmlspecialchars(trim(($e['FN'] ?? '') . ' ' . ($e['LN'] ?? '')), ENT_QUOTES, 'UTF-8');
        $body = "Dear {$name}<br><br>Attached herewith, please find the Salary Slip for the month of {$month}<br><br>"
            . "Regards,<br>Administrator<br><br><br>This is a computer generated mail. Please do not reply this mail."
            . ($contact !== '' ? "<br><br>In case of any query, please contact us on {$contact}" : '');

        $mb = [
            ':p_sub' => "Salary Slip for the period {$month}", ':p_b0' => substr($body, 0, 3500), ':p_b1' => substr($body, 3500, 3500),
            ':p_user' => $by, ':o_id' => '',
        ];
        eppTaskExec(
            "INSERT INTO BCS_MAILBOX_EPP (SUBJECT, MAIL_BODY, MAIL_BODY1, STATUS, CHG_ON, CHG_BY, MAIL_DESCR)
             VALUES (:p_sub, :p_b0, :p_b1, 'N', SYSDATE, :p_user, 'Payroll') RETURNING TO_CHAR(ID) INTO :o_id",
            $mb,
            [':o_id']
        );
        $ab = [':p_id' => $mb[':o_id'], ':p_att' => eppPsgDir($period) . '/' . $r['file']];
        eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_ATTACHMENT (MAIL_ID, ATTACHMENT) VALUES (TO_NUMBER(:p_id), :p_att)", $ab);
        $db = [':p_id' => $mb[':o_id'], ':p_to' => $email];
        eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_DETAILS (MAIL_ID, EMAIL_TO, EMAIL_CC, EMAIL_BCC) VALUES (TO_NUMBER(:p_id), :p_to, NULL, NULL)", $db);
        $queued++;
    }
    oci_commit($sql___func___con);

    $message = $queued ? "{$queued} payslip mail(s) queued." : "No payslip mails to send.";
    if ($noEmail) {
        $message .= " " . count($noEmail) . " employee(s) have no e-mail address.";
    }
    apiResponse(true, $message, ['queued' => $queued, 'noEmail' => $noEmail, 'rows' => eppPsgFiles($site, $period, $grpFrom, $grpTo)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("sendPayslipMail: " . $e->getMessage());
    apiResponse(false, "Unable to send the payslip mails. Please try again.", null, 500);
}
