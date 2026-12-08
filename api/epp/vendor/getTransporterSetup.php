<?php
/*
 * Transporter page start-up: the transporters for the picker, the select lists (Site: the
 * user's sites) and what the user may do (canEdit: has the Transporter screen).
 * Response: { canEdit, transporters: [{code, label, status}], options, sizes }
 */

require_once __DIR__ . "/transporterCommon.php";

try {
    $mode = eppTranAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit'      => $mode === 'edit',
        'transporters' => eppTranList(),
        'options'      => eppTranOptions($empCode),
        'sizes'        => eppVndTextSizes(EPP_TRAN_TABLES),
    ]);
} catch (Throwable $e) {
    error_log("getTransporterSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the transporter page. Please try again.", null, 500);
}
