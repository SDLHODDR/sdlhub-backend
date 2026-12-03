<?php
/*
 * POST {year, site}: sets the EPP year and company for this login session.
 * Both must be in the lists the popup offers (active year; company assigned to the employee).
 * The year is chosen once per login: after that only the company (site) can change, and
 * the choice stays in the session until logout.
 */

require_once __DIR__ . "/eppContextCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Method not allowed", null, 405);
}

try {
    $yearCode = trim((string)($data['year'] ?? ''));
    $siteCode = trim((string)($data['site'] ?? ''));

    $errors = [];
    if ($yearCode === '') $errors['year'] = "Please select a year.";
    if ($siteCode === '') $errors['site'] = "Please select a company.";
    if ($errors) {
        apiResponse(false, reset($errors), null, 422, $errors);
    }

    $current = $_SESSION['epp_context'] ?? null;
    if ($current && $yearCode !== $current['year']) {
        $msg = "The financial year can't be changed after entering EPP. Please log in again to change it.";
        apiResponse(false, $msg, null, 409, ['year' => $msg]);
    }

    $year = array_values(array_filter(eppYearOptions(), fn($y) => $y['value'] === $yearCode))[0] ?? null;
    if (!$year) {
        apiResponse(false, "Please select a valid year.", null, 422, ['year' => "Please select a valid year."]);
    }

    $site = array_values(array_filter(eppSiteOptions($empCode), fn($s) => $s['value'] === $siteCode))[0] ?? null;
    if (!$site) {
        apiResponse(false, "You don't have access to this company.", null, 403, ['site' => "You don't have access to this company."]);
    }

    $_SESSION['epp_context'] = [
        'year'      => $year['value'],
        'yearLabel' => $year['label'],
        'frDate'    => $year['frDate'],
        'toDate'    => $year['toDate'],
        'site'      => $site['value'],
        'siteLabel' => $site['label'],
    ];

    apiResponse(true, "EPP year and company set.", $_SESSION['epp_context']);
} catch (Throwable $e) {
    apiResponse(false, "Unable to set the EPP year and company.", null, 500, ['exception' => $e->getMessage()]);
}
