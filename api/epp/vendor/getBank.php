<?php
/*
 * One bank (with its sites and open task, if any).
 * Request: GET ?code=
 */

require_once __DIR__ . "/bankCommon.php";

try {
    eppBankAccess($empCode);
    $code = mb_strtoupper(trim((string)($_GET['code'] ?? '')));
    if ($code === '') {
        apiResponse(false, "Please select a bank.", null, 400);
    }
    $bank = eppBankGet($code);
    if (!$bank) {
        apiResponse(false, "Bank not found.", null, 404);
    }
    apiResponse(true, "OK", $bank);
} catch (Throwable $e) {
    error_log("getBank: " . $e->getMessage());
    apiResponse(false, "Unable to load the bank. Please try again.", null, 500);
}
