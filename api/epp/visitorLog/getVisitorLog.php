<?php
/*
 * Visitor Log: the visits of a date at the EPP site.
 * Request:  GET ?date=YYYY-MM-DD (default today) [&setup=1]
 * Response: { site, today, date, rows: [{ id, date, inTime, outTime, totalTime, visitorName,
 *             compName, contactNo, meetTo, meetName, purpose }], dates: [YYYY-MM-DD],
 *             meetOptions: [{ value, label }] (with setup only) }
 */

require_once __DIR__ . "/visitorLogCommon.php";

[$site, $fr, $to] = eppVlContext();
$today = date('Y-m-d');
$date = isset($_GET['date']) && $_GET['date'] !== '' ? eppVlDate($_GET['date']) : $today;
if ($date === '') {
    apiResponse(false, "Please select a valid date.", null, 400, ['date' => "Please select a valid date."]);
}

try {
    $out = ['site' => $site, 'today' => $today] + eppVlData($site, $fr, $to, $date);
    if (!empty($_GET['setup'])) {
        $out['meetOptions'] = eppVlMeetOptions();
    }
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getVisitorLog: " . $e->getMessage());
    apiResponse(false, "Unable to load the visitor log. Please try again.", null, 500);
}
