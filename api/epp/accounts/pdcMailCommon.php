<?php
/*
 * EPP > Accounts > Transaction Setup > PDC Mail (old pdcmail.php, pdcmail_format.php and
 * pdc_sv.php?sendMailData): the chosen site's PDC customers of a type (Stockiest / Super
 * Stockiest / Institution) with what is due from them, and the cheque deposit intimation mail
 * (two templates) with their receivable ageing as PDF.
 *
 * Period, from today (as before): on the 1st-10th the as-on date is the 10th and the overdue
 * cut-off the last day of last month; on the 11th-20th the 20th and the 10th; from the 21st the
 * month end and the 20th. The "dispatches between" period of the mail starts the day after the
 * cut-off before that (the 20th of last month, the month end, the 10th).
 *
 * Per customer, as before:
 *   - Overdue: receivables due up to the cut-off; Due: due after it up to the as-on date (each
 *     less what was adjusted up to the as-on date; credit notes and advances count minus);
 *   - Receipt: confirmed receipts at the site in the period, less dishonours;
 *   - Discount: 0 (the old page never worked it out; the mail says Rs. 0.00 as before);
 *   - Cheque No: its active, non-security cheques at the site (shown only, as before);
 *   - mailed on: the days it was mailed in the period.
 *
 * GET_RECEIVABLE_ADJ_AMT(tran, ref, as-on) is the stored ADJ_AMT less what was adjusted after
 * the as-on date, so it is called only for receivables a later document refers to (the same
 * shortcut as Outstanding Remark); for all others it equals ABS(NVL(ADJ_AMT, 0)).
 *
 * Send Mail: for each ticked customer with an e-mail address, its ageing PDF is made, the mail
 * logged in BCS_CUST_PDC_MAIL and queued in BCS_MAILBOX_EPP ("Cheque Deposit Intimation"), to
 * its e-mail with its sundry e-mails (BCS_SUNDRY_EMAIL) in copy. Customers without an e-mail
 * address are skipped (as before) and counted. Only when EPP_PDC_MAIL=1 in .env: the mail
 * sender (old mailbox_scheduler.php) reads attachments from the old EPP folder and can't see
 * these files yet, so it would send the mail without the statement.
 *
 * Changes to the old page: the amounts are worked out again on the server when mailing (not
 * taken from the page); the mailed-on days include the as-on date itself; the Collection
 * Report numbers its rows 1, 2, 3 (the old one printed 120, 220, ...) and counts the cheques
 * at this site only.
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/tranSetupCommon.php";
require_once __DIR__ . "/../../config/path.php"; // DOCUMENT_ROOT, documentRootPath()

const EPP_PDCM_PROC = 'pdcmail.php';
const EPP_PDCM_SCREEN = 'PDC Mail';
const EPP_PDCM_TYPES = [['value' => 'T', 'label' => 'Stockiest'], ['value' => 'S', 'label' => 'Super Stockiest'], ['value' => 'I', 'label' => 'Institution']];
const EPP_PDCM_TEMPLATES = [['value' => '1', 'label' => '3/13/23'], ['value' => '2', 'label' => '7/17/27']];
const EPP_PDCM_DIR = 'uploads/epp/pdc_mail';
const EPP_PDCM_MAIL_DESCR = 'Cheque Deposit Intimation';
const EPP_PDCM_AGEING = [30, 60, 90, 120]; // the report's day ranges, as before

/** 'edit' or stops. */
function eppPdcmAccess(string $empCode): string
{
    return eppItemAccess($empCode, EPP_PDCM_PROC, EPP_PDCM_SCREEN, null, true);
}

function eppPdcmMailOn(): bool
{
    return ($_ENV['EPP_PDC_MAIL'] ?? '') === '1';
}

/** The chosen type, or a 400. */
function eppPdcmType($value): string
{
    $type = strtoupper(trim((string)$value));
    if (!in_array($type, array_column(EPP_PDCM_TYPES, 'value'), true)) {
        eppTsErrors(['type' => "Please select the customer type."]);
    }
    return $type;
}

/** "21" -> "21st", as Oracle's 'ddth'. */
function eppPdcmTh(DateTimeImmutable $d): string
{
    return $d->format('d') . $d->format('S');
}

