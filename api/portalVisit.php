<?php
/*
 * POST { portal: "eportal" | "epp" | "sfm" | "hrms" }
 * Called by the frontend when the user opens a portal in SDL Hub (after login, and on every
 * switch with the portal switcher). Writes one 'S' row to SDLUSERS.SDL_USER_LOGIN_LOG with
 * that portal's APP_ID, so Reports > User Login Report can show the time spent in each
 * portal: a portal's time runs from its 'S' row to the next 'S' row or the logout ('O' / 'T').
 *
 * Written only when the portal changes ($_SESSION['portal_current']; a new login clears it):
 * page reloads and moves inside one portal write nothing.
 * Never blocks the page: a failed insert is only written to the error log.
 */
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/validateCsrf.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/logger.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => false, 'message' => 'Invalid request method.']);
    exit;
}
if (empty($_SESSION['emp_code'])) {
    http_response_code(401);
    echo json_encode(['status' => false, 'message' => 'Session expired.']);
    exit;
}

// SDLUSERS.SDL_APPS: 1 EPP, 2 SFM, 3 HRMS, 4 Employee Portal
const PORTAL_APP_IDS = ['eportal' => '4', 'epp' => '1', 'sfm' => '2', 'hrms' => '3'];

$input = json_decode(file_get_contents('php://input'), true);
$portal = is_array($input) && is_string($input['portal'] ?? null) ? strtolower(trim($input['portal'])) : '';
if (!isset(PORTAL_APP_IDS[$portal])) {
    http_response_code(400);
    echo json_encode(['status' => false, 'message' => 'Unknown portal.']);
    exit;
}

$empCode = (string)$_SESSION['emp_code'];
$recorded = false;
if (($_SESSION['portal_current'] ?? '') !== $portal) {
    $_SESSION['portal_current'] = $portal;
    session_write_close(); // the insert below needs no session lock
    recordUserAuthLog(db_login(), $empCode, 'S', PORTAL_APP_IDS[$portal]);
    $recorded = true;
} else {
    session_write_close();
}

echo json_encode(['status' => true, 'recorded' => $recorded]);
