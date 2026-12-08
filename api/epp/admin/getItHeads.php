<?php
/*
 * Heads not yet set up for a financial year + section (old it_return_setup_sv.php?get_heads).
 * Request: GET ?fy=&section=
 */

require_once __DIR__ . "/itSetupCommon.php";

try {
    eppItsAccess($empCode);
    apiResponse(true, "OK", eppItsHeads(trim((string)($_GET['fy'] ?? '')), trim((string)($_GET['section'] ?? ''))));
} catch (Throwable $e) {
    error_log("getItHeads: " . $e->getMessage());
    apiResponse(false, "Unable to load the heads. Please try again.", null, 500);
}
