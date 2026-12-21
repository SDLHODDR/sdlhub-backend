<?php
/*
 * Reports > Vehicle Log Summary (read only): km run by each car in a date range, from the
 * drivers' readings (EPT_CAR_LOG, entered on the drivers' phone page vehicle.html), with
 * checks on the readings.
 *
 * GET ?options=1                             -> { cars: [{value, label, active}], jumpKmPerDay }
 * GET ?from=YYYY-MM-DD&to=YYYY-MM-DD[&car=ID][&jump=KM]
 *                                            -> { from, to, jumpKmPerDay, cars: [...], readings: [...] }
 * GET ... &export=1                          -> Excel: sheet "Summary" + sheet "Readings"
 *
 * Km of a reading = reading - the car's previous reading (also one from before the range,
 * so the km between the last reading before "from" and the first one in the range count).
 * Checks (left out of the km run, so one wrong entry cannot add thousands of km):
 *   lower - lower than the previous reading,
 *   jump  - more than jumpKmPerDay km per day since the previous reading (a same-day
 *           entry counts as one day), e.g. a mistyped extra digit.
 * Equal readings are normal: a reading is entered before and after every trip.
 *
 * Access: users whose profile has the menu item eportal/vehicle-log-summary.
 * Fuel bought is in EPP (Fuel Log report); this report has the car log only.
 */
require_once __DIR__ . "/../masters/mastersCommon.php"; // session, DB, $empCode, menu access check

const VLS_ROUTE = 'eportal/vehicle-log-summary';
const VLS_JUMP_DEFAULT = 500;   // km per day
const VLS_JUMP_MIN = 50;
const VLS_JUMP_MAX = 5000;
const VLS_MAX_DAYS = 366;       // longest range in one request

mastersRequireMenu(VLS_ROUTE, $empCode);

/** "&amp;" etc. back to text (multiRec HTML-escapes values). */
function vlsText($v): string
{
    return trim(html_entity_decode(strip_tags((string)$v), ENT_QUOTES, 'UTF-8'));
}

/** Rows of a query. Throws when it fails (multiRec() would return an empty list, shown as "no readings"). */
function vlsRows(string $sql, array $binds = []): array
{
    global $sql___func___con;

    $stmt = $sql___func___con ? oci_parse($sql___func___con, $sql) : false;
    if (!$stmt) {
        throw new RuntimeException("Unable to prepare the vehicle log query.");
    }
    oci_set_prefetch($stmt, 1000);
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name]);
    }
    if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        throw new RuntimeException(oci_error($stmt)['message'] ?? "The vehicle log query failed.");
    }
    $rows = [];
    while ($row = oci_fetch_array($stmt, OCI_ASSOC | OCI_RETURN_NULLS)) {
        $rows[] = $row;
    }
    oci_free_statement($stmt);
    return $rows;
}

/** The cars offered: active ones and any car that has readings. */
function vlsCars(): array
{
    $cars = [];
    foreach (vlsRows("
        SELECT C.ID, C.CAR_NO, C.CAR_TYPE, C.CAR_FUEL, C.STATUS
          FROM EPT_CAR_INFO C
         WHERE C.STATUS = 'A' OR EXISTS (SELECT 1 FROM EPT_CAR_LOG L WHERE L.CAR_ID = C.ID)
         ORDER BY CASE WHEN C.STATUS = 'A' THEN 0 ELSE 1 END, C.CAR_NO") as $c) {
        $no = vlsText($c['CAR_NO']);
        $type = vlsText($c['CAR_TYPE']);
        $active = $c['STATUS'] === 'A';
        $cars[(int)$c['ID']] = [
            'value'  => (string)(int)$c['ID'],
            'label'  => trim($no . ($type !== '' ? " - $type" : '')) . ($active ? '' : ' (inactive)'),
            'carNo'  => $no,
            'carType'=> $type,
            'fuel'   => vlsText($c['CAR_FUEL']),
            'active' => $active,
        ];
    }
    return $cars;
}

/** YYYY-MM-DD that is a real date, or null. */
function vlsDate(string $v): ?DateTimeImmutable
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $d : null;
}

