<?php
/*
 * Address Book: opens a contact's photo.
 * Request: GET ?id=   (the path comes from the database, never from the request)
 */

require_once __DIR__ . "/addBookCommon.php";

eppItemAccess($empCode, EPP_ADB_PROC, EPP_ADB_SCREEN);
try {
    $id = trim((string)($_GET['id'] ?? ''));
    if (!ctype_digit($id)) {
        apiResponse(false, "Contact not found.", null, 404);
    }
    $row = multiRec(
        "SELECT PHOTO FROM BCS_ADD_BOOK WHERE ID = :p_id AND FIN_ENTITY = :p_fin",
        [':p_id' => $id, ':p_fin' => eppAdbFinEntity()]
    );
    if (!$row) {
        apiResponse(false, "Contact not found.", null, 404);
    }
    eppUploadSend(eppAdbStr($row[0]['PHOTO']), "contact_{$id}");
} catch (Throwable $e) {
    error_log("viewAddBookPhoto: " . $e->getMessage());
    apiResponse(false, "Unable to open the photo.", null, 500);
}
