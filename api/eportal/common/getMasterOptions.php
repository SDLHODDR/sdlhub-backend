<?php
/*
 * Active rows of one list of the master table EPT_MASTER_DATA, for the dropdown of a form.
 * GET ?category=CONF_ROOM_LOCATION ; response data: [{ value, label }]
 * value: the row's NAME for the lists whose NAME is stored in the records (MASTER_CODE_LISTS),
 * otherwise the row's ID.
 */
require_once __DIR__ . "/moduleHead.php";   // session, CSRF, masterData.php

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$category = trim((string)($_GET['category'] ?? ''));
if ($category === '' || $category === MASTER_CATEGORY) {
    apiResponse(false, "Unknown master.", null, 400);
}

try {
    apiResponse(true, "Options loaded.", isset(MASTER_CODE_LISTS[$category])
        ? masterDataCodeOptions($category)
        : masterDataOptions($category));
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage()], 'getMasterOptions.php');
    apiResponse(false, "Unable to load the options.", null, 500);
}
