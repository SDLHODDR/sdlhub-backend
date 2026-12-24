<?php
/*
 * Voucher > SFM Expense Voucher (old sfm_exp_voucher_sv.php rejectVoucher, see sfmCommon.php):
 * removes the employees ticked (no voucher yet) and tells SFM they were rejected.
 * Request:  POST { prd, div, ids: [row id, ...] }
 * Response: the list (getSfmExpense.php ?prd=&div=), with { sfmSent }.
 */

require_once __DIR__ . "/sfmCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSfeAccess($empCode, true);
    $ctx = eppVchContext();
    $errors = [];
    $prd = eppSfePeriod($errors, $data['prd'] ?? '', $ctx);
    $div = eppSfmDivision($errors, $data['div'] ?? '', $ctx);
    eppTsErrors($errors);
    $ids = eppSfmIds($data['ids'] ?? []);
    eppSfmNeedLink();

    $q = [':p_prd' => $prd, ':p_div' => $div];
    $sfmIds = array_column(multiRec(
        "SELECT TO_CHAR(SFM_EXP_ID) AS S FROM BCS_SFM_EXPENSE
          WHERE ID IN (" . eppSfmInList($ids, $q) . ") AND PRD_CODE = :p_prd AND DIVSN_ID = :p_div AND VOUCH_NO IS NULL FOR UPDATE",
        $q
    ) ?: [], 'S');
    $b = [':p_prd' => $prd, ':p_div' => $div];
    $in = eppSfmInList($ids, $b);
    $n = eppTaskExec("DELETE FROM BCS_SFM_EXPENSE WHERE ID IN ({$in}) AND PRD_CODE = :p_prd AND DIVSN_ID = :p_div AND VOUCH_NO IS NULL", $b);
    if ($n !== count($ids)) {
        eppTsRollback();
        apiResponse(false, "Some of the employees ticked already have a voucher, or aren't there any more. Please reload the list.", null, 409);
    }
    eppTsCommit();

    $sfmIds = array_values(array_filter($sfmIds, fn($s) => trim((string)$s) !== ''));
    $sent = !$sfmIds || eppSfmCall(['rejectVouchNo' => 'true', 'EXPDATA' => json_encode(implode(',', $sfmIds))]) !== null;
    $msg = "{$n} expense" . ($n === 1 ? '' : 's') . " rejected.";
    if (!$sent) {
        $msg .= " The SFM system couldn't be told; please tell the SFM team.";
    }
    apiResponse(true, $msg, eppSfeList($prd, $div) + ['sfmSent' => $sent]);
} catch (Throwable $e) {
    eppAcFail($e, "rejectSfmExpense", "Unable to reject the expenses.");
}
