<?php
/*
 * GET: the year and company lists for the EPP entry popup, the suggested selection
 * (the current choice, else the running year and SDLHO / the first company) and the
 * current choice (null until one is made in this login session).
 */

require_once __DIR__ . "/eppContextCommon.php";

try {
    $years = eppYearOptions();
    $sites = eppSiteOptions($empCode);

    $context = $_SESSION['epp_context'] ?? null;

    $yearValues = array_column($years, 'value');
    $siteValues = array_column($sites, 'value');

    // Suggested values: the current choice when still valid, else the running year and SDLHO.
    $currentYear = array_values(array_filter($years, fn($y) => $y['current']))[0]['value'] ?? ($yearValues[0] ?? '');
    $year = ($context && in_array($context['year'], $yearValues, true)) ? $context['year'] : $currentYear;

    $site = ($context && in_array($context['site'], $siteValues, true))
        ? $context['site']
        : (in_array('SDLHO', $siteValues, true) ? 'SDLHO' : ($siteValues[0] ?? ''));

    apiResponse(true, "", [
        'years'    => array_map(fn($y) => ['value' => $y['value'], 'label' => $y['label']], $years),
        'sites'    => $sites,
        'selected' => ['year' => $year, 'site' => $site],
        'context'  => $context,
        // Old EPP: only users with BCS_USERS.INI_PATH = 'Y' may switch company from the header.
        'canChangeSite' => (bool)multiRec(
            "SELECT 1 FROM BCS_USERS WHERE CODE = :p_emp_code AND NVL(INI_PATH, 'N') = 'Y'",
            [':p_emp_code' => $empCode]
        ),
    ]);
} catch (Throwable $e) {
    apiResponse(false, "Unable to load EPP years and companies.", null, 500, ['exception' => $e->getMessage()]);
}
