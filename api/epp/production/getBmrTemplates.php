<?php
/*
 * BMR Template: every template and the choices.
 * Response: { canEdit, site (the chosen company, '' = none), maxDescr, processes, layouts,
 *             list: [{ id, code, processId, processName, descr, site, layout, layoutName, canPrint, changedOn, changedBy, changedKey }] }
 */

require_once __DIR__ . "/bmrTemplateCommon.php";

try {
    $access = eppBtpAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit'   => $access === 'edit',
        'site'      => trim(eppTaskSite()),
        'maxDescr'  => EPP_BTP_MAX,
        'processes' => eppBtpProcesses(),
        'layouts'   => eppBtpLayouts(),
        'list'      => eppBtpList(),
    ]);
} catch (Throwable $e) {
    error_log("getBmrTemplates: " . $e->getMessage());
    apiResponse(false, "Unable to load the BMR templates.", null, 500);
}
