<?php
/*
 * Op. Balance > Payables (old paybles_sv.php, see opBalCommon.php): adds or changes an opening bill.
 * Request:  POST { tranId ("" = new), type, code, tranDate, dueDate, tranSer, acct, cctr, tot, adj, billNo, billDate }
 * Response: { tranId, rows, accounts, tranSers, defaults }
 */

require_once __DIR__ . "/opBalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppObAccess($empCode, 'pay');
    $ctx = eppObContext();
    [$tranId, $changed] = eppObSaveBill('pay', $ctx, $data);
    eppTsCommit();
    $type = strtoupper(trim((string)($data['type'] ?? '')));
    apiResponse(true, $changed ? "Bill {$tranId} changed." : "Bill {$tranId} added.",
        ['tranId' => $tranId] + eppObBillView('pay', $ctx, $type, trim((string)($data['code'] ?? ''))));
} catch (Throwable $e) {
    eppAcFail($e, "savePayable", "Unable to save the bill.");
}
