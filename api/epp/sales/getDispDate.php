<?php
/*
 * Change Dispatch Date.
 * Request:  GET [?site=<SITE_CODE>]
 * Response: { canEdit, sites, site, date, rows|null }   (rows only with a site: Get Data)
 */

require_once __DIR__ . "/dispDateCommon.php";

try {
    $access = eppCddAccess($empCode);
    $site = strtoupper(trim((string)($_GET['site'] ?? '')));
    $sites = eppVndUserSites($empCode);
    $rows = null;
    if ($site !== '') {
        $rows = eppCddRows(eppCddSite($empCode, $site));
    }
    $login = eppTaskSite();
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", [
        'canEdit' => $access === 'edit',
        'sites'   => $sites,
        'site'    => $site !== '' ? $site : (in_array($login, array_column($sites, 'value'), true) ? $login : ''),
        'date'    => eppCddDate(),
        'rows'    => $rows,
    ]);
} catch (Throwable $e) {
    error_log("getDispDate: " . $e->getMessage());
    apiResponse(false, "Unable to load the despatches. Please try again.", null, 500);
}
