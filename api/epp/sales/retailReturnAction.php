<?php
/*
 * Sale Return (Retail Sales): POST { action: "return", inv } - the whole invoice back and authorized at once (one
 * transaction: stock, credit note with its "so_cr_note" task, S-RET gentran).
 * Response: { id, crNo, inv } (inv: the invoice again, now with its return)
 */

require_once __DIR__ . "/rsretCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppRsrAccess($empCode, true);
    $site = eppPoSite();
    $action = (string)($data['action'] ?? '');
    $inv = mb_strtoupper(trim((string)($data['inv'] ?? '')));
    if ($action !== 'return') {
        apiResponse(false, "Unknown action.", null, 400);
    }
    if ($inv === '') {
        apiResponse(false, "Please select the invoice.", null, 400);
    }
    $res = eppRsrReturn($inv, $site, $empCode);
    oci_commit($sql___func___con);
    $out = $res + ['inv' => eppRsrLoad($inv, $site)];
    oci_rollback($sql___func___con);
    apiResponse(true, "Sale return {$res['id']} made" . ($res['crNo'] !== '' ? ", credit note {$res['crNo']} sent for approval." : '.'), $out);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("retailReturnAction: " . $e->getMessage());
    apiResponse(false, "Unable to return the invoice. Please try again.", null, 500);
}
