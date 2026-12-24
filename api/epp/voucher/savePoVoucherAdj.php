<?php
/*
 * Voucher > Purchase Voucher (old po_voucher_sv.php saveadv, see poVoucherCommon.php): the
 * advances and debit notes the voucher adjusts, replacing what it had. The net amount (GRNs -
 * adjusted + rounding) can't go below zero.
 * Request:  POST { tranId, rows: [{ payId, amount }] }   (amount empty / 0 = not adjusted)
 * Response: the page (getPoVoucher.php ?id=).   Field errors: adj_<payId>.
 */

require_once __DIR__ . "/poVoucherCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPvAccess($empCode, true);
    $ctx = eppVchContext();
    $pv = eppPvLockForChange(eppItemText($data['tranId'] ?? ''), $ctx, $empCode);
    $open = [];
    foreach (eppPvAdjustments($pv, $ctx, true) as $a) {
        $open[$a['payId']] = $a;
    }

    $errors = [];
    $picked = [];
    $total = '0.000';
    foreach (is_array($data['rows'] ?? null) ? $data['rows'] : [] as $r) {
        $pid = eppItemText($r['payId'] ?? '');
        $field = "adj_{$pid}";
        $amt = eppObAmt($errors, $field, $r['amount'] ?? '', 'amount', 13);
        if (isset($errors[$field]) || $amt === '0.00') {
            continue;
        }
        $a = $open[$pid] ?? null;
        if (!$a) {
            $errors[$field] = "This can't be adjusted on this voucher any more. Please reload the page.";
        } elseif (isset($picked[$pid])) {
            $errors[$field] = "{$a['ref']} is listed twice.";
        } elseif (str_starts_with(eppObSub($a['left'], $amt), '-')) {
            $errors[$field] = "At most {$a['left']} of {$a['ref']} is left to adjust.";
        } else {
            $picked[$pid] = $amt;
            $total = eppObSub($total, '-' . $amt);
        }
    }
    if (!$errors) {
        $net = eppObSub(eppObSub($pv['BILL'], $total), '-' . $pv['RND']);
        if (str_starts_with($net, '-')) {
            $errors['adjustments'] = "The adjustments (" . substr($total, 0, -1) . ") are more than the voucher's GRNs plus rounding ("
                . substr(eppObSub($pv['BILL'], '-' . $pv['RND']), 0, -1) . ").";
        }
    }
    if ($errors) {
        eppTsRollback();
    }
    eppTsErrors($errors);

    $b = [':p_id' => $pv['TRAN_ID']];
    eppTaskExec("DELETE FROM BCS_PO_VOUCHER_ADJ WHERE TRAN_ID = :p_id", $b);
    foreach ($picked as $pid => $amt) {
        $a = $open[$pid];
        $ib = [':p_id' => $pv['TRAN_ID'], ':p_ref' => $a['ref'], ':p_tot' => $a['tot'], ':p_amt' => $amt, ':p_by' => eppAcBy($empCode)];
        eppTaskExec(
            "INSERT INTO BCS_PO_VOUCHER_ADJ (TRAN_ID, TRAN_ID_ADJ, TOT_AMT, ADJ_AMT, CHG_ON, CHG_BY)
             VALUES (:p_id, :p_ref, " . eppObN(':p_tot') . ", " . eppObN(':p_amt') . ", SYSDATE, :p_by)",
            $ib
        );
    }
    eppPvRetotal($pv['TRAN_ID'], $empCode);
    eppTsCommit();

    apiResponse(true, $picked ? "Adjustments of voucher {$pv['TRAN_ID']} saved." : "Voucher {$pv['TRAN_ID']} adjusts nothing now.", eppPvPage($ctx, 'edit', $pv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "savePoVoucherAdj", "Unable to save the adjustments.");
}