/**
 * The period from today: asOn / cutoff / invFrom (YYYY-MM-DD), their d-M-Y texts, and the
 * mail's texts (asOnMail "31st Dec, 2026", dispatch "11th - 20th Dec, 2026").
 */
function eppPdcmPeriod(): array
{
    $today = new DateTimeImmutable('today');
    $day = (int)$today->format('j');
    $first = $today->modify('first day of this month');
    $prevEnd = $first->modify('-1 day');
    $on = fn(DateTimeImmutable $m, int $d) => $m->setDate((int)$m->format('Y'), (int)$m->format('n'), $d);
    if ($day <= 10) {
        [$asOn, $cutoff, $inv] = [$on($first, 10), $prevEnd, $on($prevEnd, 20)];
    } elseif ($day <= 20) {
        [$asOn, $cutoff, $inv] = [$on($first, 20), $on($first, 10), $prevEnd];
    } else {
        [$asOn, $cutoff, $inv] = [$today->modify('last day of this month'), $on($first, 20), $on($first, 10)];
    }
    return [
        'asOn'       => $asOn->format('Y-m-d'),
        'cutoff'     => $cutoff->format('Y-m-d'),
        'invFrom'    => $inv->format('Y-m-d'),
        'asOnText'   => $asOn->format('d-M-Y'),
        'cutoffText' => $cutoff->format('d-M-Y'),
        'fromText'   => $cutoff->modify('+1 day')->format('d'),
        'asOnMail'   => eppPdcmTh($asOn) . $asOn->format(' M, Y'),
        'dispatch'   => eppPdcmTh($inv->modify('+1 day')) . ' - ' . eppPdcmTh($cutoff) . $cutoff->format(' M, Y'),
    ];
}

/** Receivables referred to by a document dated after the as-on date (bind :p_dt). */
const EPP_PDCM_LATER = "WITH fut AS (
        SELECT a.ref_no AS k FROM bcs_receivables_adj a JOIN bcs_so_invoice i ON a.ref_no_adj = i.invoice_id
         WHERE a.ref_ser = 'MDRCRC' AND a.ref_ser_adj = 'S-INV' AND i.tran_date > TO_DATE(:p_dt, 'YYYY-MM-DD')
        UNION SELECT c.ref_no FROM bcs_receipt b JOIN bcs_receipt_details c ON c.tran_id = b.tran_id
         WHERE b.confirmed = 'Y' AND b.tran_date > TO_DATE(:p_dt, 'YYYY-MM-DD')
        UNION SELECT e.ref_no FROM bcs_receipt_dishnr d JOIN bcs_receipt_dishnr_det e ON e.tran_id = d.tran_id
         WHERE d.confirmed = 'Y' AND d.tran_date > TO_DATE(:p_dt, 'YYYY-MM-DD')
        UNION SELECT c.vouch_no FROM bcs_misc_payment b JOIN bcs_misc_payment_det c ON c.tran_id = b.tran_id
         WHERE b.confirmed = 'Y' AND b.tran_date > TO_DATE(:p_dt, 'YYYY-MM-DD')
        UNION SELECT a.vouch_no FROM bcs_journal_adj a JOIN bcs_journal j ON j.tran_id = a.tran_id AND j.confirmed = 'Y'
         WHERE j.tran_date > TO_DATE(:p_dt, 'YYYY-MM-DD')
    )";

/**
 * The receivables of the customers (subquery $custSql) at the site, as the old report took them
 * (open as on :p_dt, or dated from it on), adjusted as on :p_dt. $extra = more columns.
 */
