<?php
/*
 * A holiday group's holidays of a year (old holiday_cal_details.php).
 * Request: GET ?group=&year=
 * Response: { group, year, holidays: [{id, date (YYYY-MM-DD), type (W/H/O), descr, editable}] }
 */

require_once __DIR__ . "/holidayCommon.php";

try {
    eppHolAccess($empCode);
    $group = eppHolGroup(mb_strtoupper(trim((string)($_GET['group'] ?? ''))));
    $year = (int)($_GET['year'] ?? 0);
    if ($year < 1990 || $year > 2200) {
        apiResponse(false, "Invalid year.", null, 400);
    }
    apiResponse(true, "OK", eppHolYear($group, $year));
} catch (Throwable $e) {
    error_log("getHolidays: " . $e->getMessage());
    apiResponse(false, "Unable to load the holidays. Please try again.", null, 500);
}
