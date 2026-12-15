<?php
/*
 * Deletes an address, division email or SO-PO-SO row of a customer (site rows are never
 * deleted, as before). Like a save, it sets the customer New ('N'), to be sent for authorization.
 * The billing address can't be deleted (mark another address as billing first).
 * Request: POST { section: address | email | link, code, id }
 * Response: { customer (reloaded) }
 */

require_once __DIR__ . "/customerCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

const EPP_CUST_DELETABLE = [
    'address' => ['BCS_CUSTOMER_ADDR', "CUST_CODE = :p_cust_code"],
    'email'   => ['BCS_SUNDRY_EMAIL', "SUNDRY_TYPE = 'C' AND SUNDRY_CODE = :p_cust_code"],
    'link'    => ['BCS_SO_PO_SO', "CUST_CODE = :p_cust_code"],
];

try {
    $section = strtolower(trim((string)($data['section'] ?? '')));
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $id = eppCustRowId($data['id'] ?? '');
    if (!isset(EPP_CUST_DELETABLE[$section]) || $code === '' || $id === '') {
        apiResponse(false, "Invalid request.", null, 400);
    }
    eppCustCanChange($empCode, $code);
    [$table, $owner] = EPP_CUST_DELETABLE[$section];

    if ($section === 'address') {
        $row = multiRec("SELECT BILL_ADDR_FLAG FROM BCS_CUSTOMER_ADDR WHERE ID = :p_id AND {$owner}", [':p_id' => $id, ':p_cust_code' => $code]);
        if (!empty($row) && trim((string)$row[0]['BILL_ADDR_FLAG']) === 'Y') {
            apiResponse(false, "The billing address can't be deleted. Mark another address as billing first.", null, 409);
        }
    }
    $binds = [':p_id' => $id, ':p_cust_code' => $code];
    if (eppCustExec("DELETE FROM {$table} WHERE ID = :p_id AND {$owner}", $binds) === 0) {
        apiResponse(false, "This row no longer exists. Please reload.", null, 404);
    }

    eppCustChanged($code, $empCode);
    oci_commit($sql___func___con);
    apiResponse(true, "Deleted. Send the customer for authorization when it is complete.", ['customer' => eppCustGet($code)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("deleteCustomerRow: " . $e->getMessage());
    apiResponse(false, "Unable to delete. Please try again.", null, 500);
}
