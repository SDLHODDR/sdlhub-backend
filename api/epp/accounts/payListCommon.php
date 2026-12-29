<?php
/*
 * EPP > Accounts > Lists/Reports > Payment (old list_payment.php "Payment Voucher" + reports/list_account.php and
 * reports/export_account.php): a sundry's payment vouchers in a date range, with the bills each one paid.
 *
 *   BCS_MISC_PAYMENT a (the voucher: ID, TRAN_ID, TRAN_DATE, NET_AMT, SUNDRY_TYPE, SUNDRY_CODE)
 *   -> BCS_MISC_PAYMENT_DET b (one row per bill paid: VOUCH_NO, NET_AMT) -> BCS_MISC_PAYABLES c (the bill: TRAN_ID =
 *   b.VOUCH_NO; REF_NO, REF_DATE, BILL_NO, BILL_DATE, DUE_DATE). One row per bill, as the old list.
 *
 * As the old page: paged on the server (the join has ~390,000 rows), the search box looks in the columns ticked, a
 * date column matches a whole date (e.g. 05-Nov-2026), and Export gives every row of the search as Excel.
 * Changed: the sundry is picked by type, then name (the old copy did this too; the code alone could be two parties),
 * so the list filters on both. Every site's payments are listed, as the old list (it had no site filter).
 */

require_once __DIR__ . "/opBalCommon.php"; // eppObSundryTypes / eppObParties (Savita's), eppAcSite, eppItemAccess

const EPP_PYL_PROC = 'list_payment.php';
const EPP_PYL_SCREEN = 'Payment';

/** Column key => [SQL, kind (text | num | date), heading]; the keys are what the page sends. */
const EPP_PYL_COLS = [
    'id'       => ['a.ID', 'num', 'ID'],
    'tranId'   => ['a.TRAN_ID', 'text', 'Transaction ID'],
    'tranDate' => ['a.TRAN_DATE', 'date', 'Transaction Date'],
    'payAmt'   => ['a.NET_AMT', 'num', 'Payment Net Amt'],
    'debAmt'   => ['b.NET_AMT', 'num', 'Debit Net Amt'],
    'refNo'    => ['c.REF_NO', 'text', 'Reference No'],
    'refDate'  => ['c.REF_DATE', 'date', 'Reference Date'],
    'billNo'   => ['c.BILL_NO', 'text', 'Bill No'],
    'billDate' => ['c.BILL_DATE', 'date', 'Bill Date'],
    'dueDate'  => ['c.DUE_DATE', 'date', 'Due Date'],
];

const EPP_PYL_FROM = "FROM BCS_MISC_PAYMENT a
           JOIN BCS_MISC_PAYMENT_DET b ON a.TRAN_ID = b.TRAN_ID
           JOIN BCS_MISC_PAYABLES c ON b.VOUCH_NO = c.TRAN_ID";

const EPP_PYL_EXPORT_MAX = 50000;

function eppPylAccess(string $empCode): void
{
    eppItemAccess($empCode, EPP_PYL_PROC, EPP_PYL_SCREEN);
}

function eppPylT($v): string
{
    return trim((string)($v ?? ''));
}

/** The form's lists: {types, site, from (1st of the month), to (today)}. */
function eppPylSetup(): array
{
    [$site] = eppAcSite();
    return [
        'types' => eppObSundryTypes(), 'site' => $site,
        'from' => date('Y-m-01'), 'to' => date('Y-m-d'),
    ];
}

/** The type's parties at the site: [{value, label}]. */
function eppPylParties(string $type): array
{
    [$site] = eppAcSite();
    return in_array($type, array_column(eppObSundryTypes(), 'value'), true) ? eppObParties($site, $type) : [];
}

/** A YYYY-MM-DD or DD-Mon-YYYY / DD-Mon-YY date (any case) as YYYY-MM-DD, or '' when it isn't one. */
function eppPylDate(string $s): string
{
    $s = trim($s);
    foreach (['Y-m-d', 'd-M-Y', 'd-M-y'] as $f) {
        $d = DateTime::createFromFormat("!{$f}", $s);
        // Round trip, so 31-Feb or 5-Nov-2026x isn't taken (the day may be typed without its leading zero).
        if ($d && (strcasecmp($d->format($f), $s) === 0 || strcasecmp($d->format(str_replace('d', 'j', $f)), $s) === 0)) {
            return $d->format('Y-m-d');
        }
    }
    return '';
}

