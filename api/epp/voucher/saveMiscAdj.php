<?php
/*
 * Voucher > Miscellaneous Voucher (old misc_voucher_sv.php saveAdj, see miscCommon.php): the
 * party's advances this voucher adjusts (BCS_MISC_VOUCHER_ADJ), replacing what it had.
 * Request:  POST { kind: "MV", tranId, rows: [{ payId, amount }] }   (amount 0 / missing = not adjusted)
 * Response: the page (getMisc.php ?id=).
 */

require_once __DIR__ . "/miscCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $kind = eppMvKind($data['kind'] ?? '');
    if ($kind !== 'MV') {
        apiResponse(false, "Only a miscellaneous voucher adjusts advances.", null, 400);
    }
    eppMvAccess($empCode, $kind, true);
    $ctx = eppVchContext();
    $mv = eppMvMustEdit(eppMvRow($kind, eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);
    $open = [];
    foreach (eppMvAdvances($mv, $ctx, true) as $a) {
        $open[$a['payId']] = $a;
    }

    $errors = [];
    $picked = [];
    $total = '0.000';
    foreach (is_array($data['rows'] ?? null) ? $data['rows'] : [] as $r) {
        $payId = eppItemText($r['payId'] ?? '');
        $field = "adj_{$payId}";
        $amt = eppObAmt($errors, $field, $r['amount'] ?? '', 'amount', 13);
        if (isset($errors[$field]) || $amt === '0.00') {
            continue;
        }
        if (!isset($open[$payId])) {
            $errors[$field] = "Advance {$payId} can't be adjusted any more. Please reload the page.";
            continue;
        }
        if (str_starts_with(eppObSub($open[$payId]['max'], $amt), '-')) {
            $errors[$field] = "At most {$open[$payId]['max']} is left to adjust on advance {$open[$payId]['advNo']}.";
            continue;
        }
        $picked[$payId] = $amt;
        $total = eppObSub($total, '-' . $amt);
    }
    if (!$errors && $picked && str_starts_with(eppObSub($mv['NET'], $total), '-')) {
        $errors['adjTotal'] = "The advances adjusted (" . substr($total, 0, -1) . ") can't be more than the voucher's net amount ({$mv['NET']}).";
    }
    eppTsErrors($errors);

    $b = [':p_tran' => $mv['TRAN_ID']];
    eppTaskExec("DELETE FROM BCS_MISC_VOUCHER_ADJ WHERE TRAN_ID = :p_tran", $b);
    foreach ($picked as $payId => $amt) {
        $a = $open[$payId];
        $ib = [
            ':p_tran' => $mv['TRAN_ID'], ':p_adv' => $a['advNo'], ':p_pay' => $payId, ':p_ser' => $a['ser'], ':p_tot' => $a['tot'],
            ':p_amt' => $amt, ':p_by' => eppAcBy($empCode),
        ];
        eppTaskExec(
            "INSERT INTO BCS_MISC_VOUCHER_ADJ (TRAN_ID, TRAN_ID_ADJ, TRAN_ID_PAY, TRAN_REF, TOT_AMT, ADJ_AMT, CHG_ON, CHG_BY)
             VALUES (:p_tran, :p_adv, :p_pay, :p_ser, " . eppObN(':p_tot') . ", " . eppObN(':p_amt') . ", SYSDATE, :p_by)",
            $ib
        );
    }
    eppMvChanged($kind, $mv, $empCode);
    eppTsCommit();

    apiResponse(true, $picked ? "Advance adjustment saved." : "No advances adjusted.", eppMvPage($kind, $ctx, 'edit', $mv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveMiscAdj", "Unable to save the advance adjustment.");
}
