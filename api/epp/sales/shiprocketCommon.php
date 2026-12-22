<?php
/*
 * Sales > Transaction > Shiprocket Remittance (old remmitance_shiprocket_upld.php + _sv.php). No task.
 *
 * Upload (EPP administrators only, profile 1, as the old page): a Shiprocket COD remittance CSV, one row per shipment,
 * columns 0 CRF id, 1 AWB, 2 delivered date, 3 shipped date, 4 order id, 5 courier, 6 order value, 7 channel,
 * 8 remittance date, 9 UTR, 10 total adjusted amount, 11 linked CRF ids, 12 file source. The rows of every CRF id in the
 * file replace what was uploaded for it before (as the old page) in BCS_REMITTANCE_SPROCKET.
 *
 * Report: the remittances of a date range (and one UTR, or all), each with its web order (BCS_SO_ONLINE.TRAN_NO ends
 * "-<order id>"), the order's invoices and their total (the lines' net amounts, rounded); a row whose order value and
 * invoice total differ by more than 1 is marked, and every UTR has a total row (built on the page).
 *
 * Not carried over (old bugs): an empty or unreadable date was saved as 01-Jan-1970 (now an empty delivered / shipped
 * date stays empty and a row without a readable remittance date isn't saved); the To Date left out that day's
 * remittances after midnight; a remittance whose web order wasn't found didn't show at all (now it shows, marked); the
 * CSV was kept in reports/ under its own name (now only read).
 */

require_once __DIR__ . "/bluedartCommon.php"; // eppBdrNum, eppBdrDate, eppPoOptions, eppItemAccess

const EPP_SPR_PROC = 'remmitance_shiprocket_upld.php';
const EPP_SPR_SCREEN = 'Shiprocket Remittance';
const EPP_SPR_TABLE = 'BCS_REMITTANCE_SPROCKET';
const EPP_SPR_COLS = [
    'CRF_ID', 'AWB', 'DELIVERED_DATE', 'SHIPPED_DATE', 'ORDER_ID', 'COURIER', 'ORDER_VALUE', 'CHANNEL_NAME', 'REMITTANCE_DATE',
    'UTR', 'TOTAL_ADJUSTED_AMT', 'LINKED_CRF_IDS', 'FILE_SRC',
];
const EPP_SPR_MAX_ROWS = 20000;
const EPP_SPR_DIFF = 1; // order value vs invoice total: marked above this (old page)

function eppSprAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_SPR_PROC, EPP_SPR_SCREEN, null, $needEdit);
}

/** Only EPP administrators (profile 1) upload (old page). */
function eppSprCanUpload(string $empCode): bool
{
    return (bool)multiRec(
        "SELECT 1 AS X FROM BCS_USER_RIGHTS WHERE TRIM(USER_CODE) = :p_emp_code AND PROFILE_ID = 1 AND NVL(STATUS, 'A') = 'A' AND ROWNUM = 1",
        [':p_emp_code' => $empCode]
    );
}

/** A CSV date and time (2026-12-05 14:22:10, 05-12-2026 14:22, 05 Dec 2026, ...) as 'Y-m-d H:i:s', or ''. */
function eppSprDateTime(string $s): string
{
    $s = trim($s);
    if ($s === '') {
        return '';
    }
    foreach ([
        'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i:s', 'd-m-Y H:i:s', 'd-m-Y H:i', 'd/m/Y H:i:s', 'd/m/Y H:i', 'd-M-Y H:i:s',
        'd-M-Y H:i', 'd M Y, h:i A', 'd M Y h:i A', 'd M Y H:i', 'd-M-y H:i', 'd/m/y H:i',
    ] as $f) {
        $d = DateTime::createFromFormat('!' . $f, $s);
        $err = DateTime::getLastErrors();
        if ($d && (!$err || ($err['warning_count'] === 0 && $err['error_count'] === 0)) && (int)$d->format('Y') >= 2000) {
            return $d->format('Y-m-d H:i:s');
        }
    }
    $day = eppBdrDate($s);
    return $day !== '' ? $day . ' 00:00:00' : '';
}

