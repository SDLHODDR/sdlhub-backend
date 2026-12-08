<?php
/*
 * One sales person (with its sites and open task, if any).
 * Request: GET ?code=
 */

require_once __DIR__ . "/salesPersonCommon.php";

try {
    eppSpAccess($empCode);
    $code = mb_strtoupper(trim((string)($_GET['code'] ?? '')));
    if ($code === '') {
        apiResponse(false, "Please select a sales person.", null, 400);
    }
    $person = eppSpGet($code);
    if (!$person) {
        apiResponse(false, "Sales person not found.", null, 404);
    }
    apiResponse(true, "OK", $person);
} catch (Throwable $e) {
    error_log("getSalesPerson: " . $e->getMessage());
    apiResponse(false, "Unable to load the sales person. Please try again.", null, 500);
}
