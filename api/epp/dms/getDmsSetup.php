<?php
/*
 * DMS Setup: the page's data.
 * Request:  GET ?id=<DMS>            -> { list, options: {sites, profiles}, owners, record|null }
 *           GET ?kind=owners&profile= -> owners of the profile [{value, label}]
 */

require_once __DIR__ . "/dmsCommon.php";

eppItemAccess($empCode, EPP_DMS_SETUP_PROC, EPP_DMS_SETUP_SCREEN);
try {
    if (($_GET['kind'] ?? '') === 'owners') {
        apiResponse(true, "Owners", eppDmsOwners(trim((string)($_GET['profile'] ?? ''))));
    }
    $ctx = eppDmsContext();
    $id = trim((string)($_GET['id'] ?? ''));
    $record = null;
    if ($id !== '' && !($record = eppDmsRecord($id))) {
        apiResponse(false, "This DMS was not found.", null, 404);
    }
    apiResponse(true, EPP_DMS_SETUP_SCREEN, [
        'list'    => eppDmsList(),
        'options' => eppDmsSetupOptions($ctx['fin']),
        'owners'  => $record ? eppDmsOwners($record['profile']) : [],
        'record'  => $record,
    ]);
} catch (Throwable $e) {
    error_log("getDmsSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the DMS setup.", null, 500);
}
