<?php
/*
 * Nominee Mail: Send Mail for the ticked employees (see nomineeMailCommon.php).
 * Request:  POST { site, group, emps: { <emp code>: "ESI" | "NON_ESI" } }
 * Employees without an office e-mail get no mail (their nominee row is still updated, as the
 * old page). All or nothing.
 * Response: { sent, noEmail: [emp code], rows } (rows as getNomineeMail.php).
 */

require_once __DIR__ . "/nomineeMailCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_NOM_PROC, EPP_NOM_SCREEN, null, true);
if (($_ENV['EPP_NOMINEE_MAIL'] ?? '') !== '1') {
    apiResponse(false, "Sending nominee mails from the new EPP isn't switched on yet.", null, 503);
}

$site = trim((string)($data['site'] ?? ''));
$group = trim((string)($data['group'] ?? ''));
eppNomCheckSite($site, $empCode);
$emps = is_array($data['emps'] ?? null) ? $data['emps'] : [];
if (!$emps) {
    apiResponse(false, "Please tick the employees to mail.", null, 400, ['emps' => "Please tick the employees to mail."]);
}
if (count($emps) > 1000) {
    apiResponse(false, "Too many employees at a time.", null, 400);
}

try {
    $list = [];
    foreach (eppNomEmployees($site, $group) as $r) {
        $list[$r['code']] = $r;
    }
    foreach ($emps as $code => $esi) {
        if (!isset($list[(string)$code])) {
            apiResponse(false, "Employee {$code} is not in the list. Please reload.", null, 409);
        }
        if (!in_array($esi, ['ESI', 'NON_ESI'], true)) {
            apiResponse(false, "Please choose ESI or NON ESI for {$code}.", null, 400);
        }
    }
    $fin = trim((string)(multiRec("SELECT FIN_ENTITY FROM BCS_SITE WHERE SITE_CODE = :p_site", [':p_site' => $site])[0]['FIN_ENTITY'] ?? ''));

    $sent = 0;
    $noEmail = [];
    foreach ($emps as $code => $esi) {
        $code = (string)$code;
        $emp = $list[$code];
        $flag = $fin . '_' . $esi;
        $nom = multiRec("SELECT EMP_CODE, AUTH_KEY FROM BCS_EMP_NOMINEE WHERE EMP_CODE = :p_emp", [':p_emp' => $code]);
        $authKey = trim((string)($nom[0]['AUTH_KEY'] ?? ''));

        if ($nom && $authKey !== '') {
            $b = [':p_flag' => $flag, ':p_emp' => $code];
            eppTaskExec("UPDATE BCS_EMP_NOMINEE SET EMP_FLAG = :p_flag, STATUS = 'N' WHERE EMP_CODE = :p_emp", $b);
        } elseif ($nom) {
            $authKey = uniqid();
            $b = [':p_flag' => $flag, ':p_key' => $authKey, ':p_emp' => $code];
            eppTaskExec("UPDATE BCS_EMP_NOMINEE SET EMP_FLAG = :p_flag, MAIL_DATE = SYSDATE, AUTH_KEY = :p_key, STATUS = 'N' WHERE EMP_CODE = :p_emp", $b);
        } else {
            $authKey = uniqid();
            $b = [':p_emp' => $code, ':p_name' => mb_substr($emp['name'], 0, 100), ':p_flag' => $flag, ':p_key' => $authKey];
            eppTaskExec(
                "INSERT INTO BCS_EMP_NOMINEE (EMP_CODE, EMP_NAME, EMP_FLAG, MAIL_DATE, AUTH_KEY, CHG_ON, STATUS)
                 VALUES (:p_emp, :p_name, :p_flag, SYSDATE, :p_key, SYSDATE, 'N')",
                $b
            );
        }

        if ($emp['email'] === '') {
            $noEmail[] = $code;
            continue;
        }
        $url = EPP_NOM_FORM_URL . '?emp=' . encode($code) . '&authkey=' . $authKey;
        eppNomQueueMail(
            $emp['email'],
            EPP_NOM_SUBJECT,
            eppNomMailBody($emp['name'], $url),
            ['assets/tran_doc/nominee/' . $flag . '_202106_CoverLetter.pdf'],
            $fin . ' Admin',
            $empCode
        );
        $sent++;
    }
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    $message = $sent ? "{$sent} mail(s) queued." : "No mail sent.";
    if ($noEmail) {
        $message .= " " . count($noEmail) . " employee(s) have no e-mail address.";
    }
    apiResponse(true, $message, ['sent' => $sent, 'noEmail' => $noEmail, 'rows' => eppNomEmployees($site, $group)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("sendNomineeMail: " . $e->getMessage());
    apiResponse(false, "Unable to send the mails. Please try again.", null, 500);
}
