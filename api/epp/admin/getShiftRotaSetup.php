<?php
/*
 * Emp. Shifts Rota start-up.
 * Response: { canEdit, groups: [{value, label}], shifts: [{value, label, time}], maxDays }
 */

require_once __DIR__ . "/shiftRotaCommon.php";

try {
    $mode = eppRotaAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit' => $mode === 'edit',
        'groups'  => eppRotaGroups(),
        'shifts'  => eppRotaShifts(),
        'maxDays' => EPP_ROTA_MAX_DAYS,
    ]);
} catch (Throwable $e) {
    error_log("getShiftRotaSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}
