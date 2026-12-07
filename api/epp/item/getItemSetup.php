<?php
/*
 * Items page start-up (the item picker searches with getItems.php).
 * Response: { options: {statuses, yesNo, divisions, series}, sites: [{code, finEntity}], site, count, sizes }
 */

require_once __DIR__ . "/itemMasterCommon.php";

try {
    $count = multiRec("SELECT COUNT(*) AS N FROM BCS_ITEM");
    apiResponse(true, "OK", [
        'options' => eppItmOptions(),
        'sites'   => eppItemSites(),
        'site'    => eppTaskSite(),
        'count'   => (int)($count[0]['N'] ?? 0),
        'sizes'   => ['BCS_ITEM' => eppItemSizes()['BCS_ITEM'] ?? []],
    ]);
} catch (Throwable $e) {
    error_log("getItemSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the Items page. Please try again.", null, 500);
}
