<?php
/*
 * The rota of payroll groups for a date range (old emp_shift_rota.php's Get Data).
 * Request: POST { from, to (YYYY-MM-DD, at most 7 days), groups: [codes] }
 * Response: as eppRotaGet. Field errors come back in `errors` (400).
 */

require_once __DIR__ . "/shiftRotaCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppRotaAccess($empCode);
    [$from, $to, $groups, $dates] = eppRotaRange($data);
    apiResponse(true, "OK", eppRotaGet($from, $to, $groups, $dates));
} catch (Throwable $e) {
    error_log("getShiftRota: " . $e->getMessage());
    apiResponse(false, "Unable to load the rota. Please try again.", null, 500);
}