/**
 * The filters as SQL: [where, binds]. $in: type, code, from, to (YYYY-MM-DD), search, cols (the keys to search in).
 * Errors stop with a 400.
 */
function eppPylWhere(array $in): array
{
    $type = eppPylT($in['type'] ?? '');
    $code = eppPylT($in['code'] ?? '');
    $from = eppPylDate((string)($in['from'] ?? ''));
    $to = eppPylDate((string)($in['to'] ?? ''));
    $e = [];
    if ($type === '' || !in_array($type, array_column(eppObSundryTypes(), 'value'), true)) {
        $e['type'] = "Please select the sundry type.";
    }
    if ($code === '') {
        $e['code'] = "Please select the sundry name.";
    }
    if ($from === '') {
        $e['from'] = "Please enter the from date.";
    }
    if ($to === '') {
        $e['to'] = "Please enter the to date.";
    } elseif ($from !== '' && $to < $from) {
        $e['to'] = "The to date can't be before the from date.";
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }
    $where = ["TRIM(a.SUNDRY_TYPE) = :p_type", "a.SUNDRY_CODE = :p_code",
              "a.TRAN_DATE >= TO_DATE(:p_from, 'YYYY-MM-DD')", "a.TRAN_DATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1"];
    $b = [':p_type' => $type, ':p_code' => $code, ':p_from' => $from, ':p_to' => $to];
    $q = mb_strtoupper(eppPylT($in['search'] ?? ''));
    if ($q !== '') {
        // cols: the keys, comma-separated ('' = none ticked); every column when not sent.
        $asked = $in['cols'] ?? array_keys(EPP_PYL_COLS);
        $asked = is_array($asked) ? $asked : array_filter(array_map('trim', explode(',', (string)$asked)), 'strlen');
        $cols = array_values(array_intersect($asked, array_keys(EPP_PYL_COLS)));
        $or = [];
        $date = eppPylDate($q);
        foreach ($cols as $k) {
            [$sql, $kind] = EPP_PYL_COLS[$k];
            if ($kind === 'date') {
                if ($date !== '') {
                    $or[] = "TRUNC({$sql}) = TO_DATE(:p_qd, 'YYYY-MM-DD')";
                }
            } elseif ($kind === 'num') {
                $or[] = "TO_CHAR({$sql}) LIKE :p_ql";
            } else {
                $or[] = "UPPER({$sql}) LIKE :p_ql";
            }
        }
        // Nothing to look in (no column ticked, or only dates and no date typed): no row matches.
        $where[] = $or ? '(' . implode(' OR ', $or) . ')' : '1 = 0';
        if ($or && str_contains(implode(' ', $or), ':p_ql')) {
            $b[':p_ql'] = '%' . $q . '%';
        }
        if ($or && str_contains(implode(' ', $or), ':p_qd')) {
            $b[':p_qd'] = $date;
        }
    }
    return ['WHERE ' . implode(' AND ', $where), $b];
}

/** ORDER BY for the sort asked (a column key, 1 | -1); by date then ID otherwise. */
function eppPylOrder(string $field, int $dir): string
{
    $d = $dir < 0 ? 'DESC' : 'ASC';
    return isset(EPP_PYL_COLS[$field]) ? EPP_PYL_COLS[$field][0] . " {$d} NULLS LAST, a.ID, b.VOUCH_NO" : "a.TRAN_DATE, a.ID, b.VOUCH_NO";
}