/** The table's column types and sizes: {COLUMN: [type, length]}. */
function eppSprCols(): array
{
    static $cols = null;
    if ($cols === null) {
        $cols = [];
        foreach (multiRec(
            "SELECT COLUMN_NAME, DATA_TYPE, DATA_LENGTH FROM USER_TAB_COLUMNS WHERE TABLE_NAME = :p_tab",
            [':p_tab' => EPP_SPR_TABLE]
        ) ?: [] as $c) {
            $cols[(string)$c['COLUMN_NAME']] = [(string)$c['DATA_TYPE'], (int)$c['DATA_LENGTH']];
        }
    }
    return $cols;
}

/** The UTRs of the remittances in the range (the picker): [{value, label}]. */
function eppSprUtrs(string $from, string $to): array
{
    return eppPoOptions(
        "SELECT DISTINCT UTR AS V, UTR AS D FROM " . EPP_SPR_TABLE . "
          WHERE UTR IS NOT NULL AND REMITTANCE_DATE >= TO_DATE(:p_fr, 'YYYY-MM-DD') AND REMITTANCE_DATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1
          ORDER BY 1",
        [':p_fr' => $from, ':p_to' => $to]
    );
}

/**
 * The report: [{id, orderId, tranNo, awb, delivered, shipped, courier, orderValue, remitted, utr, invoices, invoiceTotal,
 * differs, found}], by UTR then order (old page); dates 'YYYY-MM-DD'.
 */
function eppSprRows(string $from, string $to, string $utr = ''): array
{
    $num = fn($x) => eppBdrNumOut($x);
    // ORDER_VALUE as its column holds it: a number (NLS-safe text) or the text uploaded.
    $valSql = (eppSprCols()['ORDER_VALUE'][0] ?? '') === 'NUMBER' ? $num('B.ORDER_VALUE') : 'B.ORDER_VALUE';
    $rows = multiRec(
        "SELECT TO_CHAR(B.ID) AS ID, TO_CHAR(B.ORDER_ID) AS ORDER_ID, B.AWB, TO_CHAR(B.DELIVERED_DATE, 'YYYY-MM-DD') AS DLV,
                TO_CHAR(B.SHIPPED_DATE, 'YYYY-MM-DD') AS SHP, B.COURIER, {$valSql} AS VAL,
                TO_CHAR(B.REMITTANCE_DATE, 'YYYY-MM-DD') AS RMT, B.UTR, O.TRAN_NO, O.INVOICES, " . $num('O.TOTAL') . " AS TOTAL
           FROM " . EPP_SPR_TABLE . " B
           LEFT JOIN (SELECT REGEXP_SUBSTR(S.TRAN_NO, '-(\\d+)$', 1, 1, NULL, 1) AS K, MIN(S.TRAN_NO) AS TRAN_NO,
                             LISTAGG(S.INVOICE_NO, ', ') WITHIN GROUP (ORDER BY S.INVOICE_NO) AS INVOICES,
                             ROUND(SUM(NVL(S.NET_AMT, 0))) AS TOTAL
                        FROM BCS_SO_ONLINE S
                       WHERE S.TRAN_NO LIKE '%-%'
                       GROUP BY REGEXP_SUBSTR(S.TRAN_NO, '-(\\d+)$', 1, 1, NULL, 1)) O ON O.K = TO_CHAR(B.ORDER_ID)
          WHERE B.REMITTANCE_DATE >= TO_DATE(:p_fr, 'YYYY-MM-DD') AND B.REMITTANCE_DATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1
            AND (:p_utr IS NULL OR B.UTR = :p_utr)
          ORDER BY B.UTR, O.TRAN_NO, B.AWB, B.REMITTANCE_DATE",
        [':p_fr' => $from, ':p_to' => $to, ':p_utr' => $utr === '' ? null : $utr]
    ) ?: [];
    $t = fn($x) => trim((string)($x ?? ''));
    return array_map(function ($r) use ($t) {
        $found = $t($r['TRAN_NO']) !== '';
        $val = (float)(eppBdrNum($t($r['VAL'])) ?? 0);
        $tot = (float)$t($r['TOTAL']);
        // Invoice numbers once each (an order's lines repeat its invoice).
        $inv = implode(', ', array_values(array_unique(array_filter(array_map('trim', explode(',', $t($r['INVOICES'])))))));
        return [
            'id' => (string)$r['ID'], 'orderId' => $t($r['ORDER_ID']), 'tranNo' => $t($r['TRAN_NO']), 'awb' => $t($r['AWB']),
            'delivered' => $t($r['DLV']), 'shipped' => $t($r['SHP']), 'courier' => $t($r['COURIER']),
            'orderValue' => number_format($val, 2, '.', ''), 'remitted' => $t($r['RMT']), 'utr' => $t($r['UTR']),
            'invoices' => $inv, 'invoiceTotal' => $found ? number_format($tot, 2, '.', '') : '',
            'differs' => !$found || abs($val - $tot) > EPP_SPR_DIFF, 'found' => $found,
        ];
    }, $rows);
}

