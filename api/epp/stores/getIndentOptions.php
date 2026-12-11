<?php
/*
 * Indent: the choices for adding / changing a line of a New indent.
 * Request:  GET ?ind=<IND_NO>[&item=<the line's own item, when changing it>]
 * Response: { items, priorities, suppliers, packings: [{ value, label }], defaultPriority }
 */

require_once __DIR__ . "/indentCommon.php";

try {
    eppIndAccess($empCode, true);
    $site = eppIndSite();
    $indNo = mb_strtoupper(trim((string)($_GET['ind'] ?? '')));
    $ind = eppIndEditable($indNo, $site);
    $item = mb_strtoupper(trim((string)($_GET['item'] ?? '')));
    apiResponse(true, "OK", eppIndLineOptions($ind, $item));
} catch (Throwable $e) {
    error_log("getIndentOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the items. Please try again.", null, 500);
}
