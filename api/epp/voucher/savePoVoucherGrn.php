<?php
/*
 * Voucher > Purchase Voucher (old po_voucher_sv.php saveGrnData, see poVoucherCommon.php): the
 * voucher's GRNs, replacing what it had.
 * Request:  POST { tranId, rows: [{ id (the GRN), amount }] }   (amount empty / 0 = not on it)
 * Response: the page (getPoVoucher.php ?id=).   Field errors: grn_<id>.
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
    foreach (eppPvGrns($pv, $ctx, true) as $g) {
        $open[$g['id']] = $g;
    }

    $errors = [];
    $picked = [];
    foreach (is_array($data['rows'] ?? null) ? $data['rows'] : [] as $r) {
        $gid = eppItemText($r['id'] ?? '');
        $field = "grn_{$gid}";
        $amt = eppNjAmt($errors, $field, $r['amount'] ?? '', 'amount');
        if (isset($errors[$field]) || $amt === '0.000') {
            continue;
        }
        $g = $open[$gid] ?? null;
        if (!$g) {
            $errors[$field] = "GRN {$gid} can't be taken on this voucher any more. Please reload the page.";
        } elseif (isset($picked[$gid])) {
            $errors[$field] = "GRN {$gid} is listed twice.";
        } elseif (str_starts_with(eppObSub($g['left'], $amt), '-')) {
            $errors[$field] = "At most {$g['left']} of GRN {$gid} can be taken.";
        } else {
            $picked[$gid] = $amt;
        }
    }
    if ($errors) {
        eppTsRollback();
    }
    eppTsErrors($errors);

    $b = [':p_id' => $pv['TRAN_ID']];
    eppTaskExec("DELETE FROM BCS_PO_VOUCHER_DETAILS WHERE TRAN_ID = :p_id", $b);
    $dept = trim((string)(multiRec("SELECT DEPT_CODE FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_me", [':p_me' => $empCode])[0]['DEPT_CODE'] ?? ''));
    foreach ($picked as $gid => $amt) {
        $ib = [
            ':p_id' => $pv['TRAN_ID'], ':p_grn' => $gid, ':p_amt' => $amt, ':p_emp' => mb_substr($empCode, 0, 10),
            ':p_dept' => $dept === '' ? null : mb_substr($dept, 0, 5), ':p_site' => $ctx['site'],
        ];
        $n = eppTaskExec(
            "INSERT INTO BCS_PO_VOUCHER_DETAILS (TRAN_ID, TRAN_ID_RCP, ACCT_CODE, CCTR_CODE, AMOUNT, EMP_CODE, TAX_AMT, EXCH_RATE, DEPT_CODE, PURC_ORDER)
             SELECT :p_id, R.TRAN_ID, S.ACCT_CODE_AP, S.CCTR_CODE_AP, " . eppObN(':p_amt') . ", :p_emp, 0, V.EXCH_RATE, :p_dept, R.PURC_ORDER
               FROM BCS_PO_RECEIPT R
               JOIN BCS_PO_VOUCHER V ON V.TRAN_ID = :p_id
               JOIN BCS_SUPPLIER S ON S.SUPP_CODE = V.SUPP_CODE
              WHERE R.TRAN_ID = :p_grn AND R.SITE_CODE = :p_site AND R.SUPP_CODE = V.SUPP_CODE",
            $ib
        );
        if ($n !== 1) {
            eppTsRollback();
            apiResponse(false, "GRN {$gid} can't be taken on this voucher any more. Please reload the page.", null, 409);
        }
    }
    eppPvRetotal($pv['TRAN_ID'], $empCode);
    eppTsCommit();

    apiResponse(true, $picked ? "GRNs of voucher {$pv['TRAN_ID']} saved." : "Voucher {$pv['TRAN_ID']} has no GRNs now.", eppPvPage($ctx, 'edit', $pv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "savePoVoucherGrn", "Unable to save the GRNs.");
}
