<?php
/*
 * Bluedart Remittance: the uploaded remittances and the rows to re-upload.
 * Response: { canEdit, rows: [...], reupload: [...] }
 */

require_once __DIR__ . "/bluedartCommon.php";

try {
    eppBdrAccess($empCode);
    $out = ['canEdit' => true, 'rows' => eppBdrRows(), 'reupload' => eppBdrRows(true)];
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getBluedartRemit: " . $e->getMessage());
    apiResponse(false, "Unable to load the Bluedart remittances. Please try again.", null, 500);
}
