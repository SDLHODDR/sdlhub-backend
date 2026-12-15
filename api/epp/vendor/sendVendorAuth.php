<?php
/*
 * Vendor masters: "Send For Authorization" - sends the whole record (all its tabs) once: pending
 * ('T') and its one task raised. Saving a tab raises no task (vendorCommon.php, eppVndChanged).
 * Request:  POST { kind: customer | supplier | transporter | bank | salesPerson, code }
 * Response: { record (reloaded), list (picker list) }
 */

const EPP_VND_SEND_KINDS = [
    // file, access function, task group, record function, list function, name field
    'customer'    => ['customerCommon',    'eppCustAccess', 'customer',    'eppCustGet', 'eppCustList', 'CUST_NAME'],
    'supplier'    => ['supplierCommon',    'eppSuppAccess', 'supplier',    'eppSuppGet', 'eppSuppList', 'SUPP_NAME'],
    'transporter' => ['transporterCommon', 'eppTranAccess', 'transporter', 'eppTranGet', 'eppTranList', 'TRAN_NAME'],
    'bank'        => ['bankCommon',        'eppBankAccess', 'bank',        'eppBankGet', 'eppBankList', 'BANK_NAME'],
    'salesPerson' => ['salesPersonCommon', 'eppSpAccess',   'salesperson', 'eppSpGet',   'eppSpList',   'SP_NAME'],
];

require_once __DIR__ . "/vendorCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
$kind = (string)($data['kind'] ?? '');
if (!isset(EPP_VND_SEND_KINDS[$kind])) {
    apiResponse(false, "Unknown page.", null, 400);
}
[$commonFile, $accessFn, $taskGroup, $getFn, $listFn, $nameField] = EPP_VND_SEND_KINDS[$kind];
require_once __DIR__ . "/{$commonFile}.php";

try {
    $accessFn($empCode, true);
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $record = $code === '' ? null : $getFn($code);
    if (!$record) {
        apiResponse(false, "This record no longer exists. Please reload.", null, 404);
    }

    eppVndSend($taskGroup, $record['code'], (string)($record['basic'][$nameField] ?? ''), $empCode);
    oci_commit($sql___func___con);

    apiResponse(true, "Sent for authorization.", ['record' => $getFn($record['code']), 'list' => $listFn()]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("sendVendorAuth: " . $e->getMessage());
    apiResponse(false, "Unable to send for authorization. Please try again.", null, 500);
}
