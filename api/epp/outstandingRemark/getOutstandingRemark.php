<?php
/*
 * Outstanding Remarks: the filters, and the list when asked for.
 * Request:  GET [?load=1&asOn=Y-m-d&cutoff=Y-m-d&manager=<emp code|''>]
 * Response: { site, defaults: {cutoff, asOn}, managers: [{value, label}], ownOnly, manager,
 *             loaded, asOn, cutoff,
 *             rows: [{mgrCode, mgrName, custType, typeName, custCode, custName, city,
 *                     overdue, current, remark}] }
 * ownOnly: the user has customers of their own and sees only those (manager = the user).
 */

require_once __DIR__ . "/outstandingRemarkCommon.php";

eppItemAccess($empCode, EPP_OSR_PROC, EPP_OSR_SCREEN);
$ctx = eppOsrContext();
$site = (string)$ctx['site'];
$defaults = eppOsrDefaults($ctx);

try {
    $ownOnly = eppOsrHasOwn($empCode);
    $managers = eppOsrManagers();
    $manager = $ownOnly ? $empCode : trim((string)($_GET['manager'] ?? ''));
    if ($manager !== '' && !$ownOnly && !in_array($manager, array_column($managers, 'value'), true)) {
        apiResponse(false, "Please select a manager from the list.", null, 400, ['manager' => "Please select a manager from the list."]);
    }

    $out = [
        'site'     => $site,
        'defaults' => $defaults,
        'managers' => $ownOnly ? array_values(array_filter($managers, fn($m) => $m['value'] === $empCode)) : $managers,
        'ownOnly'  => $ownOnly,
        'manager'  => $manager,
        'loaded'   => false,
        'asOn'     => $defaults['asOn'],
        'cutoff'   => $defaults['cutoff'],
        'rows'     => [],
    ];

    if (!empty($_GET['load'])) {
        $asOn = eppOsrDate($_GET['asOn'] ?? '');
        $cutoff = eppOsrDate($_GET['cutoff'] ?? '');
        eppOsrCheckDates($cutoff, $asOn);
        $out['loaded'] = true;
        $out['asOn'] = $asOn;
        $out['cutoff'] = $cutoff;
        $out['rows'] = eppOsrRows($site, $manager, $cutoff, $asOn, $empCode);
    }
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getOutstandingRemark: " . $e->getMessage());
    apiResponse(false, "Unable to load the outstanding. Please try again.", null, 500);
}
