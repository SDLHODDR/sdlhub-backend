<?php
/*
 * Fuel Log: a car's fuel entries.
 * Request:  GET [?car=ID] [&setup=1]
 * Response: { today, car: {value, label, fuel, active} | null,
 *             rows: [{ id, date, quantity, rate, amount, kmReading }],
 *             cars: [{ value, label, fuel, active }] (with setup only) }
 */

require_once __DIR__ . "/carFuelCommon.php";

$carId = trim((string)($_GET['car'] ?? ''));

try {
    $car = $carId !== '' ? eppCfCar($carId) : null;
    if ($carId !== '' && !$car) {
        apiResponse(false, "Please select a car.", null, 400, ['car' => "Please select a car."]);
    }
    $out = ['today' => date('Y-m-d'), 'car' => $car, 'rows' => $car ? eppCfRows($car['value']) : []];
    if (!empty($_GET['setup'])) {
        $out['cars'] = eppCfCars();
    }
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getCarFuel: " . $e->getMessage());
    apiResponse(false, "Unable to load the fuel log. Please try again.", null, 500);
}
