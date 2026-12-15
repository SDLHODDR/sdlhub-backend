<?php
/*
 * Nominee Mail: the page's data.
 * Request:  GET ?site=&group=
 *   no site       -> { sites, mailOn }
 *   site          -> { sites, mailOn, groups }
 *   site + group  -> { sites, mailOn, groups, rows: [{ code, name, email, doj, esi, mailedOn }] }
 */

require_once __DIR__ . "/nomineeMailCommon.php";

eppItemAccess($empCode, EPP_NOM_PROC, EPP_NOM_SCREEN);
try {
    $out = ['sites' => eppNomSites($empCode), 'mailOn' => ($_ENV['EPP_NOMINEE_MAIL'] ?? '') === '1'];
    $site = trim((string)($_GET['site'] ?? ''));
    $group = trim((string)($_GET['group'] ?? ''));
    if ($site !== '') {
        eppNomCheckSite($site, $empCode);
        $out['groups'] = eppNomGroups($site);
        if ($group !== '') {
            if (!in_array($group, array_column($out['groups'], 'value'), true)) {
                apiResponse(false, "Please select a group of the site.", null, 400, ['group' => "Please select a group of the site."]);
            }
            $out['rows'] = eppNomEmployees($site, $group);
        }
    }
    apiResponse(true, "Nominee Mail", $out);
} catch (Throwable $e) {
    error_log("getNomineeMail: " . $e->getMessage());
    apiResponse(false, "Unable to load the nominee mail page.", null, 500);
}
