<?php
/*
 * Item Series page start-up.
 * Response: { series: [{code, label, status}], options: {accounts, locations, sites: [{code, finEntity}]}, sizes }
 */

require_once __DIR__ . "/itemSeriesCommon.php";

try {
    $sizes = eppItemSizes();
    apiResponse(true, "OK", [
        'series'  => eppIserList(),
        'options' => eppIserOptions(),
        'sizes'   => ['BCS_ITEMSER' => $sizes['BCS_ITEMSER'] ?? []],
    ]);
} catch (Throwable $e) {
    error_log("getItemSeriesSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the Item Series page. Please try again.", null, 500);
}