function eppPdcmReceivablesSql(string $custSql, string $extra = ''): string
{
    return "SELECT DISTINCT r.cust_code, r.tran_id, r.ref_no, r.ref_date, r.due_date, r.item_ser, r.ref_ser_org AS tran_ser,
                   r.stat_date, r.tran_date, ROUND(r.tot_amt, 2) AS tot_amt,
                   ROUND(CASE WHEN r.tran_id IN (SELECT k FROM fut) OR r.ref_no IN (SELECT k FROM fut)
                              THEN get_receivable_adj_amt(r.tran_id, r.ref_no, TO_DATE(:p_dt, 'YYYY-MM-DD'), 2)
                              ELSE ABS(NVL(r.adj_amt, 0)) END, 2) AS adj_amt,
                   i.lr_no, i.lr_date{$extra}
              FROM bcs_receivables r LEFT JOIN bcs_so_invoice i ON i.invoice_id = r.ref_no
             WHERE r.site_code = :p_site AND r.cust_code IN ({$custSql})
               AND ((NVL(r.stat_date, r.ref_date) <= TO_DATE(:p_dt, 'YYYY-MM-DD') AND ABS(r.tot_amt) <> ABS(NVL(r.adj_amt, 0)))
                    OR NVL(r.stat_date, r.ref_date) >= TO_DATE(:p_dt, 'YYYY-MM-DD'))";
}

/** The site's PDC customers of the type ($only = these codes): [subquery, binds]. */
function eppPdcmCustSql(string $site, string $type, array $only = []): array
{
    $binds = [':p_site' => $site, ':p_type' => $type];
    $sql = "SELECT c.cust_code FROM bcs_customer c JOIN bcs_site_customer s ON s.cust_code = c.cust_code
             WHERE s.pdc_appl = 'Y' AND s.site_code = :p_site AND c.cust_type = :p_type";
    if ($only) {
        $names = [];
        foreach (array_values($only) as $i => $code) {
            $names[] = ":p_c{$i}";
            $binds[":p_c{$i}"] = (string)$code;
        }
        $sql .= " AND c.cust_code IN (" . implode(', ', $names) . ")";
    }
    return [$sql, $binds];
}

/** A number as the old page showed it ("-364.00"). */
function eppPdcmAmt($n): string
{
    return number_format((float)$n, 2, '.', '');
}

/**
 * The customers with their amounts: [{code, name, email, cc[], city, contact, phone, tele,
 * state, overdue, due, receipt, total, discount, cheques[], mailedOn[]}], by name.
 */