try {
    if (!empty($_GET['options'])) {
        header('Content-Type: application/json');
        apiResponse(true, "OK", [
            'cars'         => array_values(vlsCars()),
            'jumpKmPerDay' => VLS_JUMP_DEFAULT,
        ]);
    }

    /* ---------------- filters ---------------- */
    $errors = [];
    $from = vlsDate(trim((string)($_GET['from'] ?? '')));
    $to = vlsDate(trim((string)($_GET['to'] ?? '')));
    if (!$from) $errors['from'] = "Please select the From Date.";
    if (!$to) $errors['to'] = "Please select the To Date.";
    if ($from && $to && $from > $to) $errors['to'] = "To Date cannot be before From Date.";
    if ($from && $to && $from <= $to && $from->diff($to)->days + 1 > VLS_MAX_DAYS) {
        $errors['to'] = "Please choose at most " . VLS_MAX_DAYS . " days.";
    }

    $cars = vlsCars();
    $carParam = trim((string)($_GET['car'] ?? ''));
    $carId = null;
    if ($carParam !== '' && strtoupper($carParam) !== 'ALL') {
        if (!ctype_digit($carParam) || !isset($cars[(int)$carParam])) {
            $errors['car'] = "Please select a valid car.";
        } else {
            $carId = (int)$carParam;
        }
    }

    $jumpParam = trim((string)($_GET['jump'] ?? ''));
    $jump = VLS_JUMP_DEFAULT;
    if ($jumpParam !== '') {
        if (!ctype_digit($jumpParam) || (int)$jumpParam < VLS_JUMP_MIN || (int)$jumpParam > VLS_JUMP_MAX) {
            $errors['jump'] = "Enter a number from " . VLS_JUMP_MIN . " to " . VLS_JUMP_MAX . ".";
        } else {
            $jump = (int)$jumpParam;
        }
    }

    if ($errors) {
        header('Content-Type: application/json');
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---------------- readings ---------------- */
    // The previous reading is looked up over the car's whole log (also before "from").
    $binds = [':p_from' => $from->format('Y-m-d'), ':p_to' => $to->format('Y-m-d')];
    $carSql = '';
    if ($carId !== null) {
        $carSql = 'AND L.CAR_ID = :p_car';
        $binds[':p_car'] = (string)$carId;
    }
    $rows = vlsRows("
        SELECT X.ID, X.CAR_ID, X.DRIVER_ID, X.DRIVER_NAME, X.READING, X.PREV_READING,
               TO_CHAR(X.DAY_DATE, 'YYYY-MM-DD') AS YMD,
               TO_CHAR(X.DAY_DATE, 'DD-Mon-YYYY') AS DAY_TEXT,
               TO_CHAR(X.DAY_DATE, 'HH:MI AM') AS TIME_TEXT,
               TO_CHAR(X.PREV_DATE, 'DD-Mon-YYYY HH:MI AM') AS PREV_TEXT,
               X.DAY_DATE - X.PREV_DATE AS PREV_DAYS
          FROM (SELECT L.ID, L.CAR_ID, L.DRIVER_ID, D.DRIVER_NAME, L.READING, L.DAY_DATE,
                       LAG(L.READING) OVER (PARTITION BY L.CAR_ID ORDER BY L.DAY_DATE, L.ID) AS PREV_READING,
                       LAG(L.DAY_DATE) OVER (PARTITION BY L.CAR_ID ORDER BY L.DAY_DATE, L.ID) AS PREV_DATE
                  FROM EPT_CAR_LOG L
                  LEFT JOIN EPT_CAR_DRIVER D ON D.ID = L.DRIVER_ID
                 WHERE L.READING IS NOT NULL
                   AND L.DAY_DATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1
                   $carSql) X
         WHERE X.DAY_DATE >= TO_DATE(:p_from, 'YYYY-MM-DD')
         ORDER BY X.CAR_ID, X.DAY_DATE, X.ID", $binds);

    $readings = [];
    $summary = [];
    // Every active car is listed (also with no readings: not logged in the range); with a car chosen, only that car.
    foreach ($cars as $id => $car) {
        if (($carId !== null && $id !== $carId) || ($carId === null && !$car['active'])) continue;
        $summary[$id] = null;
    }

    foreach ($rows as $r) {
        $id = (int)$r['CAR_ID'];
        $reading = (int)$r['READING'];
        $prev = $r['PREV_READING'] === null ? null : (int)$r['PREV_READING'];
        $km = $prev === null ? null : $reading - $prev;
        $days = $r['PREV_DAYS'] === null ? null : (float)$r['PREV_DAYS'];

        $check = '';
        if ($km !== null && $km < 0) {
            $check = 'lower';
        } elseif ($km !== null && $km / max(1.0, (float)$days) > $jump) {
            $check = 'jump';
        }

        $driver = vlsText($r['DRIVER_NAME']) ?: ($r['DRIVER_ID'] !== null ? "Driver {$r['DRIVER_ID']}" : '');
        $readings[] = [
            'id'          => (int)$r['ID'],
            'carId'       => (string)$id,
            'carNo'       => $cars[$id]['carNo'] ?? "Car $id",
            'date'        => $r['DAY_TEXT'],
            'ymd'         => $r['YMD'],
            'time'        => $r['TIME_TEXT'],
            'driver'      => $driver,
            'reading'     => $reading,
            'prevReading' => $prev,
            'prevOn'      => $r['PREV_TEXT'] ?? '',
            'km'          => $km,
            'check'       => $check,
        ];

        if (!array_key_exists($id, $summary) || $summary[$id] === null) {
            $summary[$id] = [
                'opening'  => $prev ?? $reading, // the last reading before the range, else the first in it
                'closing'  => $reading,
                'km'       => 0,
                'entries'  => 0,
                'days'     => [],
                'drivers'  => [],
                'lower'    => 0,
                'jumps'    => 0,
                'lastOn'   => '',
            ];
        }
        $s = &$summary[$id];
        $s['closing'] = $reading;
        $s['entries']++;
        $s['days'][$r['YMD']] = true;
        if ($driver !== '') $s['drivers'][$driver] = ($s['drivers'][$driver] ?? 0) + 1;
        if ($check === 'lower') $s['lower']++;
        elseif ($check === 'jump') $s['jumps']++;
        elseif ($km !== null) $s['km'] += $km;
        $s['lastOn'] = "{$r['DAY_TEXT']} {$r['TIME_TEXT']}";
        unset($s);
    }

    $carRows = [];
    foreach ($summary as $id => $s) {
        $car = $cars[$id] ?? ['carNo' => "Car $id", 'carType' => '', 'fuel' => '', 'active' => false];
        $drivers = $s ? $s['drivers'] : [];
        arsort($drivers);
        $carRows[] = [
            'carId'    => (string)$id,
            'carNo'    => $car['carNo'],
            'carType'  => $car['carType'],
            'fuel'     => $car['fuel'],
            'active'   => $car['active'],
            'opening'  => $s ? $s['opening'] : null,
            'closing'  => $s ? $s['closing'] : null,
            'km'       => $s ? $s['km'] : 0,
            'entries'  => $s ? $s['entries'] : 0,
            'daysUsed' => $s ? count($s['days']) : 0,
            'drivers'  => array_keys($drivers),
            'lower'    => $s ? $s['lower'] : 0,
            'jumps'    => $s ? $s['jumps'] : 0,
            'lastOn'   => $s ? $s['lastOn'] : '',
        ];
    }
    // Most km first; cars without readings last.
    usort($carRows, fn($a, $b) => ($b['entries'] > 0) <=> ($a['entries'] > 0) ?: $b['km'] <=> $a['km'] ?: strcmp($a['carNo'], $b['carNo']));

    if (empty($_GET['export'])) {
        header('Content-Type: application/json');
        apiResponse(true, "Vehicle log summary loaded.", [
            'from'         => $from->format('Y-m-d'),
            'to'           => $to->format('Y-m-d'),
            'jumpKmPerDay' => $jump,
            'cars'         => $carRows,
            'readings'     => $readings,
        ]);
    }

    /* ---------------- Excel ---------------- */
    require_once __DIR__ . '/../../../vendor/autoload.php';

    $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $period = $from->format('d-M-Y') . ' to ' . $to->format('d-M-Y');

    $sheet = $book->getActiveSheet();
    $sheet->setTitle('Summary');
    $sheet->fromArray(['Car No', 'Car Type', 'Fuel', 'Opening Reading', 'Closing Reading', 'Km Run',
        'Entries', 'Days Used', 'Drivers', 'Lower Readings', "Jumps (> $jump km/day)", 'Last Entry'], null, 'A1');
    $row = 2;
    foreach ($carRows as $c) {
        $sheet->fromArray([
            $c['carNo'], $c['carType'], $c['fuel'], $c['opening'], $c['closing'], $c['km'],
            $c['entries'], $c['daysUsed'], implode(', ', $c['drivers']), $c['lower'], $c['jumps'], $c['lastOn'],
        ], null, "A$row");
        $row++;
    }

    $sheet2 = $book->createSheet();
    $sheet2->setTitle('Readings');
    $sheet2->fromArray(['Car No', 'Date', 'Time', 'Driver', 'Reading', 'Previous Reading', 'Previous On', 'Km', 'Check'], null, 'A1');
    $row = 2;
    $checkText = ['lower' => 'Lower than previous', 'jump' => "Jump (> $jump km/day)", '' => ''];
    foreach ($readings as $r) {
        $sheet2->fromArray([
            $r['carNo'], $r['date'], $r['time'], $r['driver'], $r['reading'], $r['prevReading'], $r['prevOn'],
            $r['km'], $checkText[$r['check']],
        ], null, "A$row");
        $row++;
    }

    foreach ([$sheet, $sheet2] as $s) {
        $last = $s->getHighestColumn();
        $s->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $s->getStyle("A1:{$last}1")->getFill()
          ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('FDE7CF');
        $s->freezePane('A2');
        $s->setAutoFilter("A1:{$last}1");
        foreach ($s->getColumnIterator() as $col) {
            $s->getColumnDimension($col->getColumnIndex())->setAutoSize(true);
        }
    }
    $sheet->getHeaderFooter()->setOddHeader("Vehicle Log Summary $period");
    $book->setActiveSheetIndex(0);

    while (ob_get_level()) {
        ob_end_clean();
    }
    $file = 'Vehicle_Log_Summary_' . $from->format('d-M-Y') . '_to_' . $to->format('d-M-Y') . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('Cache-Control: max-age=0');
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');
    exit;

} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'vehicleLogSummary.php');
    header('Content-Type: application/json');
    apiResponse(false, "Unable to load the vehicle log summary.", null, 500);
}
