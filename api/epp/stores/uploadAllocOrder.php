<?php
/*
 * Allocation Order: adds a New order's lines from a CSV (old item_issue_sv.php itemUpload).
 * Request:  POST multipart { id, file }   CSV with a header row, then: employee code, item code, quantity, remark,
 *           LR no, LR date (YYYY-MM-DD, DD-MM-YYYY, DD/MM/YYYY or DD-Mon-YYYY), and optionally the address.
 * Response: the order, as getAllocOrder.php's { order, lines, issues, sfm }
 *
 * All or nothing: when any row is wrong nothing is added and the rows' errors come back (data.rows: [{ row, message }]).
 * The old upload put the LR no into the address; the address is now its own (7th) column.
 */

require_once __DIR__ . "/allocOrderCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

const EPP_ALO_CSV_MAX_ROWS = 2000;

/** A CSV date as YYYY-MM-DD, '' when empty, null when not a date. */
function eppAloCsvDate(string $v): ?string
{
    $v = trim($v);
    if ($v === '') {
        return '';
    }
    foreach (['!Y-m-d', '!d-m-Y', '!d/m/Y', '!d-M-Y', '!d-M-y', '!d.m.Y'] as $f) {
        $d = DateTime::createFromFormat($f, $v);
        $errs = DateTime::getLastErrors();
        if ($d && (!$errs || (!$errs['warning_count'] && !$errs['error_count']))) {
            return $d->format('Y-m-d');
        }
    }
    return null;
}

try {
    eppAloAccess($empCode, true);
    $id = trim((string)($_POST['id'] ?? ''));
    $o = eppAloEditable($id, eppAdiSite());

    $file = $_FILES['file'] ?? null;
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        apiResponse(false, "Please choose the CSV file.", null, 400, ['file' => "Please choose the CSV file."]);
    }
    if (strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION)) !== 'csv' || $file['size'] > 2 * 1024 * 1024) {
        apiResponse(false, "Please choose a CSV file (up to 2 MB).", null, 400, ['file' => "Please choose a CSV file (up to 2 MB)."]);
    }

    $fh = fopen($file['tmp_name'], 'r');
    $rows = [];
    $n = 0;
    while (($cols = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        $n++;
        if ($n === 1) {
            continue; // the header row
        }
        $cols = array_map(fn($c) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$c)), $cols);
        if (!array_filter($cols, fn($c) => $c !== '')) {
            continue; // blank row
        }
        $rows[] = ['row' => $n, 'cols' => $cols];
        if (count($rows) > EPP_ALO_CSV_MAX_ROWS) {
            fclose($fh);
            apiResponse(false, "The file has more than " . EPP_ALO_CSV_MAX_ROWS . " rows. Please split it.", null, 400);
        }
    }
    fclose($fh);
    if (!$rows) {
        apiResponse(false, "The file has no rows below its header.", null, 400, ['file' => "The file has no rows below its header."]);
    }

    eppAloLock($id);
    $emps = array_flip(array_column(eppAloEmployees(), 'value'));
    $items = array_flip(array_column(eppAloItems(trim((string)$o['SITE_CODE']), trim((string)$o['ITEM_SER'])), 'value'));
    $bad = [];
    foreach ($rows as $r) {
        $c = $r['cols'];
        $lr = eppAloCsvDate((string)($c[5] ?? ''));
        if ($lr === null) {
            $bad[] = ['row' => $r['row'], 'message' => "LR date \"" . ($c[5] ?? '') . "\" isn't a date."];
            continue;
        }
        $errors = eppAloAddLine($o, [
            'empCode' => $c[0] ?? '', 'itemCode' => $c[1] ?? '', 'quantity' => $c[2] ?? '', 'remarks' => $c[3] ?? '',
            'lrNo' => $c[4] ?? '', 'lrDate' => $lr, 'address' => $c[6] ?? '',
        ], $emps, $items);
        if ($errors) {
            $bad[] = ['row' => $r['row'], 'message' => implode(' ', $errors)];
        }
    }
    if ($bad) {
        oci_rollback($sql___func___con);
        apiResponse(false, count($bad) . " row(s) have errors, so nothing was added.", ['rows' => $bad], 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, count($rows) . " line(s) added.", eppAloLoad($id));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("uploadAllocOrder: " . $e->getMessage());
    apiResponse(false, "Unable to upload the lines. Please try again.", null, 500);
}
