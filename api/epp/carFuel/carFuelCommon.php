<?php
/*
 * EPP > Admin > Transaction > Fuel Log (old car_fuel.php / car_fuel_sv.php, report
 * reports/admin.php fuel_log). Helpers shared by the carFuel/ endpoints.
 *
 * - Access: users whose EPP profiles have the screen (BCS_SUBMENU.PROC car_fuel.php).
 * - Cars are the ePortal car master (EPORTAL.EPT_CAR_INFO), all of them as the old page
 *   (inactive cars such as "Charges" still get entries). Entries: BCS_CAR_FUEL, ID from the
 *   trigger BI_BCS_CAR_FUEL (BCS_CAR_FUEL_SEQ).
 * - Dates go in and out as ISO (YYYY-MM-DD); numbers as text with "." for decimals.
 */

require_once __DIR__ . "/../item/itemCommon.php";

const EPP_CF_PROC = 'car_fuel.php';
const EPP_CF_NUM = "'NLS_NUMERIC_CHARACTERS=''.,'''";

eppItemAccess($empCode, EPP_CF_PROC, 'Fuel Log', null, true);

/** ISO date (YYYY-MM-DD) that exists, or ''. */
function eppCfDate($value): string
{
    $value = trim((string)$value);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return '';
    }
    return $value;
}

/** Rolls back and answers with field errors (400). */
function eppCfFail(string $message, array $errors = [], int $code = 400): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message, null, $code, $errors);
}

/** All cars: [{value, label, fuel, active}]. */
function eppCfCars(): array
{
    return array_map(fn($r) => [
        'value'  => (string)$r['ID'],
        'label'  => trim((string)$r['CAR_TYPE']) . ' - ' . trim((string)$r['CAR_NO']),
        'fuel'   => trim((string)($r['CAR_FUEL'] ?? '')),
        'active' => ($r['STATUS'] ?? '') === 'A',
    ], multiRec("SELECT ID, CAR_TYPE, CAR_NO, CAR_FUEL, STATUS FROM EPORTAL.EPT_CAR_INFO ORDER BY ID") ?: []);
}

/** One car {value, label, fuel, active} or null. */
function eppCfCar(string $id): ?array
{
    if ($id === '' || !ctype_digit($id)) {
        return null;
    }
    foreach (eppCfCars() as $c) {
        if ($c['value'] === $id) {
            return $c;
        }
    }
    return null;
}

/** A car's fuel entries, latest first. */
function eppCfRows(string $car): array
{
    $n = EPP_CF_NUM;
    return array_map(fn($r) => [
        'id'        => (string)$r['ID'],
        'date'      => (string)$r['DT'],
        'quantity'  => (string)($r['QTY'] ?? ''),
        'rate'      => (string)($r['RATE'] ?? ''),
        'amount'    => (string)($r['AMT'] ?? ''),
        'kmReading' => (string)($r['KM'] ?? ''),
    ], multiRec(
        "SELECT ID, TO_CHAR(TRAN_DATE, 'YYYY-MM-DD') AS DT,
                TO_CHAR(QUANTITY, 'FM999999999990.000', {$n}) AS QTY,
                TO_CHAR(RATE, 'FM999999999990.00', {$n}) AS RATE,
                TO_CHAR(ROUND(NVL(QUANTITY, 0) * NVL(RATE, 0), 2), 'FM999999999990.00', {$n}) AS AMT,
                TO_CHAR(KM_READING, 'FM9999999990', {$n}) AS KM
           FROM BCS_CAR_FUEL WHERE CAR_ID = TO_NUMBER(:p_car)
          ORDER BY TRAN_DATE DESC, ID DESC",
        [':p_car' => $car]
    ) ?: []);
}
