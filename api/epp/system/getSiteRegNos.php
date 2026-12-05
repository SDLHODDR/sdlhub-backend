<?php
/*
 * Site Reg No.: every registration, and the sites, companies and reference codes to pick.
 * Response: { rows: [...], sites: [{value, label, finEntity, active}], companies: [{value, label}],
 *             refCodes: [{value, label}], sizes: {REF_CODE, REG_NO, USAGE_DESC} }
 */

require_once __DIR__ . "/siteRegNoCommon.php";

try {
    eppSrnAccess($empCode);
    apiResponse(true, "Registrations loaded.", eppSrnPageData());
} catch (Throwable $e) {
    error_log("getSiteRegNos: " . $e->getMessage());
    apiResponse(false, "Unable to load the registrations.", null, 500);
}