/** Uploads the CSV text (one transaction). Returns {rows, saved, crfIds, skipped [{line, reason}]}. */
function eppSprUpload(string $csv, string $empCode): array
{
    $num = fn($b) => eppItemNumSql($b);
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
    $rows = [];
    $lineNo = 0;
    foreach (preg_split('/\r\n|\n|\r/', $csv) as $line) {
        $lineNo++;
        if (trim(str_replace(',', '', $line)) === '') {
            continue;
        }
        $rows[] = [$lineNo, str_getcsv($line, ',', '"', '')];
    }
    if (!$rows) {
        apiResponse(false, "The file has no rows.", null, 400);
    }
    if (count($rows) > EPP_SPR_MAX_ROWS) {
        apiResponse(false, "The file has more than " . EPP_SPR_MAX_ROWS . " rows; please split it.", null, 400);
    }
    $cols = eppSprCols();
    $fit = fn(string $c, string $v) => $v === '' ? null : mb_substr($v, 0, max(1, $cols[$c][1] ?? 100));

    $saved = 0;
    $skipped = [];
    $cleared = [];
    foreach ($rows as [$ln, $row]) {
        $v = array_map(fn($i) => trim((string)($row[$i] ?? '')), range(0, 12));
        if (strtoupper($v[0]) === 'CRF_ID' || strtoupper(str_replace(' ', '_', $v[0])) === 'CRF_ID') {
            continue; // the header line
        }
        if ($v[0] === '') {
            $skipped[] = ['line' => $ln, 'reason' => 'no CRF id'];
            continue;
        }
        $rmt = eppSprDateTime($v[8]);
        if ($rmt === '') {
            $skipped[] = ['line' => $ln, 'reason' => "remittance date \"{$v[8]}\" can't be read"];
            continue;
        }
        if (!isset($cleared[$v[0]])) {
            $b = [':p_crf' => $v[0]];
            eppTaskExec("DELETE FROM " . EPP_SPR_TABLE . " WHERE CRF_ID = :p_crf", $b);
            $cleared[$v[0]] = true;
        }
        $vals = [];
        $exprs = [];
        foreach (EPP_SPR_COLS as $i => $col) {
            $type = $cols[$col][0] ?? 'VARCHAR2';
            $key = ':p_c' . $i;
            if ($type === 'DATE') {
                $vals[$key] = $i === 8 ? $rmt : (eppSprDateTime($v[$i]) ?: null);
                $exprs[] = "TO_DATE({$key}, 'YYYY-MM-DD HH24:MI:SS')";
            } elseif ($type === 'NUMBER') {
                $vals[$key] = eppBdrNum($v[$i]);
                $exprs[] = $num($key);
            } else {
                $vals[$key] = $fit($col, $v[$i]);
                $exprs[] = $key;
            }
        }
        $vals[':p_emp'] = $empCode;
        eppTaskExec(
            "INSERT INTO " . EPP_SPR_TABLE . " (" . implode(', ', EPP_SPR_COLS) . ", CHG_ON, CHG_BY)
             VALUES (" . implode(', ', $exprs) . ", SYSDATE, :p_emp)",
            $vals
        );
        $saved++;
    }
    return ['rows' => count($rows), 'saved' => $saved, 'crfIds' => count($cleared), 'skipped' => $skipped];
}