function eppPdcmRows(string $site, string $type, array $period, array $only = []): array
{
    [$custSql, $cb] = eppPdcmCustSql($site, $type, $only);
    $customers = multiRec(
        "SELECT TRIM(c.cust_code) AS CODE, c.cust_name, TRIM(c.email_addr) AS EMAIL, c.city, c.cont_pers,
                NVL(c.cont_pers_tele1, c.cont_pers_tele2) AS CONTNO, c.tele1, c.tele2, c.tele3, c.state_code
           FROM bcs_customer c WHERE c.cust_code IN ({$custSql}) ORDER BY c.cust_name, c.cust_code",
        $cb
    ) ?: [];
    if (!$customers) {
        return [];
    }

    $dates = [':p_dt' => $period['asOn'], ':p_od' => $period['cutoff']];
    $amounts = [];
    foreach (multiRec(
        EPP_PDCM_LATER . "
        SELECT TRIM(cust_code) AS CODE,
               SUM(CASE WHEN due_date <= TO_DATE(:p_od, 'YYYY-MM-DD') THEN sgn * (tot_amt - NVL(adj_amt, 0)) END) AS OVOS,
               SUM(CASE WHEN due_date BETWEEN TO_DATE(:p_od, 'YYYY-MM-DD') + 1 AND TO_DATE(:p_dt, 'YYYY-MM-DD')
                        THEN sgn * (tot_amt - NVL(adj_amt, 0)) END) AS DUOS
          FROM (SELECT x.*, DECODE(x.tran_ser, 'MDRCRC', -1, 'CRNRCP', -1, 'R-ADV', -1, 1) AS sgn
                  FROM (" . eppPdcmReceivablesSql($custSql) . ") x)
         WHERE due_date <= TO_DATE(:p_dt, 'YYYY-MM-DD') AND ABS(tot_amt) <> ABS(NVL(adj_amt, 0))
         GROUP BY cust_code",
        $cb + $dates
    ) ?: [] as $r) {
        $amounts[$r['CODE']] = [(float)($r['OVOS'] ?? 0), (float)($r['DUOS'] ?? 0)];
    }

    $period2 = "BETWEEN TO_DATE(:p_od, 'YYYY-MM-DD') + 1 AND TO_DATE(:p_dt, 'YYYY-MM-DD')";
    $sum = function (string $sql) use ($cb, $dates): array {
        $out = [];
        foreach (multiRec($sql, $cb + $dates) ?: [] as $r) {
            $out[$r['CODE']] = (float)($r['AMT'] ?? 0);
        }
        return $out;
    };
    $receipts = $sum(
        "SELECT TRIM(b.cust_code) AS CODE, SUM(c.rcp_amt) AS AMT FROM bcs_receipt b JOIN bcs_receipt_details c ON c.tran_id = b.tran_id
          WHERE b.confirmed = 'Y' AND b.site_code = :p_site AND b.cust_code IN ({$custSql}) AND b.tran_date {$period2}
          GROUP BY b.cust_code"
    );
    $dishonours = $sum(
        "SELECT TRIM(d.cust_code) AS CODE, SUM(ABS(e.rcp_amt)) AS AMT FROM bcs_receipt_dishnr d JOIN bcs_receipt_dishnr_det e ON e.tran_id = d.tran_id
          WHERE d.confirmed = 'Y' AND d.site_code = :p_site AND d.cust_code IN ({$custSql}) AND d.tran_date {$period2}
          GROUP BY d.cust_code"
    );

    $mailed = [];
    foreach (multiRec(
        "SELECT TRIM(cust_code) AS CODE, TO_CHAR(TRUNC(mail_date), 'DD-Mon') AS D
           FROM bcs_cust_pdc_mail WHERE cust_code IN ({$custSql})
            AND mail_date >= TO_DATE(:p_od, 'YYYY-MM-DD') + 1 AND mail_date < TO_DATE(:p_dt, 'YYYY-MM-DD') + 1
          GROUP BY cust_code, TRUNC(mail_date) ORDER BY TRUNC(mail_date)",
        $cb + $dates
    ) ?: [] as $r) {
        $mailed[$r['CODE']][] = (string)$r['D'];
    }

    $cc = [];
    foreach (multiRec(
        "SELECT TRIM(sundry_code) AS CODE, email_id FROM bcs_sundry_email WHERE sundry_type = 'C' AND sundry_code IN ({$custSql}) ORDER BY id",
        $cb
    ) ?: [] as $r) {
        foreach (explode(',', (string)$r['EMAIL_ID']) as $e) {
            if (trim($e) !== '') {
                $cc[$r['CODE']][] = trim($e);
            }
        }
    }

    $cheques = [];
    foreach (multiRec(
        "SELECT TRIM(cust_code) AS CODE, bank_name || ', CHQ NO : ' || ref_no AS D FROM bcs_cust_pdc
          WHERE cust_code IN ({$custSql}) AND site_code = :p_site AND status = 'A' AND sec_flag IS NULL ORDER BY id",
        $cb
    ) ?: [] as $r) {
        $cheques[$r['CODE']][] = trim((string)$r['D']);
    }

    $t = fn($v) => trim((string)($v ?? ''));
    return array_map(function ($c) use ($amounts, $receipts, $dishonours, $mailed, $cc, $cheques, $t) {
        $code = $c['CODE'];
        [$over, $due] = $amounts[$code] ?? [0.0, 0.0];
        $over = round($over, 2);
        $due = round($due, 2);
        return [
            'code'     => $code,
            'name'     => $t($c['CUST_NAME']),
            'email'    => $t($c['EMAIL']),
            'cc'       => array_values(array_unique($cc[$code] ?? [])),
            'city'     => $t($c['CITY']),
            'contact'  => $t($c['CONT_PERS']),
            'phone'    => $t($c['CONTNO']),
            'tele'     => implode(', ', array_filter([$t($c['TELE1']), $t($c['TELE2']), $t($c['TELE3'])], 'strlen')),
            'state'    => $t($c['STATE_CODE']),
            'overdue'  => eppPdcmAmt($over),
            'due'      => eppPdcmAmt($due),
            'receipt'  => eppPdcmAmt(($receipts[$code] ?? 0) - ($dishonours[$code] ?? 0)),
            'total'    => eppPdcmAmt($over + $due),
            'discount' => eppPdcmAmt(0),
            'cheques'  => $cheques[$code] ?? [],
            'mailedOn' => $mailed[$code] ?? [],
        ];
    }, $customers);
}

