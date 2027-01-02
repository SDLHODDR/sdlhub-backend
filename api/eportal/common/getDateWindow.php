<?php
/*
 * The dates the logged-in employee may apply Outdoor Duty or Leave for (common/dateWindow.php).
 * GET ?module=OD | LEAVE -> { from, to, today, backDays, extra: [[from, to], ...] } (YYYY-MM-DD)
 */

require_once __DIR__ . "/moduleHead.php";   // session, CSRF, functions.php
require_once __DIR__ . "/dateWindow.php";

try {
    $module = strtoupper(trim((string)($_GET['module'] ?? $data['module'] ?? '')));
    if (!isset(EPT_DATE_WINDOW_MODULES[$module])) {
        apiResponse(false, "Invalid request.", null, 400);
    }
    $window = eptDateWindow($module);
    apiResponse(true, eptDateWindowMessage($window), $window);
} catch (Throwable $e) {
    error_log("getDateWindow: " . $e->getMessage());
    apiResponse(false, "Unable to load the allowed dates.", null, 500);
}
