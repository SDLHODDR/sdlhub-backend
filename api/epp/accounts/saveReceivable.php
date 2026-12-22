<?php
/*
 * Op. Balance > Receivables (old receivables_sv.php, see opBalCommon.php): adds or changes an opening bill.
 * Request:  POST { tranId ("" = new), code, tranDate, dueDate, tranSer, acct, cctr, tot, adj, billNo, billDate }
 * Response: { tranId, rows, accounts, tranSers, defaults }
 */

require_once __DIR__ . "/opBalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppObAccess($empCode, 'rcv');
    $ctx = eppObContext();
    [$tranId, $changed] = eppObSaveBill('rcv', $ctx, $data);
    eppTsCommit();
    $type = strtoupper(trim((string)('C')));
    apiResponse(true, $changed ? "Bill {$tranId} changed." : "Bill {$tranId} added.",
        ['tranId' => $tranId] + eppObBillView('rcv', $ctx, $type, trim((string)($data['code'] ?? ''))));
} catch (Throwable $e) {
    eppAcFail($e, "saveReceivable", "Unable to save the bill.");
}
