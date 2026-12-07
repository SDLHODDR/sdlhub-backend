<?php
/*
 * Supplier page start-up: the suppliers for the picker, the select lists and what the user
 * may do (canEdit: has the Supplier screen; otherwise view only, as an authorizer).
 * Response: { canEdit, suppliers: [{code, label, status}], options, sizes }
 */

require_once __DIR__ . "/supplierCommon.php";

try {
    $mode = eppSuppAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit'   => $mode === 'edit',
        'suppliers' => eppSuppList(),
        'options'   => eppSuppOptions(),
        'sizes'     => eppVndTextSizes(EPP_SUPP_TABLES),
    ]);
} catch (Throwable $e) {
    error_log("getSupplierSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the supplier page. Please try again.", null, 500);
}
