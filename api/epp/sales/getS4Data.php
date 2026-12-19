<?php
/*
 * S4 Data: the months and one month's sheet.
 * Request:  GET                              { canEdit, site, finEntity, periods, period (this month, or the year's last), summary }
 *           GET ?period=<YYYYMM>             { period, prev, rows } (see eppS4Rows)
 *           GET ?cust=1&q=&skip=a,b          active customers (EppSearchSelect), not those in skip
 */

require_once __DIR__ . "/s4DataCommon.php";

try {
    $canEdit = eppS4Access($empCode) === 'edit';
    [$site, $fe, $year] = eppS4Context();
    if (isset($_GET['cust'])) {
        $skip = array_filter(array_map('trim', explode(',', (string)($_GET['skip'] ?? ''))));
        apiResponse(true, "OK", eppS4Customers((string)($_GET['q'] ?? ''), $skip));
    }
    $periods = eppS4Periods($year);
    if (isset($_GET['period'])) {
        $p = trim((string)$_GET['period']);
        if (!in_array($p, array_column($periods, 'value'), true)) {
            apiResponse(false, "Please select a month of the EPP year.", null, 400);
        }
        apiResponse(true, "OK", ['period' => $p, 'prev' => eppS4PrevPeriod($p), 'rows' => eppS4Rows($fe, $p)]);
    }
    $today = date('Y-m-d');
    $current = '';
    foreach ($periods as $p) {
        if ($p['from'] <= $today && $today <= $p['to']) {
            $current = $p['value'];
        }
    }
    apiResponse(true, "OK", [
        'canEdit'   => $canEdit,
        'site'      => $site,
        'finEntity' => $fe,
        'periods'   => $periods,
        'period'    => $current !== '' ? $current : (end($periods)['value'] ?? ''),
        'summary'   => eppS4Summary($fe, $periods),
    ]);
} catch (Throwable $e) {
    error_log("getS4Data: " . $e->getMessage());
    apiResponse(false, "Unable to load the S4 data. Please try again.", null, 500);
}
