<?php
/*
 * Shared start-up for the reception board (old myspace/standee.php). The board is a screen
 * without a login, so these APIs are public: GET only, they take no user data, and return only
 * what the board shows now.
 */
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/env.php";
require_once __DIR__ . "/../../config/db.php";
$sql___func___con = db_eportal();
require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Content-Type: application/json');
    apiResponse(false, "Invalid request method.", null, 405);
}
if (!$sql___func___con) {
    header('Content-Type: application/json');
    apiResponse(false, "Database connection failed.", null, 503);
}

// Standee Image Master rows on the board now.
const STANDEE_IMAGE_ACTIVE = "STATUS = 'A' AND SYSDATE BETWEEN EFFEC_FROM AND EFFEC_TO";
