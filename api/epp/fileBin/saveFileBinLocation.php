<?php
/*
 * File Bin Location: saves the locations filled in.
 * Request:  POST { rows: [{ bin, fromDate: YYYY-MM-DD, location }] }   (only the bins filled in)
 * Response: as getFileBinLocation.php, after saving
 * Field errors come back as errors["<bin>"] = message (shown on that row).
 */

require_once __DIR__ . "/fileBinLocCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$site = eppFblSite();
$rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];
if (!$rows) {
    apiResponse(false, "Please give at least one bin a from date and location.", null, 400);
}
if (count($rows) > 1000) {
    apiResponse(false, "Please save at most 1000 bins at a time.", null, 400);
}

try {
    $bins = array_column(eppFblBins($site), 'count', 'bin');
    $locations = array_column(eppFblLocations(), 'value');
    $today = date('Y-m-d');
    $errors = [];
    $save = [];
    foreach ($rows as $r) {
        $bin = trim((string)($r['bin'] ?? ''));
        $from = trim((string)($r['fromDate'] ?? ''));
        $loc = trim((string)($r['location'] ?? ''));
        if (!isset($bins[$bin])) {
            apiResponse(false, "Bin {$bin} already has a location or no longer holds files. Please reload.", null, 409);
        }
        $d = DateTime::createFromFormat('!Y-m-d', $from);
        if ($from === '' || !$d || $d->format('Y-m-d') !== $from) $errors[$bin] = "Please enter the from date.";
        elseif ($from > $today) $errors[$bin] = "The from date can't be in the future.";
        elseif ($loc === '') $errors[$bin] = "Please select the location.";
        elseif (!in_array($loc, $locations, true)) $errors[$bin] = "Please select a location from the list.";
        elseif ($loc === $bin) $errors[$bin] = "A bin can't be kept in itself.";
        $save[$bin] = [$from, $loc];
    }
    if ($errors) {
        apiResponse(false, count($errors) === 1 ? reset($errors) : "Please correct the highlighted bins.", null, 400, $errors);
    }

    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    foreach ($save as $bin => [$from, $loc]) {
        eppFlbExec(
            "INSERT INTO BCS_FILE_BIN_LOC (FROM_DATE, TO_DATE, BIN_NO, BIN_NO_LOC, CHG_ON, CHG_BY)
             SELECT TO_DATE(:p_from, 'YYYY-MM-DD'), NULL, :p_bin, :p_loc, SYSDATE, :p_by FROM DUAL
              WHERE NOT EXISTS (SELECT 1 FROM BCS_FILE_BIN_LOC WHERE BIN_NO = :p_bin2)",
            [':p_from' => $from, ':p_bin' => $bin, ':p_loc' => $loc, ':p_by' => $by, ':p_bin2' => $bin]
        );
    }
    oci_commit($sql___func___con);
    apiResponse(true, count($save) . " bin location(s) saved.", ['site' => $site, 'bins' => eppFblBins($site), 'locations' => $locations ? eppFblLocations() : []]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveFileBinLocation: " . $e->getMessage());
    apiResponse(false, "Unable to save the bin locations. Nothing was changed.", null, 500);
}
