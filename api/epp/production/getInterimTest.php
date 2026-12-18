<?php
/*
 * Interim Test: the pickers and one test.
 * Request:  GET                       the pickers (an empty form)
 *           GET ?id=<ID>[&task=1]     with that test (task=1: opened from one of its tasks)
 *           GET ?month=YYYY-MM        the tests of a month
 * Response: { canEdit, site, newDate, minDate, maxDate, orders, stages, units, dests, qcTables, tests, sizes,
 *             test|null, can: "request" | "results" | "", specs, specOpts }  (see eppItLoad)
 */

require_once __DIR__ . "/interimTestCommon.php";

try {
    $id = trim((string)($_GET['id'] ?? ''));
    $fromTask = ($_GET['task'] ?? '') === '1';
    $access = eppItAccess($empCode);

    if (isset($_GET['month'])) {
        $m = trim((string)$_GET['month']);
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Invalid month.", null, 400);
        }
        apiResponse(true, "OK", eppItMonth(eppAdiSite(), $m));
    }

    $site = eppTaskSite();
    $loaded = null;
    if ($id !== '') {
        $loaded = eppItLoad($id, $empCode, $access);
        // From the screen only the chosen company's; a task shows its own.
        if (!$loaded || (!$fromTask && $loaded['test']['site'] !== $site)) {
            apiResponse(false, "This interim test wasn't found for the chosen company.", null, 404);
        }
    }
    [, $fr, $to] = eppAdiYear();
    $pickers = $site !== '';
    $can = $loaded ? $loaded['can'] : ($access === 'edit' && $pickers && !$fromTask ? 'request' : '');
    apiResponse(true, "OK", [
        'canEdit'  => $access === 'edit' && $pickers,
        'site'     => $site,
        'newDate'  => eppAdiNewDate(),
        'minDate'  => $fr,
        'maxDate'  => $to,
        'orders'   => $pickers && $can === 'request' ? eppItOrders($site, $loaded['test']['workOrder'] ?? '') : [],
        'tests'    => $pickers && !$fromTask ? eppItList($site) : [],
        'sizes'    => eppItSizes(),
        'test'     => $loaded['test'] ?? null,
        'can'      => $can,
        'specs'    => $loaded['specs'] ?? [],
        'specOpts' => $loaded['specOpts'] ?? [],
    ] + eppItOptions());
} catch (Throwable $e) {
    error_log("getInterimTest: " . $e->getMessage());
    apiResponse(false, "Unable to load the interim test. Please try again.", null, 500);
}
