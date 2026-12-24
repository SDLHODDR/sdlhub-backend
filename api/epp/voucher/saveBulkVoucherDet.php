<?php
/*
 * Voucher > Bulk Voucher (old misc_voucher_bulk_sv.php saveDataDet, see bulkCommon.php): saves the
 * employees' amounts of a New bulk voucher (empty or 0 = none).
 * Request:  POST { id, rows: [{ code, amount }] }   errors per row: amt_<its position in rows>
 * Response: the page (getBulkVoucher.php ?id=).
 */

require_once __DIR__ . "/bulkCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppBvAccess($empCode, true);
    $ctx = eppVchContext();
    $bv = eppBvRow(trim((string)($data['id'] ?? '')), $ctx['site']);
    if (!$bv) {
        apiResponse(false, "This bulk voucher isn't there any more. Please reload the page.", null, 404);
    }
    $listed = array_column(eppBvEmployees($bv), 'name', 'code');
    $errors = [];
    $amounts = [];
    foreach (array_values(is_array($data['rows'] ?? null) ? $data['rows'] : []) as $idx => $r) {
        $code = trim((string)($r['code'] ?? ''));
        if ($code === '' || !isset($listed[$code])) {
            apiResponse(false, "The employees changed. Please reload the page.", null, 409);
        }
        $amt = eppObAmt($errors, "amt_{$idx}", $r['amount'] ?? '', 'amount', 13);
        if (!isset($errors["amt_{$idx}"]) && $amt !== '0.00') {
            $amounts[$code] = $amt;
        }
    }
    eppTsErrors($errors);

    $bv = eppBvLockNew($bv['ID'], $ctx);
    $d = [':p_ref' => $bv['ID']];
    eppTaskExec("DELETE FROM BCS_BULK_VOUCHER_DET WHERE REF_ID = :p_ref AND VOUCH_NO IS NULL", $d);
    foreach ($amounts as $code => $amt) {
        $b = [':p_ref' => $bv['ID'], ':p_emp' => $code, ':p_amt' => $amt];
        eppTaskExec(
            "INSERT INTO BCS_BULK_VOUCHER_DET (REF_ID, EMP_CODE, AMOUNT, VOUCH_NO) VALUES (:p_ref, :p_emp, " . eppObN(':p_amt') . ", NULL)",
            $b
        );
    }
    $c = [':p_by' => eppAcBy($empCode), ':p_id' => $bv['ID']];
    eppTaskExec("UPDATE BCS_BULK_VOUCHER SET CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = :p_id", $c);
    eppTsCommit();

    $n = count($amounts);
    apiResponse(true, "Amounts saved ({$n} employee" . ($n === 1 ? '' : 's') . ").", eppBvPage($ctx, 'edit', $bv['ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveBulkVoucherDet", "Unable to save the amounts.");
}
