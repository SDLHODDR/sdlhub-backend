<?php
/*
 * Sales > Transaction > CCAvenue Remittance (old remmitance_ccavenue_upld.php + remmitance_ccavenue_upld_sv.php). No task.
 *
 * A CCAvenue settlement CSV is uploaded, columns
 *   0 CCAvenue order no (14 characters), 1 deposit date (dd-mm-yyyy, a time may follow), 2 amount,
 *   3 bank reference no (12 characters), 4 a second date (checked, not saved)
 * The web order is found from the first 5 characters of the CCAvenue order no, as the old page: the web-shop order
 * (teamsdl.sfm_ecomm_customer, else BCS_SO_ONLINE) whose order id ends in "-<those 5>", the latest one.
 * A row that passes the old checks and whose order is found goes into BCS_REMITTANCE_CCAVENUE (unless the order is
 * there already) and clears the order's rows from BCS_REMITTANCE_CCAV_TEMP; any other row goes into the TEMP table,
 * shown as "re-upload".
 *
 * Not carried over (old bugs): a row whose order wasn't found was saved with no order id; the TEMP row swapped the
 * amount and the deposit date and kept the looked-up order (often empty) in place of the CSV's; "like '%12345'"
 * also matched 112345; the list joined BCS_SO_ONLINE per item line, so an order showed once per item (now one row
 * with its invoices); the CSV was kept in reports/ (now only read); a row repeated in the same file was saved twice;
 * the header line is skipped only when it isn't a valid row.
 */

require_once __DIR__ . "/bluedartCommon.php";

const EPP_CCV_PROC = 'remmitance_ccavenue_upld.php';
const EPP_CCV_SCREEN = 'CCAvenue Remittance';
const EPP_CCV_TABLE = 'BCS_REMITTANCE_CCAVENUE';
const EPP_CCV_TEMP = 'BCS_REMITTANCE_CCAV_TEMP';
const EPP_CCV_MAX_ROWS = 20000;
const EPP_CCV_KEY_LEN = 5; // the web order number in the CCAvenue order no (old rule)

function eppCcvAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_CCV_PROC, EPP_CCV_SCREEN, null, $needEdit);
}

/** A table's column types and sizes: {COLUMN: [type, length]}. */
function eppCcvCols(string $table): array
{
    static $cache = [];
    if (!isset($cache[$table])) {
        $cache[$table] = [];
        foreach (multiRec(
            "SELECT COLUMN_NAME, DATA_TYPE, DATA_LENGTH FROM USER_TAB_COLUMNS WHERE TABLE_NAME = :p_tab",
            [':p_tab' => $table]
        ) ?: [] as $c) {
            $cache[$table][(string)$c['COLUMN_NAME']] = [(string)$c['DATA_TYPE'], (int)$c['DATA_LENGTH']];
        }
    }
    return $cache[$table];
}

/** The deposit date: dd-mm-yyyy (a time may follow), else any format Bluedart reads. */
function eppCcvDate(string $s): string
{
    $s = trim($s);
    return eppBdrDate(substr($s, 0, 10)) ?: eppBdrDate($s);
}

/** One CSV row checked as the old page: {ok, v (5 trimmed values), amount, date}. */
function eppCcvCheck(array $row): array
{
    $v = array_map(fn($i) => trim((string)($row[$i] ?? '')), range(0, 4));
    $amount = eppBdrNum($v[2]);
    $date = eppCcvDate($v[1]);
    $ok = mb_strlen($v[0]) === 14 && $date !== '' && $amount !== null && mb_strlen($v[3]) === 12 && eppCcvDate($v[4]) !== '';
    return ['ok' => $ok, 'v' => $v, 'amount' => $amount, 'date' => $date];
}

/** Whether this login can read the web-shop orders of teamsdl (the old lookup). */
function eppCcvTeamsdl(): bool
{
    static $ok = null;
    if ($ok === null) {
        $ok = (bool)multiRec(
            "SELECT 1 AS X FROM ALL_TAB_COLUMNS WHERE OWNER = 'TEAMSDL' AND TABLE_NAME = 'SFM_ECOMM_CUSTOMER' AND COLUMN_NAME = 'ORDER_ID' AND ROWNUM = 1"
        );
    }
    return $ok;
}

