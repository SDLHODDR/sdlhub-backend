<?php
/*
 * Opens an insurance file: a document of Insurance Docs (?id=<BCS_INSURANCE id>), or an
 * employee's letter of the current year (?letter=<emp code>). Paths come from the database or
 * are built here, never from the request.
 */

require_once __DIR__ . "/insuranceCommon.php";

try {
    $id = trim((string)($_GET['id'] ?? ''));
    $emp = trim((string)($_GET['letter'] ?? ''));
    if ($id !== '') {
        eppItemAccess($empCode, EPP_INSD_PROC, EPP_INSD_SCREEN);
        $row = ctype_digit($id) ? multiRec("SELECT DOC_PATH FROM BCS_INSURANCE WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $id]) : [];
        $path = trim((string)($row[0]['DOC_PATH'] ?? ''));
        if ($path === '') {
            apiResponse(false, "Document not found.", null, 404);
        }
        eppUploadSend($path, eppInsFileName($path));
    }
    eppItemAccess($empCode, EPP_INS_PROC, EPP_INS_SCREEN);
    if (!preg_match('/^[A-Za-z0-9]{1,10}$/', $emp)) {
        apiResponse(false, "Letter not found.", null, 404);
    }
    $path = eppInsLetterPath(eppInsFy(), $emp);
    if ($path === '') {
        apiResponse(false, "This letter isn't generated yet.", null, 404);
    }
    eppUploadSend($path, basename($path));
} catch (Throwable $e) {
    error_log("viewInsuranceFile: " . $e->getMessage());
    apiResponse(false, "Unable to open the file.", null, 500);
}
