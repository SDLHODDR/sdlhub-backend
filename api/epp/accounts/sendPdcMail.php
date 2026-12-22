<?php
/*
 * PDC Mail > Send Mail (old pdc_sv.php?sendMailData, see pdcMailCommon.php): for each ticked
 * customer with an e-mail address, makes its ageing PDF, logs the mail in BCS_CUST_PDC_MAIL and
 * queues it in BCS_MAILBOX_EPP, in one transaction. Only when EPP_PDC_MAIL=1 in .env.
 * Request:  POST { type, template: 1|2, custs: [code] }
 * Response: { queued, noEmail, rows }
 */

require_once __DIR__ . "/pdcMailCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$made = [];
try {
    eppPdcmAccess($empCode);
    if (!eppPdcmMailOn()) {
        apiResponse(false, "Sending PDC mails from the new EPP isn't switched on yet.", null, 503);
    }
    [$site, $fin] = eppAcSite();
    $type = eppPdcmType($data['type'] ?? '');
    $template = (string)($data['template'] ?? '');
    $custs = array_values(array_unique(array_filter(array_map(
        fn($c) => eppItemText($c),
        is_array($data['custs'] ?? null) ? $data['custs'] : []
    ), 'strlen')));
    $errors = [];
    if (!in_array($template, array_column(EPP_PDCM_TEMPLATES, 'value'), true)) {
        $errors['template'] = "Please select the mail template.";
    }
    if (!$custs) {
        $errors['custs'] = "Please tick the customers to mail.";
    } elseif (count($custs) > 900) {
        $errors['custs'] = "Please tick at most 900 customers at a time.";
    }
    eppTsErrors($errors);

    $period = eppPdcmPeriod();
    $rows = eppPdcmRows($site, $type, $period, $custs);
    if (count($rows) !== count($custs)) {
        apiResponse(false, "Some ticked customers aren't set up for PDC at {$site}. Please reload the list.", null, 400);
    }
    $mailRows = array_values(array_filter($rows, fn($r) => $r['email'] !== ''));
    $noEmail = count($rows) - count($mailRows);

    $queued = 0;
    if ($mailRows) {
        set_time_limit(900);
        $company = eppPdcmCompany($fin);
        $ageing = eppPdcmAgeing($site, $type, array_column($mailRows, 'code'), $period['asOn']);
        $rel = EPP_PDCM_DIR . '/' . date('Y/m');
        $dir = documentRootPath($rel);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Can't make {$dir}");
        }
        $by = mb_substr($empCode, 0, 10);
        $num = fn(string $p) => "TO_NUMBER({$p}, '999999999999999999D99', 'NLS_NUMERIC_CHARACTERS=''.,''')";
        $stamp = date('YmdHis');

        foreach ($mailRows as $r) {
            $code = $r['code'];
            $file = 'pdc_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $code) . "_{$stamp}.pdf";
            $pdf = eppPdcmPdf(eppPdcmAgeingHtml($company, $site, $code, $ageing[$code] ?? null, $period['asOnText']), "Receivable Ageing {$code}");
            if (file_put_contents("{$dir}/{$file}", $pdf) === false) {
                throw new RuntimeException("Can't write {$dir}/{$file}");
            }
            $made[] = "{$dir}/{$file}";

            $lb = [
                ':p_tpl' => $template, ':p_cust' => $code, ':p_os' => $r['overdue'], ':p_inv' => $r['due'],
                ':p_rcp' => $r['receipt'], ':p_disc' => $r['discount'], ':p_by' => mb_substr($empCode, 0, 15),
            ];
            eppTaskExec(
                "INSERT INTO BCS_CUST_PDC_MAIL (MAIL_DATE, TEMPL_FORMAT, CUST_CODE, OVERDUE_AMT, INV_AMT, RCP_AMT, DISC_AMT, CHG_ON, CHG_BY)
                 VALUES (SYSDATE, :p_tpl, :p_cust, " . $num(':p_os') . ", " . $num(':p_inv') . ", " . $num(':p_rcp') . ", " . $num(':p_disc') . ", SYSDATE, :p_by)",
                $lb
            );

            [$subject, $paras] = eppPdcmCompose($template, $type, $r, $period);
            $body = eppPdcmHtml($paras);
            $mb = [':p_sub' => $subject, ':p_user' => $by, ':p_descr' => EPP_PDCM_MAIL_DESCR, ':o_id' => ''];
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
            $ab = [':p_id' => $mb[':o_id'], ':p_att' => "{$rel}/{$file}"];
            eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_ATTACHMENT (MAIL_ID, ATTACHMENT) VALUES (TO_NUMBER(:p_id), :p_att)", $ab);
            $db = [':p_id' => $mb[':o_id'], ':p_to' => $r['email'], ':p_cc' => $r['cc'] ? implode(',', $r['cc']) : null];
            eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_DETAILS (MAIL_ID, EMAIL_TO, EMAIL_CC, EMAIL_BCC) VALUES (TO_NUMBER(:p_id), :p_to, :p_cc, NULL)", $db);
            $queued++;
        }
        eppTsCommit();
    }

    $message = $queued ? "{$queued} PDC mail(s) queued." : "No PDC mails to send.";
    if ($noEmail) {
        $message .= " {$noEmail} customer(s) have no e-mail address and were left out.";
    }
    apiResponse(true, $message, ['queued' => $queued, 'noEmail' => $noEmail, 'rows' => eppPdcmPageRows(eppPdcmRows($site, $type, $period))]);
} catch (Throwable $e) {
    foreach ($made as $f) {
        @unlink($f);
    }
    eppAcFail($e, "sendPdcMail", "Unable to send the PDC mails. Please try again.");
}