/** The rows for the page (without the contact fields the page doesn't show). */
function eppPdcmPageRows(array $rows): array
{
    return array_map(fn($r) => array_diff_key($r, array_flip(['city', 'contact', 'phone', 'tele', 'state'])), $rows);
}

/** "A M DISTRIBUTOR" -> "A M Distributor". */
function eppPdcmTitle(string $s): string
{
    return ucwords(mb_strtolower($s));
}

/**
 * The mail of a template for a customer row: [subject, paragraphs]. A paragraph's lines are
 * separated by "\n". Same text as before.
 */
function eppPdcmCompose(string $template, string $type, array $row, array $period): array
{
    $name = eppPdcmTitle($row['name']);
    $address = "To : {$name}, " . eppPdcmTitle($row['city']) . "\n"
        . "Contact Person : " . ($row['contact'] !== '' ? eppPdcmTitle($row['contact']) : '{not updated}') . "\n"
        . "Cell : " . ($row['phone'] !== '' ? $row['phone'] : '{not updated}') . "    Email : " . ($row['email'] !== '' ? $row['email'] : '{not updated}');
    $total = eppPdcmAmt((float)$row['due'] + (float)$row['overdue']);
    $sign = "Regards,\nDistribution Manager\nShree Dhootapapeshwar Limited";
    $note = "Note: This is a system generated Email, please do not reply to it. It is also subject to E & O.E.";
    $stockist = $type === 'T';

    if ($template === '2') {
        return [
            "Deposit of Cheque on {$period['asOnMail']} - {$name}",
            array_merge(
                ["Kind Attention :", $address,
                 "As per our prior intimation, on {$period['asOnMail']} we would be depositing a cheque of Rs. {$total} against collectible outstandings. Kindly note the same and ensure due discharge of your liability and oblige."],
                $stockist ? ["Cash Discount if applicable will be adjusted in next invoice as per norm."] : [],
                ["Best Wishes,", $sign, $note]
            ),
        ];
    }
    return [
        "Collection of Outstanding for the Goods Dispatched / Door Delivery for period {$period['dispatch']} & Prior dues - {$name}",
        array_merge(
            [$address, "Sir,",
             "As per our Bill wise outstanding statement with ageing (enclosed) the value of sales collectible from you on {$period['asOnMail']} is Rs. {$row['due']} (a) for dispatches between {$period['dispatch']}.",
             "Further to above, we notice a prior period outstanding of amount overdue of Rs. {$row['overdue']} (b) and thereby total dues are Rs. {$total} (a+b).",
             "By Policy we would deposit a cheque in hand with us for the amount on {$period['asOnMail']} for Rs. {$total}."],
            $stockist ? [
                "This timely payment would enable you to receive a Cash Discount of Rs. {$row['discount']} being 2% on value on timely payment for sales between {$period['dispatch']}.",
                "Please note your Cash Discount will be adjusted auto in you Next Invoice if the Payment of the said Invoice is done fully on or before Due Date.",
            ] : [],
            ["You are kindly request to note the same.", "Best Wishes,", $sign, $note,
             "Enclosed: Your Bill wise Outstanding Statement as on date, subject to errors & omissions expected"]
        ),
    ];
}

/** The paragraphs as the mail's HTML. */
function eppPdcmHtml(array $paras): string
{
    return implode("<br><br>\n", array_map(
        fn($p) => nl2br(htmlspecialchars($p, ENT_QUOTES, 'UTF-8'), false),
        $paras
    )) . "<br>";
}

/** The site's company name. */
function eppPdcmCompany(string $fin): string
{
    return trim((string)(multiRec("SELECT DESCR FROM BCS_FINENT WHERE TRIM(FIN_ENTITY) = :p_fe", [':p_fe' => $fin])[0]['DESCR'] ?? ''));
}

/**
 * Receivable ageing details (old reports/account.php rep_receivable_ageing, by due date, ranges
 * 30/60/90/120, receivables not yet due left out) of the customers as on $asOn:
 * CUST_CODE => [name, lines [{doc, ser, date, due, series, lrNo, lrDate, days, b[5], undelivered, divsn}], net].
 */
function eppPdcmAgeing(string $site, string $type, array $custs, string $asOn): array
{
    [$custSql, $cb] = eppPdcmCustSql($site, $type, $custs);
    return eppPdcmAgeingFor($custSql, $cb, $asOn);
}

