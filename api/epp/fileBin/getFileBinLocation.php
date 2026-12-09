<?php
/*
 * File Bin Location: the site's bins without a location, and the locations.
 * Request:  GET
 * Response: { site, bins: [{ bin, count }], locations: [{ value, label }] }
 */

require_once __DIR__ . "/fileBinLocCommon.php";

$site = eppFblSite();

try {
    apiResponse(true, "OK", ['site' => $site, 'bins' => eppFblBins($site), 'locations' => eppFblLocations()]);
} catch (Throwable $e) {
    error_log("getFileBinLocation: " . $e->getMessage());
    apiResponse(false, "Unable to load the bins. Please try again.", null, 500);
}
