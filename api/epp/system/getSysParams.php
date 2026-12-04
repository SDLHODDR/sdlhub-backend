<?php
/*
 * System Params: every parameter, with the sites and sizes the form needs.
 * Response: { rows: [{rid, key, description, value, site, status}], sites: [{value, label}],
 *             statuses: [{value, label}], sizes: {key, description, value} }
 */

require_once __DIR__ . "/sysParamsCommon.php";

try {
    apiResponse(true, "Parameters loaded.", eppSysParamPageData());
} catch (Throwable $e) {
    error_log("getSysParams: " . $e->getMessage());
    apiResponse(false, "Unable to load the parameters.", null, 500);
}