/**
 * The same for the customers of a subquery ($custSql, with its binds; it binds :p_site, the
 * site of the receivables). Also used by Balance Confirmation Mail.
 */
function eppPdcmAgeingFor(string $custSql, array $cb, string $asOn): array
{
    $rows = multiRec(
        EPP_PDCM_LATER . "
        SELECT TRIM(x.cust_code) AS CODE, x.tran_id, x.ref_no, x.tran_ser, x.item_ser, x.divsn, x.tot_amt, x.adj_amt, x.lr_no,
               TO_CHAR(x.ref_date, 'DD-Mon-YYYY') AS REF_DT, TO_CHAR(x.due_date, 'DD-Mon-YYYY') AS DUE_DT,
               TO_CHAR(x.lr_date, 'DD-Mon-YYYY') AS LR_DT, TO_DATE(:p_dt, 'YYYY-MM-DD') - TRUNC(x.due_date) AS DAYS,
               CASE WHEN x.dlv_date IS NULL THEN 'N' ELSE 'Y' END AS DELIVERED, c.cust_name
          FROM (" . eppPdcmReceivablesSql($custSql, ", NVL(r.divsn, 'SDL') AS divsn, i.dlv_date") . ") x
          JOIN bcs_customer c ON c.cust_code = x.cust_code
         WHERE x.tran_date <= TO_DATE(:p_dt, 'YYYY-MM-DD') AND ABS(x.tot_amt) <> ABS(NVL(x.adj_amt, 0))
         ORDER BY x.cust_code, x.ref_no, x.due_date",
        $cb + [':p_dt' => $asOn]
    ) ?: [];

    [$c0, $c1, $c2, $c3] = EPP_PDCM_AGEING;
    $out = [];
    $seen = [];
    foreach ($rows as $r) {
        $days = (int)($r['DAYS'] ?? 0);
        if ($days < 0) {
            continue;
        }
        $code = $r['CODE'];
        $out[$code] ??= ['name' => trim((string)$r['CUST_NAME']), 'lines' => [], 'net' => 0.0];
        $ser = trim((string)$r['TRAN_SER']);
        $amt = (float)$r['TOT_AMT'] - (float)($r['ADJ_AMT'] ?? 0);
        if (in_array($ser, ['MDRCRC', 'CRNRCP', 'R-ADV'], true)) {
            $amt = -$amt;
        }
        $out[$code]['net'] += $amt;
        $key = $code . '|' . $r['TRAN_ID'];
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $b = [0.0, 0.0, 0.0, 0.0, 0.0];
        $b[$days < $c0 ? 0 : ($days <= $c1 ? 1 : ($days <= $c2 ? 2 : ($days <= $c3 ? 3 : 4)))] = round($amt, 2);
        $out[$code]['lines'][] = [
            'doc' => trim((string)$r['REF_NO']), 'ser' => $ser, 'date' => (string)$r['REF_DT'], 'due' => (string)$r['DUE_DT'],
            'series' => trim((string)$r['ITEM_SER']), 'lrNo' => trim((string)($r['LR_NO'] ?? '')), 'lrDate' => (string)($r['LR_DT'] ?? ''),
            'days' => $days, 'b' => $b, 'undelivered' => ($r['DELIVERED'] === 'N' && $ser === 'S-INV') ? round($amt, 2) : 0.0,
            'divsn' => trim((string)$r['DIVSN']),
        ];
    }
    return $out;
}

