<?php
/*
 * Site Items page start-up (the item picker searches with getSiteItems.php).
 * Request: GET [?task=] (opened from a site-item task: that task's site)
 * Response: { site, canEdit, count, options, sizes }
 */

require_once __DIR__ . "/siteItemCommon.php";

try {
    $access = eppSitmAccess($empCode);
    $site = eppSitmSite($empCode, trim((string)($_GET['task'] ?? '')));
    $count = multiRec("SELECT COUNT(*) AS N FROM BCS_SITE_ITEMS WHERE SITE_CODE = :p_site", [':p_site' => $site]);
    $sizes = eppItemSizes();
    apiResponse(true, "OK", [
        'site'    => $site,
        'canEdit' => $access === 'edit',
        'count'   => (int)($count[0]['N'] ?? 0),
        'options' => eppSitmOptions(),
        'sizes'   => [
            'BCS_SITE_ITEMS'      => $sizes['BCS_SITE_ITEMS'] ?? [],
            'BCS_SITE_ITEM_SPECS' => $sizes['BCS_SITE_ITEM_SPECS'] ?? [],
        ],
    ]);
} catch (Throwable $e) {
    error_log("getSiteItemSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the Site Items page. Please try again.", null, 500);
}
