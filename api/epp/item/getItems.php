<?php
/*
 * Items matching a search (code or description), for the picker.
 * Request: GET ?q=     Response: [{value, label}] (at most 50)
 */

require_once __DIR__ . "/itemMasterCommon.php";

try {
    apiResponse(true, "OK", eppItemSearch((string)($_GET['q'] ?? '')));
} catch (Throwable $e) {
    error_log("getItems: " . $e->getMessage());
    apiResponse(false, "Unable to search the items.", null, 500);
}
