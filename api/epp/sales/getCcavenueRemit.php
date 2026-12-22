<?php
/*
 * CCAvenue Remittance: the uploaded remittances and the rows to re-upload.
 * Response: { canEdit, rows: [...], reupload: [...] }
 */

require_once __DIR__ . "/ccavenueCommon.php";

try {
    eppCcvAccess($empCode);
    $out = ['canEdit' => true, 'rows' => eppCcvRows(), 'reupload' => eppCcvRows(true)];
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getCCAvenueRemit: " . $e->getMessage());
    apiResponse(false, "Unable to load the CCAvenue remittances. Please try again.", null, 500);
}
