<?php
/*
 * Fuel Log: delete a fuel entry (as the old page, the row is removed).
 * Request:  POST { id }
 * Response: { car, rows } of the entry's car.
 */

require_once __DIR__ . "/carFuelCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$id = trim((string)($data['id'] ?? ''));
if ($id === '' || !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}

try {
    $row = multiRec("SELECT TO_CHAR(CAR_ID) AS CAR FROM BCS_CAR_FUEL WHERE ID = TO_NUMBER(:p_id) FOR UPDATE", [':p_id' => $id]);
    if (empty($row)) {
        eppCfFail("This entry is no longer there. Please reload.", [], 404);
    }
    $b = [':p_id' => $id];
    eppItemExec("DELETE FROM BCS_CAR_FUEL WHERE ID = TO_NUMBER(:p_id)", $b);
    oci_commit($sql___func___con);

    $car = eppCfCar((string)$row[0]['CAR']);
    apiResponse(true, "Fuel entry deleted.", ['car' => $car, 'rows' => $car ? eppCfRows($car['value']) : []]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("deleteCarFuel: " . $e->getMessage());
    apiResponse(false, "Unable to delete the fuel entry. Nothing was changed.", null, 500);
}