const EPP_PDCM_CSS = 'body { font-family: sans-serif; font-size: 8pt; } .head { font-size: 10pt; font-weight: bold; margin-bottom: 4mm; }
    .co { font-size: 12pt; } table.grid { width: 100%; border-collapse: collapse; font-size: 7.5pt; }
    table.grid th, table.grid td { border: 0.2mm solid #000; padding: 1mm; vertical-align: top; } table.grid th { background: #eee; }
    .r { text-align: right; } .c { text-align: center; } .b { font-weight: bold; }';

/** One customer's ageing statement as HTML (for the PDF). */
function eppPdcmAgeingHtml(string $company, string $site, string $code, ?array $a, string $asOnText): string
{
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $n = fn($v) => number_format((float)$v, 2, '.', '');
    [$c0, $c1, $c2, $c3] = EPP_PDCM_AGEING;
    $html = '<div class="head"><div class="co">' . $h($company) . '</div>Site Code : ' . $h($site)
        . '<br>Report Name : Receivable Ageing Details<br>As On Date : ' . $h($asOnText) . '<br>Report By : Due Date</div>'
        . '<table class="grid"><thead><tr>';
    $heads = ['Document' => 8, 'Tran Ser' => 6, 'Date' => 7, 'Due Date' => 7, 'Series' => 4, 'LR No' => 9, 'LR Date' => 7, 'Days' => 4,
        'Doc Amt' => 7, "&lt;{$c0}" => 6, "{$c0}-{$c1}" => 6, ($c1 + 1) . "-{$c2}" => 6, ($c2 + 1) . "-{$c3}" => 6, "&gt;{$c3}" => 6,
        'Unclear Bal' => 6, 'Division' => 5];
    foreach ($heads as $label => $w) {
        $html .= '<th style="width:' . $w . '%">' . $label . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    $name = $a['name'] ?? '';
    if ($name === '') {
        $name = trim((string)(multiRec("SELECT CUST_NAME FROM BCS_CUSTOMER WHERE CUST_CODE = :p_c", [':p_c' => $code])[0]['CUST_NAME'] ?? ''));
    }
    $html .= '<tr><td colspan="8" class="b">Customer Code : ' . $h($code) . ' - ' . $h($name) . '</td><td colspan="3"></td>'
        . '<td colspan="5" class="b">Net Amount : ' . $n($a['net'] ?? 0) . '</td></tr>';
    $sum = [0.0, 0.0, 0.0, 0.0, 0.0];
    $doc = 0.0;
    $und = 0.0;
    foreach ($a['lines'] ?? [] as $l) {
        $amt = array_sum($l['b']);
        $doc += $amt;
        $und += $l['undelivered'];
        foreach ($l['b'] as $i => $v) {
            $sum[$i] += $v;
        }
        $html .= '<tr><td>' . $h($l['doc']) . '</td><td class="c">' . $h($l['ser']) . '</td><td class="c">' . $h($l['date']) . '</td>'
            . '<td class="c">' . $h($l['due']) . '</td><td class="c">' . $h($l['series']) . '</td><td class="c">' . $h($l['lrNo']) . '</td>'
            . '<td class="c">' . $h($l['lrDate']) . '</td><td class="c">' . $l['days'] . '</td><td class="r">' . $n($amt) . '</td>'
            . implode('', array_map(fn($v) => '<td class="r">' . $n($v) . '</td>', $l['b']))
            . '<td class="r">' . $n($l['undelivered']) . '</td><td class="c">' . $h($l['divsn']) . '</td></tr>';
    }
    if (empty($a['lines'])) {
        $html .= '<tr><td colspan="16" class="c">Nothing is due.</td></tr>';
    }
    $html .= '<tr><td colspan="8" class="r b">Total Amount</td><td class="r b">' . $n($doc) . '</td>'
        . implode('', array_map(fn($v) => '<td class="r b">' . $n($v) . '</td>', $sum))
        . '<td class="r b">' . $n($und) . '</td><td></td></tr></tbody></table>';
    return $html;
}

/** A PDF from HTML ('L' = A4 landscape, 'P' = portrait) as a string. */
function eppPdcmPdf(string $html, string $title, string $orientation = 'L'): string
{
    require_once __DIR__ . "/../../../vendor/autoload.php";
    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $mpdf = new \Mpdf\Mpdf([
        'format' => $orientation === 'L' ? 'A4-L' : 'A4', 'margin_left' => 10, 'margin_right' => 6, 'margin_top' => 10,
        'margin_bottom' => 12, 'tempDir' => $tempDir,
    ]);
    $mpdf->SetTitle($title);
    $mpdf->SetFooter($title . '||Page {PAGENO} of {nbpg}');
    $mpdf->WriteHTML(EPP_PDCM_CSS, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    return $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
}

/** Sends a PDF inline and exits. */
function eppPdcmSendPdf(string $pdf, string $file): void
{
    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $file . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}
