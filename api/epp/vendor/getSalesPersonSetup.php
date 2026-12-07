<?php
/*
 * Sales Person page start-up: the sales persons for the picker, the select lists (Site: your
 * sites) and what the user may do (canEdit: has the Sales Person screen).
 * Response: { canEdit, salesPersons: [{code, label, status}], options, sizes }
 */

require_once __DIR__ . "/salesPersonCommon.php";

try {
    $mode = eppSpAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit' => $mode === 'edit',
        'salesPersons' => eppSpList(),
        'options' => eppSpOptions($empCode),
        'sizes'   => eppVndTextSizes(EPP_SP_TABLES),
    ]);
} catch (Throwable $e) {
    error_log("getSalesPersonSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the sales person page. Please try again.", null, 500);
}
