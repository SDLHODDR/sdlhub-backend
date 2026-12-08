<?php
/*
 * Outward: reference numbers that can be chosen (of the EPP year, not used by any outward yet).
 * Request:  GET ?q=<part of the number or of "To">   (empty = the latest)
 * Response: { refs: [{value, label, dept, from, to, place, remarks}] }  at most EPP_OUT_REF_LIMIT
 */

require_once __DIR__ . "/outwardCommon.php";

[, $fr, $to] = eppOutContext();
$q = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($q) > 50) {
    $q = mb_substr($q, 0, 50);
}

try {
    apiResponse(true, "OK", ['refs' => eppOutRefs($fr, $to, $q), 'limit' => EPP_OUT_REF_LIMIT]);
} catch (Throwable $e) {
    error_log("getOutwardRefs: " . $e->getMessage());
    apiResponse(false, "Unable to load the reference numbers. Please try again.", null, 500);
}
