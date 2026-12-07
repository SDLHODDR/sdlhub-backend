<?php
/*
 * One item with its divisions and sites.
 * Request: GET ?code=
 */

require_once __DIR__ . "/itemMasterCommon.php";

try {
    $code = eppItemText($_GET['code'] ?? '');
    if ($code === '') {
        apiResponse(false, "Please select an item.", null, 400);
    }
    $item = eppItmGet($code);
    if (!$item) {
        apiResponse(false, "Item not found.", null, 404);
    }
    apiResponse(true, "OK", $item);
} catch (Throwable $e) {
    error_log("getItem: " . $e->getMessage());
    apiResponse(false, "Unable to load the item. Please try again.", null, 500);
}