function eppPylSelect(): string
{
    return "SELECT TO_CHAR(a.ID) AS ID, a.TRAN_ID, TO_CHAR(a.TRAN_DATE, 'DD-Mon-YYYY') AS TRAN_DATE,
                   TO_CHAR(a.NET_AMT, 'FM9999999999990.00') AS PAY_AMT, TO_CHAR(b.NET_AMT, 'FM9999999999990.00') AS DEB_AMT,
                   c.REF_NO, TO_CHAR(c.REF_DATE, 'DD-Mon-YYYY') AS REF_DATE, c.BILL_NO,
                   TO_CHAR(c.BILL_DATE, 'DD-Mon-YYYY') AS BILL_DATE, TO_CHAR(c.DUE_DATE, 'DD-Mon-YYYY') AS DUE_DATE,
                   b.VOUCH_NO";
}

function eppPylRow(array $r): array
{
    return [
        'key'      => eppPylT($r['TRAN_ID']) . '|' . eppPylT($r['VOUCH_NO']) . '|' . eppPylT($r['RN'] ?? ''),
        'id'       => eppPylT($r['ID']),
        'tranId'   => eppPylT($r['TRAN_ID']),
        'tranDate' => eppPylT($r['TRAN_DATE']),
        'payAmt'   => eppPylT($r['PAY_AMT']),
        'debAmt'   => eppPylT($r['DEB_AMT']),
        'refNo'    => eppPylT($r['REF_NO']),
        'refDate'  => eppPylT($r['REF_DATE']),
        'billNo'   => eppPylT($r['BILL_NO']),
        'billDate' => eppPylT($r['BILL_DATE']),
        'dueDate'  => eppPylT($r['DUE_DATE']),
    ];
}

/**
 * One page: {rows, total (rows of the search), vouchers, payAmt (the vouchers' net, each once), debAmt}.
 * $in as eppPylWhere + first, rows (page size, at most 100), sortField, sortOrder.
 */
function eppPylPage(array $in): array
{
    [$where, $b] = eppPylWhere($in);
    $first = max(0, (int)($in['first'] ?? 0));
    $size = min(100, max(1, (int)($in['rows'] ?? 25)));
    $order = eppPylOrder((string)($in['sortField'] ?? ''), (int)($in['sortOrder'] ?? 1));
    $sum = multiRec(
        "SELECT COUNT(1) AS N, COUNT(DISTINCT a.TRAN_ID) AS V, TO_CHAR(NVL(SUM(b.NET_AMT), 0), 'FM9999999999990.00') AS DEB,
                TO_CHAR(NVL((SELECT SUM(p.NET_AMT) FROM BCS_MISC_PAYMENT p WHERE p.TRAN_ID IN
                    (SELECT a.TRAN_ID " . EPP_PYL_FROM . " {$where})), 0), 'FM9999999999990.00') AS PAY
           " . EPP_PYL_FROM . " {$where}",
        $b
    )[0] ?? ['N' => 0, 'V' => 0, 'DEB' => '0.00', 'PAY' => '0.00'];
    $b2 = $b + [':p_last' => $first + $size, ':p_first' => $first + 1];
    $rows = multiRec(
        "SELECT * FROM (SELECT q.*, ROWNUM AS RN FROM (" . eppPylSelect() . " " . EPP_PYL_FROM . " {$where} ORDER BY {$order}) q
                         WHERE ROWNUM <= :p_last)
          WHERE RN >= :p_first",
        $b2
    ) ?: [];
    return [
        'rows' => array_map('eppPylRow', $rows), 'total' => (int)$sum['N'], 'vouchers' => (int)$sum['V'],
        'payAmt' => eppPylT($sum['PAY']), 'debAmt' => eppPylT($sum['DEB']),
    ];
}

/** Every row of the search (at most EPP_PYL_EXPORT_MAX) for the Excel file. */
function eppPylAll(array $in): array
{
    [$where, $b] = eppPylWhere($in);
    $order = eppPylOrder((string)($in['sortField'] ?? ''), (int)($in['sortOrder'] ?? 1));
    $b[':p_max'] = EPP_PYL_EXPORT_MAX;
    return array_map('eppPylRow', multiRec(
        "SELECT * FROM (" . eppPylSelect() . " " . EPP_PYL_FROM . " {$where} ORDER BY {$order}) WHERE ROWNUM <= :p_max",
        $b
    ) ?: []);
}
