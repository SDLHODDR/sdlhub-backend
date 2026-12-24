<?php
/*
 * Voucher > SFM Incentive Voucher (old sfm_exp_voucher_sv.php rejectIncentiveVoucher, see
 * sfmCommon.php): removes the employees ticked (not done yet) and tells SFM they were rejected.
 * Request:  POST { date, div, ids: [row id, ...] }
 * Response: the list (getSfmIncentive.php ?date=&div=), with { sfmSent }.
 */

require_once __DIR__ . "/sfmCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSfiAccess($empCode, true);
    $ctx = eppVchContext();
    $errors = [];
    $date = eppObDate($errors, 'date', $data['date'] ?? '', 'date');
    $div = eppSfmDivision($errors, $data['div'] ?? '', $ctx);
    eppTsErrors($errors);
    $ids = eppSfmIds($data['ids'] ?? []);
    eppSfmNeedLink();

    $q = [':p_date' => $date, ':p_div' => $div];
    $sfmIds = array_column(multiRec(
        "SELECT TO_CHAR(SFM_INCT_ID) AS S FROM BCS_SFM_INCENTIVE
          WHERE ID IN (" . eppSfmInList($ids, $q) . ") AND TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD') AND DIVSN_ID = :p_div AND VOUCH_NO IS NULL",
        $q
    ) ?: [], 'S');
    $b = [':p_date' => $date, ':p_div' => $div];
    $in = eppSfmInList($ids, $b);
    $n = eppTaskExec(
        "DELETE FROM BCS_SFM_INCENTIVE WHERE ID IN ({$in}) AND TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD') AND DIVSN_ID = :p_div AND VOUCH_NO IS NULL",
        $b
    );
    if ($n !== count($ids)) {
        eppTsRollback();
        apiResponse(false, "Some of the employees ticked are already done, or aren't there any more. Please reload the list.", null, 409);
    }
    eppTsCommit();

    $sfmIds = array_values(array_filter($sfmIds, fn($s) => trim((string)$s) !== ''));
    $sent = !$sfmIds || eppSfmCall(['rejectIncentiveVouchNo' => 'true', 'INCENTIVEDATA' => json_encode(implode(',', $sfmIds))]) !== null;
    $msg = "{$n} incentive" . ($n === 1 ? '' : 's') . " rejected.";
    if (!$sent) {
        $msg .= " The SFM system couldn't be told; please tell the SFM team.";
    }
    apiResponse(true, $msg, eppSfiList($date, $div) + ['sfmSent' => $sent]);
} catch (Throwable $e) {
    eppAcFail($e, "rejectSfmIncentive", "Unable to reject the incentives.");
}
