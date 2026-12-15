<?php
/*
 * Material Gatepass (P-Ret): saves a new gatepass, or a New one, with its lots; optionally sends it for authorization.
 * Request:  POST { mpassNo?, date, suppCode, transName, boxes, lrNo, lrDate, lorryNo, remarks, lots: [{ key, quantity }], send? }
 * Response: the gatepass, as getMatGpass.php's { pass, lines }; field errors by those names, "lots" and <key>
 *
 * The lots replace the gatepass's lines; the supplier can't change once saved. send: allocates the stock and raises the
 * "mat_gpass" task (the old Send For Authorization).
 */

require_once __DIR__ . "/matGpassCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppMgpAccess($empCode, true);
    $site = eppAdiSite();
    [$year, $fr, $to] = eppAdiYear();
    $no = mb_strtoupper(trim((string)($data['mpassNo'] ?? '')));
    $supp = trim((string)($data['suppCode'] ?? ''));
    $date = eppAdiDate($data['date'] ?? '');
    $lrDate = eppAdiDate($data['lrDate'] ?? '');
    $boxes = trim((string)($data['boxes'] ?? ''));
    $text = [];
    foreach (['transName', 'lrNo', 'lorryNo', 'remarks'] as $k) {
        $text[$k] = mb_strtoupper(eppAdiText($data[$k] ?? ''));
    }
    $send = !empty($data['send']);

    $old = $no !== '' ? eppMgpEditable($no, $site) : null;
    if ($old) {
        $b = [':p_no' => $no];
        eppTaskExec("UPDATE BCS_REJMAT_GPASS SET MPASS_NO = MPASS_NO WHERE MPASS_NO = :p_no", $b); // two users changing it at once
        $old = eppMgpEditable($no, $site);
        $supp = trim((string)$old['SUPP_CODE']);
    } elseif ($year === '') {
        apiResponse(false, "Please choose the EPP year first.", null, 400);
    }

    $errors = [];
    if ($date === '') {
        $errors['date'] = "Please enter the date.";
    } elseif (($fr !== '' && $date < $fr) || ($to !== '' && $date > $to)) {
        $errors['date'] = "The date must be in the chosen year.";
    } elseif ($date > date('Y-m-d')) {
        $errors['date'] = "The date can't be in the future.";
    }
    if ($supp === '') {
        $errors['suppCode'] = "Please select the supplier.";
    }
    foreach (['transName' => "Transporter name", 'lrNo' => "LR no", 'lorryNo' => "Lorry no", 'remarks' => "Remarks"] as $k => $label) {
        if ($text[$k] === '') {
            $errors[$k] = "Please enter the " . ($k === 'lrNo' ? $label : mb_strtolower($label)) . ".";
        } elseif (mb_strlen($text[$k]) > EPP_MGP_SIZES[$k]) {
            $errors[$k] = "{$label} can be at most " . EPP_MGP_SIZES[$k] . " characters.";
        }
    }
    if (!preg_match('/^\d{1,5}$/', $boxes) || (int)$boxes < 1) {
        $errors['boxes'] = "Please enter the number of boxes.";
    }
    if ($lrDate === '') {
        $errors['lrDate'] = "Please enter the LR date.";
    }
    $wanted = [];
    foreach (is_array($data['lots'] ?? null) ? $data['lots'] : [] as $l) {
        if (is_array($l) && trim((string)($l['key'] ?? '')) !== '') {
            $wanted[trim((string)$l['key'])] = trim((string)($l['quantity'] ?? ''));
        }
    }
    if (!$wanted) {
        $errors['lots'] = "Please tick the lots to send back.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    // Read after locking the returns: what other gatepasses have can't change until this is saved.
    eppMgpLockReturns(array_map(fn($k) => explode('|', (string)$k)[0], array_keys($wanted)));
    $have = eppMgpLots($site, $supp, $date, $no);
    $lines = [];
    $ofLot = [];
    foreach ($wanted as $key => $raw) {
        $key = (string)$key;
        $from = $have[$key] ?? null;
        if (!$from) {
            $errors['lots'] = "A ticked lot isn't among the supplier's returns any more. Please open the gatepass again.";
            continue;
        }
        $qty = eppAdiQty($raw);
        if ($qty === '') {
            $errors[$key] = "Please enter a quantity above 0 (up to 3 decimals).";
            continue;
        }
        $same = "{$from['itemCode']}|{$from['lot']}";
        $ofLot[$same] = round(($ofLot[$same] ?? 0) + (float)$qty, 3);
        if ((float)$qty > (float)$from['maxReturn']) {
            $errors[$key] = "At most {$from['maxReturn']} can be sent back.";
        } elseif ($ofLot[$same] > (float)$from['balance']) {
            $errors[$key] = "Only {$from['balance']} of this lot is in stock, for all its returns together.";
        } elseif ($date < $from['retDate']) {
            $errors[$key] = "Returned on " . date('d-M-Y', strtotime($from['retDate'])) . ", after the gatepass date.";
        }
        $lines[] = $from + ['qty' => $qty];
    }
    if ($errors) {
        apiResponse(false, $errors['lots'] ?? "Please check the return quantities.", null, 400, $errors);
    }

    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $b = [
        ':p_dt' => $date, ':p_trans' => $text['transName'], ':p_box' => $boxes, ':p_lr' => $text['lrNo'], ':p_lrdt' => $lrDate,
        ':p_lorry' => $text['lorryNo'], ':p_rem' => $text['remarks'], ':p_by' => $by,
    ];
    if ($old) {
        $b[':p_no'] = $no;
        eppTaskExec(
            "UPDATE BCS_REJMAT_GPASS SET ASON_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), TRANS_NAME = :p_trans, NOOF_BOXES = :p_box,
                    LR_NO = :p_lr, LR_DATE = TO_DATE(:p_lrdt, 'YYYY-MM-DD'), LORRY_NO = :p_lorry, REMARKS = :p_rem,
                    CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE MPASS_NO = :p_no",
            $b
        );
        $db = [':p_no' => $no];
        eppTaskExec("DELETE FROM BCS_REJMAT_GPASS_DET WHERE MPASS_NO = :p_no", $db);
    } else {
        $n = multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, :p_ser) AS NO FROM DUAL",
            [':p_site' => $site, ':p_yr' => $year, ':p_ser' => EPP_MGP_SERIES]);
        $no = trim((string)($n[0]['NO'] ?? ''));
        if ($no === '') {
            error_log("saveMatGpass: utility_proc.get_tranId('{$site}', '{$year}', '" . EPP_MGP_SERIES . "') returned no number");
            oci_rollback($sql___func___con);
            apiResponse(false, "Unable to generate the gatepass number for {$site} (transaction series " . EPP_MGP_SERIES . "). "
                . "Please check its number series set-up.", null, 500);
        }
        $b += [':p_no' => $no, ':p_supp' => $supp, ':p_site' => $site];
        eppTaskExec(
            "INSERT INTO BCS_REJMAT_GPASS (MPASS_NO, ASON_DATE, SUPP_CODE, SITE_CODE, STATUS, TRANS_NAME, NOOF_BOXES, LR_NO, LR_DATE,
                                           LORRY_NO, REMARKS, CHG_ON, CHG_BY)
             VALUES (:p_no, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_supp, :p_site, 'N', :p_trans, :p_box, :p_lr, TO_DATE(:p_lrdt, 'YYYY-MM-DD'),
                     :p_lorry, :p_rem, SYSDATE, :p_by)",
            $b
        );
    }
    foreach ($lines as $l) {
        $lb = [
            ':p_no' => $no, ':p_rcp' => $l['rcpNo'] ?: null, ':p_ret' => $l['retNo'], ':p_item' => $l['itemCode'], ':p_lot' => $l['lot'],
            ':p_batch' => $l['batch'] ?: null, ':p_rej' => $l['rejected'], ':p_qty' => $l['qty'], ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_REJMAT_GPASS_DET (MPASS_NO, RCP_TRAN_ID, RET_TRAN_ID, ITEM_CODE, LOT_NO, BATCH_NO, QTY_REJECTED, QTY_RETURN,
                                               CHG_ON, CHG_BY)
             VALUES (:p_no, :p_rcp, :p_ret, :p_item, :p_lot, :p_batch, " . eppItemNumSql(':p_rej') . ", " . eppItemNumSql(':p_qty') . ",
                     SYSDATE, :p_by)",
            $lb
        );
    }
    $msg = "Gatepass {$no} " . ($old ? "updated." : "saved.");

    if ($send) {
        eppMgpStock('alloc', $no, $site, $date);
        $name = trim((string)(eppMgpRow($no)['SUPP_NAME'] ?? ''));
        if (eppTaskRaise(EPP_MGP_TASK, $no, "{$supp} - {$name}", $empCode) === null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "The \"" . EPP_MGP_TASK . "\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $sb = [':p_no' => $no];
        eppTaskExec("UPDATE BCS_REJMAT_GPASS SET STATUS = 'T' WHERE MPASS_NO = :p_no", $sb);
        $msg = "Gatepass {$no} sent for authorization.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppMgpLoad($no));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveMatGpass: " . $e->getMessage());
    apiResponse(false, "Unable to save the gatepass. Please try again.", null, 500);
}
