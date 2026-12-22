<?php
/*
 * Sales > Transaction > Bluedart Remittance (old remmitance_bluedart_upld.php + remmitance_bluedart_upld_sv.php). No task.
 *
 * A Bluedart COD remittance CSV is uploaded: one row per web order, columns
 *   0 order id, 1 AWB, 2 origin, 3 destination, 4 amount, 5 pickup date, 6 deposit date, 7 bank reference no, 8 bank paid date
 * A row that passes the old checks goes into BCS_REMITTANCE_BLUEDART (unless the order is there already) and clears the
 * order's rows from BCS_REMITTANCE_BLUEDART_TEMP; a row that fails goes into the TEMP table, shown as "re-upload".
 * Old checks: order id 13 or 14 characters, AWB and amount numbers, origin and destination 3 characters, the three
 * dates valid, bank reference at least 18 characters.
 *
 * Not carried over (old bugs): a valid row called $trim() (a fatal error in PHP 8, so good rows couldn't be saved);
 * the list joined BCS_SO_ONLINE per item line, so an order showed once per item; the CSV was kept in reports/ under its
 * own name (now only read); a row repeated in the same file was saved twice. The header line is skipped only when it
 * isn't a valid row.
 */

require_once __DIR__ . "/../purchase/poCommon.php";

const EPP_BDR_PROC = 'remmitance_bluedart_upld.php';
const EPP_BDR_SCREEN = 'Bluedart Remittance';
const EPP_BDR_TEMP = 'BCS_REMITTANCE_BLUEDART_TEMP';
const EPP_BDR_COLS = ['ORDER_ID', 'AWB_NO', 'ORIGIN_LOC', 'DEST_LOC', 'AMOUNT', 'PICKUP_DATE', 'DEPOSIT_DATE', 'REF_NUMBER', 'BANK_PAID_DATE'];
const EPP_BDR_MAX_ROWS = 20000;

function eppBdrAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_BDR_PROC, EPP_BDR_SCREEN, null, $needEdit);
}

/** A CSV date (05-Jun-23, 05-Jun-2023, 05/06/2023, 2023-06-05, ...) as YYYY-MM-DD, or ''. */
function eppBdrDate(string $s): string
{
    $s = trim($s);
    if ($s === '') {
        return '';
    }
    foreach (['d-M-y', 'd-M-Y', 'd/m/Y', 'd-m-Y', 'Y-m-d', 'd.m.Y', 'd/m/y', 'd M Y', 'd-F-Y', 'd-M-y H:i', 'd/m/Y H:i', 'Y-m-d H:i:s'] as $f) {
        $d = DateTime::createFromFormat('!' . $f, $s);
        $err = DateTime::getLastErrors();
        if ($d && (!$err || ($err['warning_count'] === 0 && $err['error_count'] === 0))) {
            $y = (int)$d->format('Y');
            if ($y >= 2000 && $y <= 2100) {
                return $d->format('Y-m-d');
            }
        }
    }
    return '';
}

/** A CSV number (commas allowed), or null. */
function eppBdrNum(string $s): ?string
{
    $s = str_replace(',', '', trim($s));
    return $s !== '' && is_numeric($s) ? $s : null;
}

/** One CSV row checked as the old page: {ok, v (the 9 trimmed values), amount, dates [5, 6, 8 => iso]}. */
function eppBdrCheck(array $row): array
{
    $v = array_map(fn($i) => trim((string)($row[$i] ?? '')), range(0, 8));
    $amount = eppBdrNum($v[4]);
    $dates = [5 => eppBdrDate($v[5]), 6 => eppBdrDate($v[6]), 8 => eppBdrDate($v[8])];
    $ok = in_array(mb_strlen($v[0]), [13, 14], true)
        && eppBdrNum($v[1]) !== null && mb_strlen($v[1]) <= 30
        && mb_strlen($v[2]) === 3 && mb_strlen($v[3]) === 3
        && $amount !== null
        && $dates[5] !== '' && $dates[6] !== '' && $dates[8] !== ''
        && mb_strlen($v[7]) >= 18 && mb_strlen($v[7]) <= 30;
    return ['ok' => $ok, 'v' => $v, 'amount' => $amount, 'dates' => $dates];
}

