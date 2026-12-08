<?php
/*
 * Fuel Log: add or change a fuel entry.
 * Request:  POST { id ('' = new), car, date, quantity, rate, kmReading }
 * Response: { car, rows, saved: id }; field errors in errors.
 * All required: date (not in the future), quantity > 0 (up to 3 decimals), rate > 0
 * (up to 2 decimals), km reading a whole number (0 allowed, as the old entries).
 */

require_once __DIR__ . "/carFuelCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$id = trim((string)($data['id'] ?? ''));
if ($id !== '' && !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}
$carId = trim((string)($data['car'] ?? ''));
$date = eppCfDate($data['date'] ?? '');
$qty = trim((string)($data['quantity'] ?? ''));
$rate = trim((string)($data['rate'] ?? ''));
$km = trim((string)($data['kmReading'] ?? ''));

$errors = [];
$car = eppCfCar($carId);
if (!$car) {
    $errors['car'] = "Please select the car.";
}
if ($date === '') {
    $errors['date'] = "Please select the date.";
} elseif ($date > date('Y-m-d')) {
    $errors['date'] = "The date can't be in the future.";
}
if ($qty === '') {
    $errors['quantity'] = "Please enter the quantity.";
} elseif (!preg_match('/^\d{1,12}(\.\d{1,3})?$/', $qty) || (float)$qty <= 0) {
    $errors['quantity'] = "Quantity must be more than 0, with up to 3 decimals.";
}
if ($rate === '') {
    $errors['rate'] = "Please enter the rate.";
} elseif (!preg_match('/^\d{1,12}(\.\d{1,2})?$/', $rate) || (float)$rate <= 0) {
    $errors['rate'] = "Rate must be more than 0, with up to 2 decimals.";
}
if ($km === '') {
    $errors['kmReading'] = "Please enter the km reading.";
} elseif (!preg_match('/^\d{1,10}$/', $km)) {
    $errors['kmReading'] = "Km reading must be a whole number.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

$by = mb_substr(mb_strtoupper($empCode), 0, 10);
$n = EPP_CF_NUM;
try {
    $b = [
        ':p_car' => $car['value'],
        ':p_dt'  => $date,
        ':p_qty' => $qty,
        ':p_rate' => $rate,
        ':p_km'  => $km,
        ':p_by'  => $by,
    ];
    $vals = "TO_NUMBER(:p_car), TO_DATE(:p_dt, 'YYYY-MM-DD'), TO_NUMBER(:p_qty, '999999999999.999', {$n}),
             TO_NUMBER(:p_rate, '999999999999.99', {$n}), TO_NUMBER(:p_km)";

    if ($id !== '') {
        $lock = multiRec("SELECT ID FROM BCS_CAR_FUEL WHERE ID = TO_NUMBER(:p_id) FOR UPDATE", [':p_id' => $id]);
        if (empty($lock)) {
            eppCfFail("This entry is no longer there. Please reload.", [], 404);
        }
        $b[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_CAR_FUEL
                SET CAR_ID = TO_NUMBER(:p_car), TRAN_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'),
                    QUANTITY = TO_NUMBER(:p_qty, '999999999999.999', {$n}),
                    RATE = TO_NUMBER(:p_rate, '999999999999.99', {$n}),
                    KM_READING = TO_NUMBER(:p_km), CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
        $saved = $id;
    } else {
        $b[':p_new'] = '';
        $stmt = oci_parse(
            $sql___func___con,
            "INSERT INTO BCS_CAR_FUEL (CAR_ID, TRAN_DATE, QUANTITY, RATE, KM_READING, CHG_ON, CHG_BY)
             VALUES ({$vals}, SYSDATE, :p_by)
             RETURNING ID INTO :p_new"
        );
        foreach ($b as $k => $v) {
            oci_bind_by_name($stmt, $k, $b[$k], $k === ':p_new' ? 20 : -1);
        }
        if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
            $err = oci_error($stmt)['message'] ?? 'insert failed';
            oci_free_statement($stmt);
            throw new RuntimeException($err);
        }
        oci_free_statement($stmt);
        $saved = (string)$b[':p_new'];
    }
    oci_commit($sql___func___con);

    apiResponse(true, $id !== '' ? "Fuel entry updated." : "Fuel entry saved.", [
        'car'   => $car,
        'rows'  => eppCfRows($car['value']),
        'saved' => $saved,
    ]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveCarFuel: " . $e->getMessage());
    apiResponse(false, "Unable to save the fuel entry. Nothing was changed.", null, 500);
}
