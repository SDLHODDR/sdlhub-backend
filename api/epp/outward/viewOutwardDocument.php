<?php
/*
 * Outward: opens a document of an active outward of the EPP site.
 * Request: GET ?id=<document id>
 * Files uploaded here are under EPP_OUT_DOC_DIR; old EPP uploads open only when
 * EPP_OLD_ROOT in .env points to the old EPP folder on this server.
 */

require_once __DIR__ . "/outwardCommon.php";

try {
    [$site] = eppOutContext();
    eppOutSendDocument((int)($_GET['id'] ?? 0), $site, "AND O.STATUS = 'A'");
} catch (Throwable $e) {
    error_log("viewOutwardDocument: " . $e->getMessage());
    apiResponse(false, "Unable to open the document.", null, 500);
}
