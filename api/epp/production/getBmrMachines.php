<?php
/*
 * BMR Machine: every machine and the choices.
 * Response: { canEdit, site (the chosen company, '' = none), sizes, types, units,
 *             list: [{ id, code, label, typeId, typeName, site, descr, capacity, minQty, unit, assetCode, changedOn, changedBy, changedKey }] }
 */

require_once __DIR__ . "/bmrMachineCommon.php";

try {
    $access = eppBmcAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit' => $access === 'edit',
        'site'    => trim(eppTaskSite()),
        'sizes'   => EPP_BMC_SIZES,
        'types'   => eppBmcTypes(),
        'units'   => eppItemOpts(multiRec("SELECT UNIT AS V, UNIT AS D FROM BCS_UOM WHERE STATUS = 'A' ORDER BY 1")),
        'list'    => eppBmcList(),
    ]);
} catch (Throwable $e) {
    error_log("getBmrMachines: " . $e->getMessage());
    apiResponse(false, "Unable to load the machines.", null, 500);
}
