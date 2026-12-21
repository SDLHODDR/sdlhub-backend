<?php
/*
 * Retail Sales actions:
 *   POST { action: "fetch" }                      Get Data: the web shop's orders of yesterday and today into BCS_SO_ONLINE
 *   POST { action: "saveLots", id, lots: [{lotNo, qty}] }   a line's lots (they must add up to its quantity)
 *   POST { action: "createSo" }                   Create Sale Order for the lines with lots and no order
 *   POST { action: "createInvoice" }              Create Invoice (despatch, invoice and postings) for the orders not invoiced
 * Response: the list again, as getRetail.php (fetch / createSo / createInvoice); saveLots: { lots, lotsOk } of the line
 *
 * Each action is one transaction: if any order or invoice fails, nothing of it is kept.
 */

require_once __DIR__ . "/retailCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppRtlAccess($empCode, true);
    $site = eppPoSite();
    $date = eppRtlDate();
    $by = eppSoBy($empCode);
    $action = (string)($data['action'] ?? '');
    $reload = function (string $msg) use ($site, $date) {
        $out = ['canEdit' => true, 'site' => $site, 'date' => $date] + eppRtlLoad($site, $date);
        oci_rollback($GLOBALS['sql___func___con']);
        apiResponse(true, $msg, $out);
    };

    if ($action === 'fetch') {
        $res = eppRtlFetch(eppRtlApiOrders(), $site, $date, $by);
        oci_commit($sql___func___con);
        $skip = implode(', ', array_map(fn($s, $n) => "{$n} at {$s}", array_keys($res['elsewhere']), $res['elsewhere']));
        $reload("{$res['orders']} web order(s) read, {$res['added']} new line(s)." . ($skip !== '' ? " Already brought in elsewhere: {$skip}." : ''));
    }
    if ($action === 'saveLots') {
        $id = trim((string)($data['id'] ?? ''));
        eppRtlSaveLots($id, (array)($data['lots'] ?? []), $site, $date, $by);
        oci_commit($sql___func___con);
        $lots = array_map(fn($l) => ['lotNo' => $l['lotNo'], 'qty' => $l['qty']], array_values(array_filter(
            eppRtlLots($id, $site, $date)['lots'],
            fn($l) => $l['qty'] !== ''
        )));
        oci_rollback($sql___func___con);
        apiResponse(true, "Lots saved.", ['lots' => $lots]);
    }
    if ($action === 'createSo') {
        $made = eppRtlCreateSo($site, $by);
        oci_commit($sql___func___con);
        $reload(count($made) . " sale order(s) made: " . implode(', ', $made) . ".");
    }
    if ($action === 'createInvoice') {
        $made = eppRtlCreateInvoice($site, $date, $empCode);
        oci_commit($sql___func___con);
        $reload(count($made) . " invoice(s) made: " . implode(', ', $made) . ".");
    }
    apiResponse(false, "Unknown action.", null, 400);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("retailAction: " . $e->getMessage());
    apiResponse(false, "Unable to complete the action. Please try again.", null, 500);
}
