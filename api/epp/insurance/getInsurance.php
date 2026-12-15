<?php
/*
 * Insurance: the page's data.
 * Request:  GET ?site=&groupFrom=&groupTo=
 *   no site         -> { fy, sites, mailOn, letter }
 *   site            -> + { groups }
 *   site + groups   -> + { company, rows: [{code, name, group, groupName, file, sizeKb, mailed, email}] }
 */

require_once __DIR__ . "/insuranceCommon.php";

eppItemAccess($empCode, EPP_INS_PROC, EPP_INS_SCREEN);
try {
    $fy = eppInsFy();
    $out = ['fy' => $fy, 'sites' => eppInsSites($empCode), 'mailOn' => ($_ENV['EPP_INSURANCE_MAIL'] ?? '') === '1', 'letter' => eppInsLetterGet($fy)];
    $site = trim((string)($_GET['site'] ?? ''));
    if ($site !== '') {
        if (!in_array($site, array_column($out['sites'], 'value'), true)) {
            apiResponse(false, "Please select one of your sites.", null, 400, ['site' => "Please select one of your sites."]);
        }
        $out['groups'] = eppInsGroups($site);
        if (trim((string)($_GET['groupFrom'] ?? '')) !== '' || trim((string)($_GET['groupTo'] ?? '')) !== '') {
            [$site, $from, $to, $co] = eppInsScope($_GET, $empCode);
            $out['company'] = isset(EPP_INS_COMPANIES[$co]) ? $co : '';
            $out['rows'] = array_map(fn($r) => array_intersect_key($r, array_flip(['code', 'name', 'group', 'groupName', 'file', 'sizeKb', 'mailed', 'email'])),
                eppInsEmployees($fy, $site, $from, $to));
        }
    }
    apiResponse(true, EPP_INS_SCREEN, $out);
} catch (Throwable $e) {
    error_log("getInsurance: " . $e->getMessage());
    apiResponse(false, "Unable to load the insurance page.", null, 500);
}
