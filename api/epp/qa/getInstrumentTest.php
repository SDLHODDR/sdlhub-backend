<?php
/*
 * Calibration / Maintenance Test: the picker and one test.
 * Request:  GET ?type=C|M                     { canEdit, site, list, instruments, sizes, fromDate, toDate, today }
 *           GET ?type=&id=<test ID>           { test } (see eppItsLoad)
 *           GET ?type=&instrument=<ID>        { instrument } for a new test (see eppItsInstrument)
 */

require_once __DIR__ . "/instrumentTestCommon.php";

try {
    $t = eppItsType($_GET['type'] ?? '');
    $canEdit = eppItsAccess($t, $empCode) === 'edit';
    $site = eppItsSite();
    if (isset($_GET['id'])) {
        $test = eppItsLoad($t, $site, trim((string)$_GET['id']));
        if (!$test) {
            apiResponse(false, "This {$t['word']} test isn't a test of {$site}.", null, 404);
        }
        apiResponse(true, "OK", ['test' => $test]);
    }
    if (isset($_GET['instrument'])) {
        $ins = eppItsInstrument($t, $site, trim((string)$_GET['instrument']));
        if (!$ins) {
            apiResponse(false, "This instrument isn't an instrument of {$site} with {$t['word']} parameters.", null, 404);
        }
        apiResponse(true, "OK", ['instrument' => $ins]);
    }
    [, $fr, $to] = eppAdiYear();
    apiResponse(true, "OK", [
        'canEdit'     => $canEdit,
        'site'        => $site,
        'list'        => eppItsList($t, $site),
        'instruments' => $canEdit ? eppItsInstruments($t, $site) : [],
        'sizes'       => eppItsSizes($t),
        'fromDate'    => substr($fr, 0, 10),
        'toDate'      => substr($to, 0, 10),
        'today'       => date('Y-m-d'),
    ]);
} catch (Throwable $e) {
    error_log("getInstrumentTest: " . $e->getMessage());
    apiResponse(false, "Unable to load the instrument tests. Please try again.", null, 500);
}
