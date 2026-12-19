<?php
/*
 * Instrument: the picker and one instrument.
 * Request:  GET            { canEdit, site, list, sizes }
 *           GET ?id=<ID>   { instrument } (see eppInsLoad)
 */

require_once __DIR__ . "/instrumentCommon.php";

try {
    $canEdit = eppInsAccess($empCode) === 'edit';
    $site = eppInsSite();
    if (isset($_GET['id'])) {
        $ins = eppInsLoad($site, trim((string)$_GET['id']));
        if (!$ins) {
            apiResponse(false, "This instrument isn't an instrument of {$site}.", null, 404);
        }
        apiResponse(true, "OK", ['instrument' => $ins]);
    }
    apiResponse(true, "OK", ['canEdit' => $canEdit, 'site' => $site, 'list' => eppInsList($site), 'sizes' => eppInsSizes()]);
} catch (Throwable $e) {
    error_log("getInstrument: " . $e->getMessage());
    apiResponse(false, "Unable to load the instruments. Please try again.", null, 500);
}
