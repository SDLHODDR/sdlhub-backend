<?php
/*
 * Development Portal: one point with its log and documents.
 * Request:  GET ?id=
 * Response: see devQuestionData()
 */

require_once __DIR__ . "/devPortalCommon.php";

try {
    $q = devQuestion($empCode, $_GET['id'] ?? 0);
    apiResponse(true, "Point loaded.", devQuestionData($empCode, $q));
} catch (Throwable $e) {
    error_log("getDevPortalQuestion: " . $e->getMessage());
    apiResponse(false, "Unable to load the point.", null, 500);
}