/** The TEMP table's column types and sizes: {COLUMN: [type, length]}. */
function eppBdrTempCols(): array
{
    static $cols = null;
    if ($cols === null) {
        $cols = [];
        foreach (multiRec(
            "SELECT COLUMN_NAME, DATA_TYPE, DATA_LENGTH FROM USER_TAB_COLUMNS WHERE TABLE_NAME = :p_tab",
            [':p_tab' => EPP_BDR_TEMP]
        ) ?: [] as $c) {
            $cols[(string)$c['COLUMN_NAME']] = [(string)$c['DATA_TYPE'], (int)$c['DATA_LENGTH']];
        }
    }
    return $cols;
}

/** Employee names of the uploaders: {code => name}. */
function eppBdrNames(string $table): array
{
    $out = [];
    foreach (multiRec("SELECT DISTINCT AUTHOR_EMP AS E, GET_EMP_NAME(AUTHOR_EMP) AS N FROM {$table} WHERE AUTHOR_EMP IS NOT NULL") ?: [] as $r) {
        $out[trim((string)$r['E'])] = trim((string)$r['N']);
    }
    return $out;
}

/** Rows of BCS_REMITTANCE_BLUEDART (or the TEMP table), last uploaded first, with the order's retail invoice. */
function eppBdrRows(bool $temp = false): array
{
    $table = $temp ? EPP_BDR_TEMP : 'BCS_REMITTANCE_BLUEDART';
    $types = $temp ? eppBdrTempCols() : [];
    $col = function (string $c) use ($temp, $types) {
        $type = $temp ? ($types[$c][0] ?? 'VARCHAR2') : (in_array($c, ['PICKUP_DATE', 'DEPOSIT_DATE', 'BANK_PAID_DATE'], true) ? 'DATE' : '');
        if ($type === 'DATE') {
            return "TO_CHAR(B.{$c}, 'YYYY-MM-DD') AS {$c}";
        }
        if ($c === 'AMOUNT' && (!$temp || $type === 'NUMBER')) {
            return eppBdrNumOut("B.{$c}") . " AS {$c}";
        }
        return "B.{$c}";
    };
    $names = eppBdrNames($table);
    $rows = multiRec(
        "SELECT TO_CHAR(B.ID) AS ID, " . implode(', ', array_map($col, EPP_BDR_COLS)) . ", B.AUTHOR_EMP,
                TO_CHAR(B.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(B.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                (SELECT MAX(O.INVOICE_NO) FROM BCS_SO_ONLINE O WHERE O.TRAN_NO = B.ORDER_ID) AS INVOICE_NO
           FROM {$table} B
          ORDER BY B.CHG_ON DESC NULLS LAST, B.ID DESC"
    ) ?: [];
    $t = fn($x) => trim((string)($x ?? ''));
    return array_map(fn($r) => [
        'id' => (string)$r['ID'], 'orderId' => $t($r['ORDER_ID']), 'awb' => $t($r['AWB_NO']), 'origin' => $t($r['ORIGIN_LOC']),
        'dest' => $t($r['DEST_LOC']), 'amount' => $t($r['AMOUNT']), 'pickup' => $t($r['PICKUP_DATE']), 'deposit' => $t($r['DEPOSIT_DATE']),
        'refNo' => $t($r['REF_NUMBER']), 'bankPaid' => $t($r['BANK_PAID_DATE']),
        'uploadedBy' => $names[$t($r['AUTHOR_EMP'])] ?? $t($r['AUTHOR_EMP']), 'uploadedOn' => $t($r['CHG_TXT']),
        'changedKey' => $t($r['CHG_KEY']), 'invoiceNo' => $t($r['INVOICE_NO']),
    ], $rows);
}

/** A number column for the page (NLS-safe text). */
function eppBdrNumOut(string $expr): string
{
    return "TO_CHAR({$expr}, 'FM99999999999990.99', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/**
 * Uploads the CSV text (one transaction). Returns {rows, saved, duplicates [order ids], reupload, skippedHeader}.
 */
function eppBdrUpload(string $csv, string $empCode): array
{
    $num = fn($b) => eppItemNumSql($b);
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv); // a UTF-8 BOM
    $lines = preg_split('/\r\n|\n|\r/', $csv);
    $rows = [];
    foreach ($lines as $line) {
        if (trim($line) === '' || trim(str_replace(',', '', $line)) === '') {
            continue;
        }
        $rows[] = str_getcsv($line, ',', '"', '');
    }
    if (!$rows) {
        apiResponse(false, "The file has no rows.", null, 400);
    }
    if (count($rows) > EPP_BDR_MAX_ROWS) {
        apiResponse(false, "The file has more than " . EPP_BDR_MAX_ROWS . " rows; please split it.", null, 400);
    }
    $skippedHeader = false;
    if (!eppBdrCheck($rows[0])['ok']) {
        array_shift($rows); // the header line, as the old page
        $skippedHeader = true;
    }
    $tempCols = eppBdrTempCols();
    $fit = fn(string $c, string $v) => mb_substr($v, 0, max(1, $tempCols[$c][1] ?? 100));

    $saved = 0;
    $dups = [];
    $re = 0;
    $seen = [];
    foreach ($rows as $row) {
        $c = eppBdrCheck($row);
        $v = $c['v'];
        if ($c['ok']) {
            $order = $v[0];
            $exists = isset($seen[$order]) || multiRec(
                "SELECT 1 AS X FROM BCS_REMITTANCE_BLUEDART WHERE ORDER_ID = :p_ord AND ROWNUM = 1",
                [':p_ord' => $order]
            );
            if ($exists) {
                $dups[$order] = true;
                continue;
            }
            $seen[$order] = true;
            $b = [':p_ord' => $order];
            eppTaskExec("DELETE FROM " . EPP_BDR_TEMP . " WHERE ORDER_ID = :p_ord", $b);
            $b = [
                ':p_ord' => $order, ':p_awb' => $v[1], ':p_org' => $v[2], ':p_dst' => $v[3], ':p_amt' => $c['amount'],
                ':p_pick' => $c['dates'][5], ':p_dep' => $c['dates'][6], ':p_ref' => $v[7], ':p_paid' => $c['dates'][8],
                ':p_emp' => $empCode,
            ];
            eppTaskExec(
                "INSERT INTO BCS_REMITTANCE_BLUEDART (ORDER_ID, AWB_NO, ORIGIN_LOC, DEST_LOC, AMOUNT, PICKUP_DATE, DEPOSIT_DATE, REF_NUMBER,
                                                      BANK_PAID_DATE, AUTHOR_EMP, FILE_SRC, CHG_ON, CHG_BY)
                 VALUES (:p_ord, :p_awb, :p_org, :p_dst, {$num(':p_amt')}, TO_DATE(:p_pick, 'YYYY-MM-DD'), TO_DATE(:p_dep, 'YYYY-MM-DD'),
                         :p_ref, TO_DATE(:p_paid, 'YYYY-MM-DD'), :p_emp, NULL, SYSDATE, :p_emp)",
                $b
            );
            $saved++;
            continue;
        }
        // Not valid: kept to be re-uploaded, each value as the TEMP column takes it.
        $vals = [];
        $exprs = [];
        foreach (EPP_BDR_COLS as $i => $col) {
            $type = $tempCols[$col][0] ?? 'VARCHAR2';
            $key = ':p_c' . $i;
            if ($type === 'NUMBER') {
                $vals[$key] = eppBdrNum($v[$i]);
                $exprs[] = $num($key);
            } elseif ($type === 'DATE') {
                $vals[$key] = eppBdrDate($v[$i]) ?: null;
                $exprs[] = "TO_DATE({$key}, 'YYYY-MM-DD')";
            } else {
                $vals[$key] = $v[$i] === '' ? null : $fit($col, $v[$i]);
                $exprs[] = $key;
            }
        }
        $vals[':p_emp'] = $empCode;
        eppTaskExec(
            "INSERT INTO " . EPP_BDR_TEMP . " (" . implode(', ', EPP_BDR_COLS) . ", AUTHOR_EMP, FILE_SRC, CHG_ON, CHG_BY)
             VALUES (" . implode(', ', $exprs) . ", :p_emp, NULL, SYSDATE, :p_emp)",
            $vals
        );
        $re++;
    }
    return ['rows' => count($rows), 'saved' => $saved, 'duplicates' => array_keys($dups), 'reupload' => $re, 'skippedHeader' => $skippedHeader];
}