/** The web order of a CCAvenue order no ('' when not found). */
function eppCcvOrder(string $ccNo): string
{
    static $found = [];
    $key = mb_substr($ccNo, 0, EPP_CCV_KEY_LEN);
    if (!ctype_digit($key)) {
        return '';
    }
    if (isset($found[$key])) {
        return $found[$key];
    }
    $b = [':p_key' => '%-' . $key];
    $r = eppCcvTeamsdl()
        ? multiRec("SELECT ORDER_ID AS O FROM (SELECT ORDER_ID FROM TEAMSDL.SFM_ECOMM_CUSTOMER WHERE ORDER_ID LIKE :p_key ORDER BY ID DESC) WHERE ROWNUM = 1", $b)
        : [];
    if (!$r) {
        $r = multiRec("SELECT TRAN_NO AS O FROM (SELECT TRAN_NO FROM BCS_SO_ONLINE WHERE TRAN_NO LIKE :p_key ORDER BY TRAN_DATE DESC, ID DESC) WHERE ROWNUM = 1", $b);
    }
    return $found[$key] = trim((string)($r[0]['O'] ?? ''));
}

/** Rows of the main (or TEMP) table, last uploaded first, with the order's invoices. */
function eppCcvRows(bool $temp = false): array
{
    $table = $temp ? EPP_CCV_TEMP : EPP_CCV_TABLE;
    $types = eppCcvCols($table);
    $col = function (string $c) use ($types) {
        $type = $types[$c][0] ?? 'VARCHAR2';
        if ($type === 'DATE') {
            return "TO_CHAR(B.{$c}, 'YYYY-MM-DD') AS {$c}";
        }
        return $type === 'NUMBER' ? eppBdrNumOut("B.{$c}") . " AS {$c}" : "B.{$c}";
    };
    $names = eppBdrNames($table);
    $rows = multiRec(
        "SELECT TO_CHAR(B.ID) AS ID, B.ORDER_ID, {$col('AMOUNT')}, {$col('DEPOSIT_DATE')}, B.REF_NUMBER, B.AUTHOR_EMP,
                TO_CHAR(B.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(B.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY
           FROM {$table} B
          ORDER BY B.CHG_ON DESC NULLS LAST, B.ID DESC"
    ) ?: [];
    // The orders' invoices, once each.
    $inv = [];
    foreach (multiRec(
        "SELECT DISTINCT O.TRAN_NO, O.INVOICE_NO FROM BCS_SO_ONLINE O
          WHERE O.INVOICE_NO IS NOT NULL AND O.TRAN_NO IN (SELECT X.ORDER_ID FROM {$table} X)
          ORDER BY O.TRAN_NO, O.INVOICE_NO"
    ) ?: [] as $r) {
        $inv[trim((string)$r['TRAN_NO'])][] = trim((string)$r['INVOICE_NO']);
    }
    $t = fn($x) => trim((string)($x ?? ''));
    return array_map(fn($r) => [
        'id' => (string)$r['ID'], 'orderId' => $t($r['ORDER_ID']), 'amount' => $t($r['AMOUNT']), 'deposit' => $t($r['DEPOSIT_DATE']),
        'refNo' => $t($r['REF_NUMBER']), 'uploadedBy' => $names[$t($r['AUTHOR_EMP'])] ?? $t($r['AUTHOR_EMP']),
        'uploadedOn' => $t($r['CHG_TXT']), 'changedKey' => $t($r['CHG_KEY']),
        'invoiceNo' => implode(', ', $inv[$t($r['ORDER_ID'])] ?? []),
    ], $rows);
}

/** Inserts one row into the main or TEMP table, each value as its column takes it. */
function eppCcvInsert(string $table, string $order, string $amount, string $date, string $ref, string $empCode): void
{
    $cols = eppCcvCols($table);
    $vals = [':p_emp' => $empCode];
    $exprs = [];
    foreach (['ORDER_ID' => $order, 'AMOUNT' => $amount, 'DEPOSIT_DATE' => $date, 'REF_NUMBER' => $ref] as $c => $v) {
        $type = $cols[$c][0] ?? 'VARCHAR2';
        $key = ':p_' . strtolower(substr($c, 0, 3));
        if ($type === 'NUMBER') {
            $vals[$key] = eppBdrNum($v);
            $exprs[] = eppItemNumSql($key);
        } elseif ($type === 'DATE') {
            $vals[$key] = eppCcvDate($v) ?: null;
            $exprs[] = "TO_DATE({$key}, 'YYYY-MM-DD')";
        } else {
            $vals[$key] = $v === '' ? null : mb_substr($v, 0, max(1, $cols[$c][1] ?? 100));
            $exprs[] = $key;
        }
    }
    eppTaskExec(
        "INSERT INTO {$table} (ORDER_ID, AMOUNT, DEPOSIT_DATE, REF_NUMBER, AUTHOR_EMP, FILE_SRC, CHG_ON, CHG_BY)
         VALUES (" . implode(', ', $exprs) . ", :p_emp, NULL, SYSDATE, :p_emp)",
        $vals
    );
}

/**
 * Uploads the CSV text (one transaction).
 * Returns {rows, saved, duplicates [orders], reupload, notFound [CCAvenue order nos], skippedHeader}.
 */
function eppCcvUpload(string $csv, string $empCode): array
{
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv); // a UTF-8 BOM
    $rows = [];
    foreach (preg_split('/\r\n|\n|\r/', $csv) as $line) {
        if (trim(str_replace(',', '', $line)) !== '') {
            $rows[] = str_getcsv($line, ',', '"', '');
        }
    }
    if (!$rows) {
        apiResponse(false, "The file has no rows.", null, 400);
    }
    if (count($rows) > EPP_CCV_MAX_ROWS) {
        apiResponse(false, "The file has more than " . EPP_CCV_MAX_ROWS . " rows; please split it.", null, 400);
    }
    $skippedHeader = false;
    if (!eppCcvCheck($rows[0])['ok']) {
        array_shift($rows); // the header line, as the old page
        $skippedHeader = true;
    }

    $saved = 0;
    $dups = [];
    $notFound = [];
    $re = 0;
    $seen = [];
    foreach ($rows as $row) {
        $c = eppCcvCheck($row);
        $v = $c['v'];
        $order = $c['ok'] ? eppCcvOrder($v[0]) : '';
        if ($c['ok'] && $order === '') {
            $notFound[$v[0]] = true;
        }
        if ($order !== '') {
            $exists = isset($seen[$order]) || multiRec(
                "SELECT 1 AS X FROM " . EPP_CCV_TABLE . " WHERE ORDER_ID = :p_ord AND ROWNUM = 1",
                [':p_ord' => $order]
            );
            if ($exists) {
                $dups[$order] = true;
                continue;
            }
            $seen[$order] = true;
            $b = [':p_ord' => $order, ':p_cc' => $v[0]];
            eppTaskExec("DELETE FROM " . EPP_CCV_TEMP . " WHERE ORDER_ID IN (:p_ord, :p_cc)", $b);
            eppCcvInsert(EPP_CCV_TABLE, $order, $c['amount'], $c['date'], $v[3], $empCode);
            $saved++;
            continue;
        }
        // Not valid, or the order isn't found: kept (as in the file) to be re-uploaded.
        eppCcvInsert(EPP_CCV_TEMP, $v[0], $v[2], $v[1], $v[3], $empCode);
        $re++;
    }
    return [
        'rows' => count($rows), 'saved' => $saved, 'duplicates' => array_keys($dups), 'reupload' => $re,
        'notFound' => array_map('strval', array_keys($notFound)), 'skippedHeader' => $skippedHeader,
    ];
}
