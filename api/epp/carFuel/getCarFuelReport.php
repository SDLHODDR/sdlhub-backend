<?php
/*
 * Fuel Log: monthly fuel report of a car (old reports/admin.php fuel_log).
 * Request:  GET ?car=ID
 * Response: { car: {value, label, fuel, active},
 *             months: [{ month: YYYY-MM, startKm, closeKm, totalKm, quantity, avgKm, rates, amount }] }
 * Per month with fuel entries: the fuel bought (quantity, amount, the rates used) and the
 * km run from the car's daily log (EPORTAL.EPT_CAR_LOG: first and last reading of the
 * month). avgKm = km per unit of fuel; '' when the log has no readings for the month.
 */

require_once __DIR__ . "/carFuelCommon.php";

$car = eppCfCar(trim((string)($_GET['car'] ?? '')));
if (!$car) {
    apiResponse(false, "Please select a car.", null, 400, ['car' => "Please select a car."]);
}

try {
    $n = EPP_CF_NUM;
    $rows = multiRec(
        "WITH F AS (
            SELECT TRUNC(TRAN_DATE, 'MM') AS M, SUM(QUANTITY) AS QTY, SUM(QUANTITY * RATE) AS AMT
              FROM BCS_CAR_FUEL WHERE CAR_ID = TO_NUMBER(:p_car) AND TRAN_DATE IS NOT NULL
             GROUP BY TRUNC(TRAN_DATE, 'MM')
         ), R AS (
            SELECT M, LISTAGG(TO_CHAR(RT, 'FM999999999990.00', {$n}), ' & ') WITHIN GROUP (ORDER BY RT) AS RATES
              FROM (SELECT DISTINCT TRUNC(TRAN_DATE, 'MM') AS M, ROUND(RATE, 2) AS RT
                      FROM BCS_CAR_FUEL WHERE CAR_ID = TO_NUMBER(:p_car) AND TRAN_DATE IS NOT NULL AND RATE IS NOT NULL)
             GROUP BY M
         ), L AS (
            SELECT TRUNC(DAY_DATE, 'MM') AS M,
                   MIN(READING) KEEP (DENSE_RANK FIRST ORDER BY DAY_DATE) AS KM1,
                   MAX(READING) KEEP (DENSE_RANK LAST ORDER BY DAY_DATE) AS KM2
              FROM EPORTAL.EPT_CAR_LOG WHERE CAR_ID = TO_NUMBER(:p_car) AND READING IS NOT NULL
             GROUP BY TRUNC(DAY_DATE, 'MM')
         )
         SELECT TO_CHAR(F.M, 'YYYY-MM') AS MNTH,
                TO_CHAR(F.QTY, 'FM999999999990.000', {$n}) AS QTY,
                TO_CHAR(ROUND(F.AMT, 2), 'FM999999999990.00', {$n}) AS AMT,
                R.RATES, L.KM1, L.KM2,
                CASE WHEN L.KM1 IS NOT NULL AND F.QTY > 0
                     THEN TO_CHAR(ROUND((L.KM2 - L.KM1) / F.QTY, 3), 'FM999999999990.000', {$n}) END AS AVG_KM
           FROM F LEFT JOIN R ON R.M = F.M LEFT JOIN L ON L.M = F.M
          ORDER BY F.M DESC",
        [':p_car' => $car['value']]
    ) ?: [];

    $months = array_map(fn($r) => [
        'month'    => (string)$r['MNTH'],
        'startKm'  => (string)($r['KM1'] ?? ''),
        'closeKm'  => (string)($r['KM2'] ?? ''),
        'totalKm'  => ($r['KM1'] ?? '') !== '' ? (string)((int)$r['KM2'] - (int)$r['KM1']) : '',
        'quantity' => (string)($r['QTY'] ?? ''),
        'avgKm'    => (string)($r['AVG_KM'] ?? ''),
        'rates'    => (string)($r['RATES'] ?? ''),
        'amount'   => (string)($r['AMT'] ?? ''),
    ], $rows);

    apiResponse(true, "OK", ['car' => $car, 'months' => $months]);
} catch (Throwable $e) {
    error_log("getCarFuelReport: " . $e->getMessage());
    apiResponse(false, "Unable to load the fuel report. Please try again.", null, 500);
}
