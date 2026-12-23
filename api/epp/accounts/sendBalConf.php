<?php
/*
 * Balance Confirmation Mail > Send Mail (old pdc_sv.php?sendMail, see balConfCommon.php): for each
 * ticked party with an e-mail address, makes its ageing and ledger PDFs, queues the mail in
 * BCS_MAILBOX_EPP and logs it in BCS_MAIL_SUNDRYBAL, in one transaction. Only when
 * EPP_BALCONF_MAIL=1 in .env.
 * Request:  POST { type, sub, date, codes: [code], details: { auditor, represented, replyBy, signatory, cc } }
 * Response: { queued, noEmail, rows }
 */

require_once __DIR__ . "/balConfCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$made = [];
try {
    eppBcmAccess($empCode);
    if (!eppBcmMailOn()) {
        apiResponse(false, "Sending balance confirmation mails from the new EPP isn't switched on yet.", null, 503);
    }
    [$site, $fin] = eppAcSite();
    [$type, $sub, $date] = eppBcmFilter($data);
    $details = eppBcmDetails($data['details'] ?? []);
    $codes = array_values(array_unique(array_filter(array_map(
        fn($c) => eppItemText($c),
        is_array($data['codes'] ?? null) ? $data['codes'] : []
    ), 'strlen')));
    if (!$codes) {
        eppTsErrors(['codes' => "Please tick the parties to mail."]);
    }
    if (count($codes) > 900) {
        eppTsErrors(['codes' => "Please tick at most 900 parties at a time."]);
    }

    $rows = eppBcmRows($site, $type, $sub, $date, $codes);
    if (count($rows) !== count($codes)) {
        apiResponse(false, "Some ticked parties aren't in the list for {$site}. Please get the data again.", null, 400);
    }
    $mailRows = array_values(array_filter($rows, fn($r) => $r['email'] !== ''));
    $noEmail = count($rows) - count($mailRows);

    $queued = 0;
    if ($mailRows) {
        set_time_limit(1800);
        $company = eppPdcmCompany($fin);
        $rel = EPP_BCM_DIR . '/' . date('Y/m');
        $dir = documentRootPath($rel);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Can't make {$dir}");
        }
        $by = mb_substr($empCode, 0, 10);
        $stamp = date('YmdHis');
        $num = "TO_NUMBER(:p_bal, '999999999999999999D99', 'NLS_NUMERIC_CHARACTERS=''.,''')";
        $cc = $details['cc'] ? implode(',', $details['cc']) : null;

        foreach ($mailRows as $r) {
            $base = 'bal_' . strtolower($type) . '_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $r['code']) . "_{$stamp}";
            $files = [];
            foreach (['ageing' => eppBcmAgeingPdf($company, $site, $type, $r, $date), 'ledger' => eppBcmLedgerPdf($company, $site, $type, $r, $date)] as $kind => $pdf) {
                $file = "{$base}_{$kind}.pdf";
                if (file_put_contents("{$dir}/{$file}", $pdf) === false) {
                    throw new RuntimeException("Can't write {$dir}/{$file}");
                }
                $made[] = "{$dir}/{$file}";
                $files[] = "{$rel}/{$file}";
            }

            [$subject, $paras] = eppBcmCompose($r, $date, $details, $fin);
            $body = eppBcmHtml($paras);
            $mb = [':p_sub' => $subject, ':p_user' => $by, ':p_descr' => EPP_BCM_MAIL_DESCR, ':o_id' => ''];
            for ($i = 0, $rest = $body; $i < 5; $i++) {
                $part = mb_strcut($rest, 0, 3500, 'UTF-8');
                $rest = substr($rest, strlen($part));
                $mb[":p_b{$i}"] = $part;
            }
            eppTaskExec(
                "INSERT INTO BCS_MAILBOX_EPP (SUBJECT, MAIL_BODY, MAIL_BODY1, MAIL_BODY2, MAIL_BODY3, MAIL_BODY4, STATUS, CHG_ON, CHG_BY, MAIL_DESCR)
                 VALUES (:p_sub, :p_b0, :p_b1, :p_b2, :p_b3, :p_b4, 'N', SYSDATE, :p_user, :p_descr) RETURNING TO_CHAR(ID) INTO :o_id",
                $mb,
                [':o_id']
            );
            foreach ($files as $f) {
                $ab = [':p_id' => $mb[':o_id'], ':p_att' => $f];
                eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_ATTACHMENT (MAIL_ID, ATTACHMENT) VALUES (TO_NUMBER(:p_id), :p_att)", $ab);
            }
            $db = [':p_id' => $mb[':o_id'], ':p_to' => $r['email'], ':p_cc' => $cc];
            eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_DETAILS (MAIL_ID, EMAIL_TO, EMAIL_CC, EMAIL_BCC) VALUES (TO_NUMBER(:p_id), :p_to, :p_cc, NULL)", $db);
            $lb = [':p_dt' => $date, ':p_type' => $type, ':p_code' => $r['code'], ':p_bal' => $r['balance'], ':p_by' => mb_substr($empCode, 0, 15)];
            eppTaskExec(
                "INSERT INTO BCS_MAIL_SUNDRYBAL (MAIL_DATE, SUNDRY_TYPE, SUNDRY_CODE, BALANCE, CHG_ON, CHG_BY)
                 VALUES (TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_type, :p_code, {$num}, SYSDATE, :p_by)",
                $lb
            );
            $queued++;
        }
        eppTsCommit();
    }

    $message = $queued ? "{$queued} balance confirmation mail(s) queued." : "No mails to send.";
    if ($noEmail) {
        $message .= " {$noEmail} part(ies) have no e-mail address and were left out.";
    }
    apiResponse(true, $message, ['queued' => $queued, 'noEmail' => $noEmail, 'rows' => eppBcmPageRows(eppBcmRows($site, $type, $sub, $date))]);
} catch (Throwable $e) {
    foreach ($made as $f) {
        @unlink($f);
    }
    eppAcFail($e, "sendBalConf", "Unable to send the balance confirmation mails. Please try again.");
}
