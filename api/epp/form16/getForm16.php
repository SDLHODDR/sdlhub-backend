<?php
/*
 * Form 16 Upload - Mail: the page's data.
 * Request:  GET ?type=&groups=a,b  -> { fy, groups, mailOn, rows? }
 */

require_once __DIR__ . "/form16Common.php";

eppItemAccess($empCode, EPP_F16_PROC, EPP_F16_SCREEN);
try {
    $y = eppF16Year();
    $out = ['fy' => $y['fy'], 'groups' => eppF16Groups(), 'mailOn' => ($_ENV['EPP_FORM16_MAIL'] ?? '') === '1'];
    if (trim((string)($_GET['type'] ?? '')) !== '') {
        [$type, $groups] = eppF16Scope($_GET);
        $out['rows'] = eppF16Rows($y, $type, $groups);
    }
    apiResponse(true, EPP_F16_SCREEN, $out);
} catch (Throwable $e) {
    error_log("getForm16: " . $e->getMessage());
    apiResponse(false, "Unable to load the Form 16 page.", null, 500);
}
