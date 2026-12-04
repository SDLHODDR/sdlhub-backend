<?php
/*
 * Report Scheduler: the schedules and the form's options.
 * Response: { list: [{id, label, site, status, type}], sites, types, mailTypes, statuses,
 *             sizes: {COLUMN: size}, defaultSite }
 * defaultSite is the EPP site chosen for this login (a new schedule starts with it).
 */

require_once __DIR__ . "/reptSchedulerCommon.php";

try {
    apiResponse(true, "Schedules loaded.", [
        'list'        => eppRsList(),
        'sites'       => eppRsSites(),
        'types'       => eppRsOptions(EPP_RS_TYPES),
        'mailTypes'   => eppRsOptions(EPP_RS_MAIL_TYPES),
        'statuses'    => eppRsOptions(EPP_RS_STATUSES),
        'sizes'       => eppRsSizes(),
        'defaultSite' => (string)($_SESSION['epp_context']['site'] ?? ''),
    ]);
} catch (Throwable $e) {
    error_log("getReptSchedulers: " . $e->getMessage());
    apiResponse(false, "Unable to load the schedules.", null, 500);
}
