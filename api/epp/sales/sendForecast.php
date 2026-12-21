<?php
/*
 * Sales Forecast: Send For Authorization (task "sf", described "<series> (<period>)", as the old page).
 * Request:  POST { id }
 * Response: the list and the forecast, as getForecast.php
 */

require_once __DIR__ . "/forecastCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSfAccess($empCode, true);
    $site = eppPoSite();
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $one = eppSfEditable($id, $site);
    $sf = $one['forecast'];
    if ($sf['items'] < 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "Please enter the quantities first.", null, 400);
    }
    $taskId = eppTaskRaise(EPP_SF_TASK, $id, "{$sf['series']} ({$sf['period']})", $empCode);
    if ($taskId === null) {
        oci_rollback($sql___func___con);
        apiResponse(false, "The \"sf\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
    }
    $b = [':p_t' => $taskId, ':p_id' => $id];
    eppTaskExec("UPDATE BCS_SALESFORECAST SET TASK_ID = TO_NUMBER(:p_t), CONFIRMED = 'T' WHERE TRAN_ID = :p_id", $b);
    oci_commit($sql___func___con);
    $one = eppSfLoad($id);
    apiResponse(true, "Sales forecast {$id} sent for authorization.", ['list' => eppSfList($site), 'forecast' => $one['forecast'], 'items' => $one['items']]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("sendForecast: " . $e->getMessage());
    apiResponse(false, "Unable to send for authorization. Please try again.", null, 500);
}
