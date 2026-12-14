<?php
/*
 * Adjustment Issue - Receipt: Confirm (as the old page, no task): posts the New bulk issue and receipt of the date + item
 * series (every location's lines). The issue's stock is allocated and issued (alloct_stock_bal + upd_stock_bal), the
 * receipt's received (upd_stock_bal_recp); both become Authorized. Any stock call failing rolls everything back.
 * Request:  POST { tranDate, itemSer, loc }
 * Response: the grid, as getAdjBulk.php's { issueNo, receiptNo, rows }
 */

require_once __DIR__ . "/adjBulkCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppAdbAccess($empCode);
    $site = eppAdiSite();
    [$date, $ser, $loc] = eppAdbCriteria($data, $site);

    $done = [];
    foreach (['I', 'R'] as $type) {
        $no = eppAdbOpen($site, $date, $ser, $type);
        if ($no === '') {
            continue;
        }
        eppAdiLock($no);
        if ($type === 'I') {
            eppAdiStock('alloc', $no, $site, $date);
            eppAdiStock('issue', $no, $site, $date);
        } else {
            eppAdiStock('receive', $no, $site, $date);
        }
        $b = [':p_id' => $no];
        eppTaskExec("UPDATE BCS_ADJ_ISSUE_RECEIPT SET CONFIRMED = 'Y', CONF_DATE = SYSDATE WHERE TRAN_ID = :p_id", $b);
        $done[] = ($type === 'I' ? 'Issue ' : 'Receipt ') . $no;
    }
    if (!$done) {
        apiResponse(false, "There is nothing to confirm for this date and item series. Please save the count first.", null, 400);
    }
    oci_commit($sql___func___con);

    apiResponse(true, "Confirmed: " . implode(', ', $done) . ".", eppAdbGrid($site, $date, $ser, $loc));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("confirmAdjBulk: " . $e->getMessage());
    apiResponse(false, "Unable to confirm the adjustment. Please try again.", null, 500);
}
