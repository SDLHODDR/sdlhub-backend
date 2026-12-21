<?php
/*
 * Sales Forecast: the pickers and one forecast.
 * Request:  GET [?id=<TRAN_ID>][&task=1]   (task=1: opened from its "sf" task, any company)
 * Response: { canEdit, site, list, months, periods, series, sizes, forecast|null, items }
 */

require_once __DIR__ . "/forecastCommon.php";

try {
    $access = eppSfAccess($empCode);
    $fromTask = ($_GET['task'] ?? '') === '1';
    $site = $fromTask ? eppTaskSite() : eppPoSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $one = null;
    if ($id !== '') {
        $one = eppSfLoad($id);
        if (!$one || (!$fromTask && $one['forecast']['site'] !== $site)) {
            apiResponse(false, "Sales forecast {$id} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to Sales Forecast.", null, 403);
    }
    $p = eppSfPeriods();
    apiResponse(true, "OK", [
        'canEdit'  => $access === 'edit' && !$fromTask,
        'site'     => $site,
        'list'     => $fromTask ? [] : eppSfList($site),
        'months'   => $p['months'],
        'periods'  => $p['periods'],
        'series'   => $site !== '' ? eppSfSeries($site) : [],
        'forecast' => $one['forecast'] ?? null,
        'items'    => $one['items'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getForecast: " . $e->getMessage());
    apiResponse(false, "Unable to load the sales forecasts. Please try again.", null, 500);
}
