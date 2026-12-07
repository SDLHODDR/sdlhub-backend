<?php
/*
 * Field Upload (old attendance.php).
 * Request:  GET                        -> { months, current (last month), divisions }
 *           GET ?prd=202611&divsn=13   -> { prd, divsn, count, employees: [{emp, name, rows}] }  (EPP copy only)
 */

require_once __DIR__ . "/fieldUploadCommon.php";

eppAttAccess($empCode, 'fieldupload');

try {
    if (!isset($_GET['prd'])) {
        [$months] = eppDaMonths();
        $last = date('Ym', strtotime('first day of last month'));
        $codes = array_column($months, 'value');
        apiResponse(true, "OK", [
            'months'    => $months,
            'current'   => in_array($last, $codes, true) ? $last : ($codes[0] ?? ''),
            'divisions' => eppFuDivisions(),
        ]);
    }
    [$prd, $divsn, $fr, $to] = eppFuFilters($_GET);
    $emps = eppFuRows($divsn, $fr, $to);
    apiResponse(true, "OK", [
        'prd' => $prd, 'divsn' => $divsn,
        'count' => array_sum(array_map(fn($e) => count($e['rows']), $emps)),
        'employees' => $emps,
    ]);
} catch (Throwable $e) {
    error_log("getFieldUpload: " . $e->getMessage());
    apiResponse(false, "Unable to load the field attendance. Please try again.", null, 500);
}
