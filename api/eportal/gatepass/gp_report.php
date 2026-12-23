<?php
/*
 * Outdoor Duty Report (Reports > Outdoor Duty Report).
 * Request:  POST { from?, to?, empCode?, status?, outType? }  -> { filters, rows[], employees[], outTypes[], statuses[] }
 *           POST { id }                                        -> details of one request with its task history
 * Whose requests: gp_report_scope.php.
 */

require_once __DIR__ . "/gp_report_common.php";

try {
    gpReportRequireAccess((string)$empCode);

    $id = trim((string)($data['id'] ?? ''));
    if ($id !== '') {
        if (!ctype_digit($id)) {
            apiResponse(false, "Invalid request.", null, 400);
        }
        apiResponse(true, "Outdoor duty fetched.", gpReportDetail($id, (string)$empCode));
    }

    $f = gpReportFilters($data);
    $today = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $rows = array_map(fn($r) => gpReportRowOut($r, $today), gpReportRows((string)$empCode, $f));

    global $statusMap;
    apiResponse(true, "Report loaded.", [
        'filters'   => $f,
        'rows'      => $rows,
        // Names only: the employee code is the login ID.
        'employees' => array_map(fn($e) => [
            'value' => $e['EMP_CODE'],
            'label' => ($e['EMP_CODE'] === (string)$empCode ? 'Me - ' : '') . ucwords(strtolower(trim(html_entity_decode((string)$e['EMP_NAME'], ENT_QUOTES)))),
        ], gpReportEmployees((string)$empCode)),
        'outTypes'  => array_map(fn($r) => ['value' => $r['NAME'], 'label' => $r['DISPLAY_VALUE']],
            masterDataRows(MASTER_OUTDOOR_DUTY_TYPE, true)),
        'statuses'  => array_map(fn($k) => ['value' => $k, 'label' => $statusMap[$k]], array_keys($statusMap)),
    ]);
} catch (Throwable $e) {
    error_log("gp_report: " . $e->getMessage());
    apiResponse(false, "Unable to load the outdoor duty report.", null, 500);
}
