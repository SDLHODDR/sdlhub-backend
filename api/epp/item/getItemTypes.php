<?php
/*
 * Item Type page: the item types with their details.
 * Response: { types: [{ code, descr, status, label }], sizes: { COLUMN: length } }
 */

require_once __DIR__ . "/itemTypeCommon.php";

try {
    apiResponse(true, "OK", ['types' => eppItemTypeList(), 'sizes' => eppItemSizes()['BCS_ITEM_TYPE'] ?? []]);
} catch (Throwable $e) {
    error_log("getItemTypes: " . $e->getMessage());
    apiResponse(false, "Unable to load the item types. Please try again.", null, 500);
}
