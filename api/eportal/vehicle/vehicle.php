<?php
/*
 * Car reading page for drivers (old myspace/vehicle.php). Opened by the drivers' phone app with
 * ?phone=...&uuid=... and without a login: the phone number and the phone's id are the check.
 *
 * POST { phone, uuid }                  -> the driver, the cars allocated today, last readings
 * POST { phone, uuid, car_id, reading } -> saves the reading, then returns the same
 *
 * A driver without a phone id gets the id of the first phone that opens the page (as before).
 * To let a driver use another phone, empty EPT_CAR_DRIVER.USERID for that driver.
 */
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/env.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";

header('Cache-Control: no-store');

const READING_MAX_DIGITS = 7;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
$con = db_eportal();
if (!$con) {
    apiResponse(false, "Unable to connect. Please try again.", null, 503);
}

/** Runs one statement without committing; throws on an error, so it is never taken for "no rows". */
function vehicleQuery($con, string $sql, array $binds)
{
    $stmt = @oci_parse($con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($con)['message'] ?? 'parse failed');
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name]);
    }
    if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        throw new RuntimeException(oci_error($stmt)['message'] ?? 'execute failed');
    }
    return $stmt;
}

function vehicleRows($con, string $sql, array $binds): array
{
    $stmt = vehicleQuery($con, $sql, $binds);
    $rows = [];
    while ($row = oci_fetch_array($stmt, OCI_ASSOC | OCI_RETURN_NULLS)) {
        $rows[] = $row;
    }
    return $rows;
}

/** Active cars allocated to the driver today, each with its last reading (0 when it has none). */
function driverCars($con, $driverId): array
{
    return vehicleRows($con, "
        SELECT C.ID AS CAR_ID, C.CAR_TYPE, C.CAR_NO,
               NVL(L.READING, 0) AS LAST_READING,
               TO_CHAR(L.DAY_DATE, 'DD-Mon-YYYY HH12:MI AM') AS LAST_ON
          FROM (SELECT CAR_ID, MIN(EFFECT_FROM) AS EFFECT_FROM
                  FROM EPT_CAR_DRIVER_ALLOC
                 WHERE DRIVER_ID = :driver_id
                   AND TRUNC(EFFECT_FROM) <= TRUNC(SYSDATE)
                   AND (EFFECT_TO IS NULL OR TRUNC(EFFECT_TO) >= TRUNC(SYSDATE))
                 GROUP BY CAR_ID) A
          JOIN EPT_CAR_INFO C ON C.ID = A.CAR_ID AND C.STATUS = 'A'
          LEFT JOIN (SELECT CAR_ID, MAX(ID) AS ID FROM EPT_CAR_LOG GROUP BY CAR_ID) M ON M.CAR_ID = C.ID
          LEFT JOIN EPT_CAR_LOG L ON L.ID = M.ID
         ORDER BY A.EFFECT_FROM, C.ID", [':driver_id' => $driverId]);
}

$input = readJsonInput();
$text = static fn(string $key): string =>
    is_array($input) && is_scalar($input[$key] ?? null) ? (string)$input[$key] : '';

$phone = substr(preg_replace('/\D/', '', $text('phone')), -10);
$uuid = $text('uuid');
$carId = $text('car_id');
$reading = trim($text('reading'));

$invalidDriver = static fn(string $why) => apiResponse(false, $why, null, 403);

if (strlen($phone) !== 10 || $uuid === '' || strlen($uuid) > 500) {
    $invalidDriver("Please open this page from the driver app.");
}

try {
    $driver = vehicleRows($con, "
        SELECT ID, DRIVER_NAME, USERID
          FROM EPT_CAR_DRIVER
         WHERE MOB_NO = TO_NUMBER(:phone) AND STATUS = 'A'
         ORDER BY ID DESC", [':phone' => $phone])[0] ?? null;

    if (!$driver) {
        $invalidDriver("This mobile number is not registered as a driver.");
    }
    if ((string)$driver['USERID'] === '') {
        $stmt = vehicleQuery($con, "
            UPDATE EPT_CAR_DRIVER SET USERID = :phone_id
             WHERE ID = :driver_id AND USERID IS NULL",
            [':phone_id' => $uuid, ':driver_id' => $driver['ID']]);
        $registered = oci_num_rows($stmt) === 1;
        oci_commit($con);
        if (!$registered) {
            $invalidDriver("This mobile number is registered on another phone.");
        }
    } elseif ($driver['USERID'] !== $uuid) {
        $invalidDriver("This mobile number is registered on another phone.");
    }

    $cars = driverCars($con, $driver['ID']);
    if (!$cars) {
        $invalidDriver("No car is allocated to you today.");
    }

    $message = "Cars loaded.";
    if ($carId !== '') {
        if (!in_array($carId, array_map('strval', array_column($cars, 'CAR_ID')), true)) {
            apiResponse(false, "This car is not allocated to you today.", null, 403);
        }
        if (!preg_match('/^\d{1,' . READING_MAX_DIGITS . '}$/', $reading)) {
            apiResponse(false, "Please enter the current reading in numbers.", null, 422);
        }

        // One save at a time per car, so the comparison below is with the true last reading.
        vehicleRows($con, "SELECT ID FROM EPT_CAR_INFO WHERE ID = :car_id FOR UPDATE", [':car_id' => $carId]);
        $last = (int)(vehicleRows($con, "
            SELECT READING FROM EPT_CAR_LOG
             WHERE ID = (SELECT MAX(ID) FROM EPT_CAR_LOG WHERE CAR_ID = :car_id)",
            [':car_id' => $carId])[0]['READING'] ?? 0);

        // A reading is entered before and after every trip, so the same reading as the last
        // one is normal (the car has not moved since). It may never go down.
        if ((int)$reading < $last) {
            oci_rollback($con);
            apiResponse(false, "Reading cannot be less than the last reading ($last).", null, 422);
        }

        vehicleQuery($con, "
            INSERT INTO EPT_CAR_LOG (DAY_DATE, CAR_ID, DRIVER_ID, READING)
            VALUES (SYSDATE, :car_id, :driver_id, :reading)",
            [':car_id' => $carId, ':driver_id' => $driver['ID'], ':reading' => (int)$reading]);
        if (!oci_commit($con)) {
            throw new RuntimeException(oci_error($con)['message'] ?? 'commit failed');
        }
        $cars = driverCars($con, $driver['ID']);
        $message = "Reading saved.";
    }

    apiResponse(true, $message, [
        'driver' => $driver['DRIVER_NAME'],
        'phone'  => $phone,
        'cars'   => $cars,
    ]);
} catch (Throwable $e) {
    oci_rollback($con);
    logOracleError(["message" => $e->getMessage()], "vehicle/vehicle.php");
    apiResponse(false, "Something went wrong. Please try again.", null, 500);
}
