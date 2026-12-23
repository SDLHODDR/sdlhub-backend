<?php
/*
 * EPP > Accounts > Transaction Setup > Balance Confirmation Mail (old sundrymail.php,
 * sundrymail_format.php and pdc_sv.php?sendMail): the chosen site's active customers of a type,
 * suppliers of a type or transporters, with their balance as on the chosen date
 * (UTILITY_PROC.GET_SUNDRY_OPBAL, as before), and the audit balance confirmation mail with the
 * party's ageing and ledger as PDF.
 *
 * Green = mailed for this date before (BCS_MAIL_SUNDRYBAL), red = no e-mail address.
 *
 * The mail's year-specific parts (the auditors and who represents them, the reply-by date, the
 * signatory, the copy-to addresses) are typed on the screen, not kept in the code; the subject
 * ("Balance Confirmation of SDL Mar 26 Dated : <party>") and the "as at" dates come from the
 * chosen date, the body is the one old EPP sends now.
 *
 * Attachments, as before: customers - receivable ageing (by due date, items not yet due left
 * out, see pdcMailCommon.php) and customer ledger; suppliers / transporters - payable ageing and
 * their ledger. Ledgers run from the start of the date's financial year to the date (archived GL
 * entries are read only when the year starts before the current GL does).
 *
 * Send Mail: for each ticked party with an e-mail address, its PDFs are made, the mail queued in
 * BCS_MAILBOX_EPP ("Balance Confirmation") and logged in BCS_MAIL_SUNDRYBAL. Only when
 * EPP_BALCONF_MAIL=1 in .env: the mail sender (old mailbox_scheduler.php) reads attachments from
 * the old EPP folder and can't see these files yet.
 *
 * Changes to the old page: the balance mailed is worked out again on the server; transporters
 * are mailed (the old page looked their e-mail up wrongly and skipped them all); the transporter
 * ledger shows the per-reference totals like the other two.
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/pdcMailCommon.php";

const EPP_BCM_PROC = 'sundrymail.php';
const EPP_BCM_SCREEN = 'Balance Confirmation Mail';
const EPP_BCM_DIR = 'uploads/epp/bal_conf';
const EPP_BCM_MAIL_DESCR = 'Balance Confirmation';
const EPP_BCM_KINDS = [
    'C' => ['table' => 'BCS_CUSTOMER', 'site' => 'BCS_SITE_CUSTOMER', 'code' => 'CUST_CODE', 'name' => 'CUST_NAME', 'contact' => 'CONT_PERS',
            'phone' => 'NVL(c.CONT_PERS_TELE1, c.CONT_PERS_TELE2)', 'acct' => 'c.ACCT_CODE_AR', 'sub' => 'c.CUST_TYPE', 'ledger' => 'Customer Ledger'],
    'S' => ['table' => 'BCS_SUPPLIER', 'site' => 'BCS_SITE_SUPPLIER', 'code' => 'SUPP_CODE', 'name' => 'SUPP_NAME', 'contact' => 'CONT_PERS',
            'phone' => 'NVL(c.TELE1, c.TELE2)', 'acct' => 'NULL', 'sub' => 'c.SUPP_TYPE', 'ledger' => 'Supplier Ledger'],
    'T' => ['table' => 'BCS_TRANSPORTER', 'site' => 'BCS_SITE_TRANSPORTER', 'code' => 'TRAN_CODE', 'name' => 'TRAN_NAME', 'contact' => 'CONT_PERSON',
            'phone' => 'NVL(c.TELE1, c.TELE2)', 'acct' => 'c.ACCT_CODE_AP', 'sub' => null, 'ledger' => 'Transporter Ledger'],
];

function eppBcmAccess(string $empCode): string
{
    return eppItemAccess($empCode, EPP_BCM_PROC, EPP_BCM_SCREEN, null, true);
}

function eppBcmMailOn(): bool
{
    return ($_ENV['EPP_BALCONF_MAIL'] ?? '') === '1';
}

/** Sundry types: [{value, label}]. */
function eppBcmTypes(): array
{
    return eppItemOpts(multiRec("SELECT SUNDRY_TYPE AS V, DESCR AS D FROM BCS_SUNDRY_TYPE WHERE SUNDRY_TYPE IN ('C', 'S', 'T') ORDER BY DESCR") ?: []);
}

/** A type's sub types (customer / supplier types in use; transporters: ALL). */
function eppBcmSubTypes(string $type): array
{
    if ($type === 'C') {
        return eppItemOpts(multiRec(
            "SELECT DISTINCT c.CUST_TYPE AS V, t.CUST_DESC AS D FROM BCS_CUSTOMER c JOIN BCS_CUST_TYPE t ON t.CUST_CODE = c.CUST_TYPE ORDER BY 2"
        ) ?: []);
    }
    if ($type === 'S') {
        return eppItemOpts(multiRec(
            "SELECT DISTINCT s.SUPP_TYPE AS V, t.STYP_DESC AS D FROM BCS_SUPPLIER s JOIN BCS_SUPP_TYPES t ON t.STYP_CODE = s.SUPP_TYPE ORDER BY 2"
        ) ?: []);
    }
    return [['value' => 'ALL', 'label' => 'ALL']];
}

/** The search (type, sub, date) checked: [type, sub, date YYYY-MM-DD]; stops with field errors. */
function eppBcmFilter(array $in): array
{
    $type = strtoupper(trim((string)($in['type'] ?? '')));
    $sub = strtoupper(trim((string)($in['sub'] ?? '')));
    $date = eppTsDate($in['date'] ?? '');
    $errors = [];
    if (!isset(EPP_BCM_KINDS[$type])) {
        $errors['type'] = "Please select the sundry type.";
    } elseif (!eppTsIn($sub, eppBcmSubTypes($type))) {
        $errors['sub'] = "Please select the sub type.";
    }
    if (!$date) {
        $errors['date'] = "Please enter the date.";
    }
    eppTsErrors($errors);
    return [$type, $sub, $date];
}

/** The parties of the search ($only = these codes): [subquery of codes, binds]. */
function eppBcmPartySql(string $site, string $type, string $sub, array $only = []): array
{
    $k = EPP_BCM_KINDS[$type];
    $binds = [':p_site' => $site];
    $sql = "SELECT c.{$k['code']} FROM {$k['table']} c JOIN {$k['site']} s ON s.{$k['code']} = c.{$k['code']}
             WHERE c.STATUS = 'A' AND s.SITE_CODE = :p_site";
    if ($k['sub']) {
        $sql .= " AND {$k['sub']} = :p_sub";
        $binds[':p_sub'] = $sub;
    }
    if ($only) {
        $names = [];
        foreach (array_values($only) as $i => $code) {
            $names[] = ":p_c{$i}";
            $binds[":p_c{$i}"] = (string)$code;
        }
        $sql .= " AND c.{$k['code']} IN (" . implode(', ', $names) . ")";
    }
    return [$sql, $binds];
}

/** The parties with their balance as on $date: [{code, name, city, email, contact, phone, balance, mailedOn}], by name. */
function eppBcmRows(string $site, string $type, string $sub, string $date, array $only = []): array
{
    $k = EPP_BCM_KINDS[$type];
    [$partySql, $binds] = eppBcmPartySql($site, $type, $sub, $only);
    $rows = multiRec(
        "SELECT TRIM(c.{$k['code']}) AS CODE, c.{$k['name']} AS NAME, c.CITY, TRIM(c.EMAIL_ADDR) AS EMAIL, c.{$k['contact']} AS CONTACT,
                {$k['phone']} AS PHONE,
                ROUND(UTILITY_PROC.GET_SUNDRY_OPBAL(TO_DATE(:p_dt, 'YYYY-MM-DD'), c.{$k['code']}, :p_type, :p_site, {$k['acct']}), 2) AS BAL
           FROM {$k['table']} c WHERE c.{$k['code']} IN ({$partySql})
          ORDER BY c.{$k['name']}, c.{$k['code']}",
        $binds + [':p_dt' => $date, ':p_type' => $type]
    ) ?: [];
    $mailed = [];
    foreach (multiRec(
        "SELECT TRIM(SUNDRY_CODE) AS CODE, TO_CHAR(MAX(CHG_ON), 'DD-Mon-YYYY') AS D FROM BCS_MAIL_SUNDRYBAL
          WHERE SUNDRY_TYPE = :p_type AND MAIL_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD') GROUP BY SUNDRY_CODE",
        [':p_type' => $type, ':p_dt' => $date]
    ) ?: [] as $m) {
        $mailed[$m['CODE']] = (string)$m['D'];
    }
    $t = fn($v) => trim((string)($v ?? ''));
    return array_map(fn($r) => [
        'code'     => $r['CODE'],
        'name'     => $t($r['NAME']),
        'city'     => $t($r['CITY']),
        'email'    => $t($r['EMAIL']),
        'contact'  => $t($r['CONTACT']),
        'phone'    => $t($r['PHONE']),
        'balance'  => eppPdcmAmt($r['BAL'] ?? 0),
        'mailedOn' => $mailed[$r['CODE']] ?? '',
    ], $rows);
}

/** The rows for the page (without the contact fields). */
function eppBcmPageRows(array $rows): array
{
    return array_map(fn($r) => array_diff_key($r, array_flip(['contact', 'phone'])), $rows);
}

/** The mail's typed parts checked: {auditor, represented, replyBy, signatory, cc[]}; stops with field errors. */
function eppBcmDetails($in): array
{
    $in = is_array($in) ? $in : [];
    $errors = [];
    $auditor = eppTsText($errors, 'auditor', $in['auditor'] ?? '', 'the auditors', 150, true, false);
    $represented = eppTsText($errors, 'represented', $in['represented'] ?? '', 'who represents the auditors', 200, true, false);
    $signatory = eppTsText($errors, 'signatory', $in['signatory'] ?? '', 'the signatory', 100, true, false);
    $replyBy = eppTsDate($in['replyBy'] ?? '');
    if (!$replyBy) {
        $errors['replyBy'] = "Please enter the reply-by date.";
    }
    $cc = [];
    foreach (preg_split('/[\s,;]+/', (string)($in['cc'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $e) {
        if (!filter_var($e, FILTER_VALIDATE_EMAIL)) {
            $errors['cc'] = "\"{$e}\" isn't an e-mail address.";
            break;
        }
        $cc[] = strtolower($e);
    }
    $cc = array_values(array_unique($cc));
    if (strlen(implode(',', $cc)) > 1000) {
        $errors['cc'] = "Too many copy-to addresses.";
    }
    eppTsErrors($errors);
    return ['auditor' => $auditor, 'represented' => $represented, 'replyBy' => $replyBy, 'signatory' => $signatory, 'cc' => $cc];
}

/**
 * The mail for a party row: [subject, paragraphs]. Paragraph lines are separated by "\n";
 * **text** is bold. The body old EPP sends now.
 */
function eppBcmCompose(array $row, string $date, array $d, string $fin): array
{
    $at = new DateTimeImmutable($date);
    $reply = new DateTimeImmutable($d['replyBy']);
    $name = eppPdcmTitle($row['name']);
    $or = fn(string $v) => $v !== '' ? $v : '{not updated}';
    $clean = fn(string $v) => str_replace('**', '', $v);
    return [
        "Balance Confirmation of {$fin} " . $at->format('M y') . " Dated : {$name}",
        [
            "To : {$name}, " . eppPdcmTitle($row['city']) . "\n"
                . "Contact Person : " . $or($row['contact'] !== '' ? eppPdcmTitle($row['contact']) : '') . "\n"
                . "Cell : " . $or($row['phone']) . "    Email : " . $or($row['email']) . "\n"
                . "Date : " . date('d-M-Y'),
            "Dear Sir,\nIn connection with the Statutory Audit of our accounts and in the application of the national auditing standards of our auditors **"
                . $clean($d['auditor']) . "** represented by **" . $clean($d['represented'])
                . "** require a detailed statement of the amounts receivables from you as recorded in your books as at " . $at->format('F j, Y') . ".",
            "At this date " . eppPdcmTh($at) . $at->format(' M, Y') . ", the balance of your account in our books was the following:\nBalance Rs. {$row['balance']}/-",
            "We would like to be precise that this request is only addressed in order to check our accounts in connection with our annual audit.",
            "In case, we dont receive your confirmation of statement by " . eppPdcmTh($reply) . $reply->format(' M, Y') . " the BALANCE shown above will be taken as CONFIRMED.",
            "If need be, your disagreement with your additional comments. We would appreciate it if you would respond to this request at the earliest.",
            "Thank you in advance for your cooperation,",
            "Yours faithfully,",
            "Signature,\n" . $d['signatory'],
            "Enclosed: - Copy of Party Ledger as at " . $at->format('F jS, Y'),
            "1. We agree with our statement of account (Yes / No)\n2. Additional Comments",
            "Note: This is a system generated Email, please do not reply to it. It is also subject to E & O.E.",
        ],
    ];
}

/** The paragraphs as the mail's HTML (**text** bold). */
function eppBcmHtml(array $paras): string
{
    return implode("<br><br>\n", array_map(function ($p) {
        $html = nl2br(htmlspecialchars($p, ENT_QUOTES, 'UTF-8'), false);
        return preg_replace('/\*\*(.+?)\*\*/s', '<b>$1</b>', $html);
    }, $paras)) . "<br>";
}

/** The financial year start of a date (YYYY-MM-DD), or ''. */
function eppBcmYearStart(string $date): string
{
    return (string)(multiRec(
        "SELECT TO_CHAR(FR_DATE, 'YYYY-MM-DD') AS F FROM BCS_ACCT_PERIOD WHERE TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN FR_DATE AND TO_DATE",
        [':p_dt' => $date]
    )[0]['F'] ?? '');
}

/** The default date: the day before the chosen EPP year starts. */
function eppBcmDefaultDate(): string
{
    $year = trim((string)($_SESSION['epp_context']['year'] ?? ''));
    $from = $year !== '' ? (string)(multiRec(
        "SELECT TO_CHAR(FR_DATE - 1, 'YYYY-MM-DD') AS F FROM BCS_ACCT_PERIOD WHERE CODE = :p_y",
        [':p_y' => $year]
    )[0]['F'] ?? '') : '';
    return $from !== '' ? $from : date('Y-m-d');
}

/** The GL view for a ledger starting on $from: the archived entries too when it starts before the current GL. */
function eppBcmGlView(string $from): string
{
    static $first = null;
    $first ??= (string)(multiRec("SELECT TO_CHAR(MIN(TRAN_DATE), 'YYYY-MM-DD') AS D FROM BCS_GL_TRACE")[0]['D'] ?? '');
    return ($first !== '' && $from < $first) ? 'VW_GL_TRACE_ALL' : 'VW_GL_TRACE';
}

/** Opening balance of a party on $from at the site (old reports sundry_opbal). */
function eppBcmOpening(string $type, string $code, string $from, string $site): float
{
    $r = multiRec(
        "SELECT NVL((SELECT SUM(NVL(b.DR_AMT, 0)) - SUM(NVL(b.CR_AMT, 0)) FROM BCS_SUNDRY_BALANCE b
                      WHERE b.ACCT_PRD = (SELECT CODE FROM BCS_ACCT_PERIOD WHERE TO_DATE(:p_fr, 'YYYY-MM-DD') BETWEEN FR_DATE AND TO_DATE)
                        AND b.SITE_CODE = :p_site AND b.PRD_CODE != 'zzzzzz' AND b.SUNDRY_TYPE = :p_type AND b.SUNDRY_CODE = :p_code
                        AND b.PRD_CODE < (SELECT CODE FROM BCS_PERIOD WHERE TO_DATE(:p_fr, 'YYYY-MM-DD') BETWEEN FR_DATE AND TO_DATE)), 0)
              + NVL((SELECT SUM(NVL(g.DR_AMT, 0)) - SUM(NVL(g.CR_AMT, 0)) FROM BCS_GL_TRACE g
                      WHERE g.SUNDRY_CODE = :p_code AND g.SUNDRY_TYPE = :p_type AND g.SITE_CODE = :p_site
                        AND g.TRAN_DATE BETWEEN TRUNC(TO_DATE(:p_fr, 'YYYY-MM-DD'), 'MM') AND TO_DATE(:p_fr, 'YYYY-MM-DD') - 1), 0) AS OP
           FROM DUAL",
        [':p_fr' => $from, ':p_site' => $site, ':p_type' => $type, ':p_code' => $code]
    );
    return (float)($r[0]['OP'] ?? 0);
}

/** A party's ledger from $from to $to at the site, as HTML (old rep_customer / supplier / transporter_ledger). */
function eppBcmLedgerHtml(string $company, string $site, string $type, string $code, string $name, string $from, string $to): string
{
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $n = fn($v) => number_format((float)$v, 3, '.', '');
    $view = eppBcmGlView($from);
    $supplier = $type === 'S';
    $dec = $supplier ? 3 : 2;
    $cheque = $type === 'C'
        ? "CASE WHEN trac.REF_SER = 'M-PAY' THEN (SELECT REF_NO FROM BCS_MISC_PAYMENT WHERE TRAN_ID = trac.REF_ID)
                WHEN trac.REF_SER = 'E-PAY' THEN (SELECT REF_NO FROM BCS_PAYMENT_EXP WHERE TRAN_ID = trac.REF_ID)
                WHEN trac.REF_SER = 'RCP' THEN (SELECT NVL(rcp.REF_NO, pm.PAYMOD_DESC) FROM BCS_RECEIPT rcp
                                                  JOIN BCS_PAYMENT_MODE pm ON rcp.RCP_MODE = pm.PAYMOD_CODE WHERE rcp.TRAN_ID = trac.REF_ID)
           END"
        : "GET_CHEQUE_DET(trac.REF_SER, trac.REF_ID)";
    $doc = $supplier
        ? "CASE WHEN trac.REF_SER = 'VOUCH' THEN (SELECT BILL_NO || '/' || BILL_DATE FROM BCS_PO_VOUCHER WHERE TRAN_ID = trac.REF_ID)
                WHEN trac.REF_SER = 'M-VOUC' THEN (SELECT BILL_NO || '/' || BILL_DATE FROM BCS_MISC_VOUCHER WHERE TRAN_ID = trac.REF_ID)
                WHEN trac.REF_SER = 'P-IBCA' AND trac.PARTY_DOC_REF IS NULL THEN
                     COALESCE((SELECT MAX(BILL_NO || ' ' || BILL_DATE) FROM BCS_MISC_VOUCHER WHERE TRAN_ID = SUBSTR(trac.REMARKS, -10)),
                              (SELECT MAX(BILL_NO || ' ' || BILL_DATE) FROM BCS_PO_VOUCHER WHERE TRAN_ID = SUBSTR(trac.REMARKS, -10)))
                ELSE trac.PARTY_DOC_REF END"
        : "acc.SH_DESCR";
    $lines = multiRec(
        "SELECT TO_CHAR(trac.TRAN_DATE, 'DD-Mon-YYYY') AS TRAN_DT, trac.REF_ID, trac.ACCT_CODE, {$doc} AS DOC, {$cheque} AS CHEQ_NO, trac.REMARKS,
                ROUND(trac.DR_AMT, {$dec}) AS DR_AMT, ROUND(trac.CR_AMT, {$dec}) AS CR_AMT
           FROM {$view} trac JOIN BCS_ACCOUNTS acc ON trac.ACCT_CODE = acc.ACCT_CODE
          WHERE trac.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
            AND trac.SUNDRY_CODE = :p_code AND trac.SITE_CODE = :p_site AND trac.SUNDRY_TYPE = :p_type
          ORDER BY trac.TRAN_DATE, trac.TRAN_ID" . ($supplier ? ", trac.CR_AMT DESC, trac.DR_AMT DESC" : ""),
        [':p_fr' => $from, ':p_to' => $to, ':p_code' => $code, ':p_site' => $site, ':p_type' => $type]
    ) ?: [];
    $bal = eppBcmOpening($type, $code, $from, $site);
    $title = EPP_BCM_KINDS[$type]['ledger'];
    $fromText = date('d-M-Y', strtotime($from));
    $toText = date('d-M-Y', strtotime($to));

    $html = '<div class="head"><div class="co">' . $h($company) . '</div>Site Code : ' . $h($site) . '<br>Report Name : ' . $title
        . '<br>Period : From ' . $fromText . ' To ' . $toText . '</div><table class="grid"><thead><tr>';
    foreach (['Tran Date' => 10, 'Ref Id' => 10, 'Acct Code' => 8, ($supplier ? 'Bill No' : 'Description') => 14, 'Cheque No' => 10,
              'Remarks' => 18, 'Debit Amt' => 10, 'Credit Amt' => 10, 'Total' => 10] as $label => $w) {
        $html .= '<th style="width:' . $w . '%">' . $label . '</th>';
    }
    $html .= '</tr></thead><tbody><tr><td colspan="9" class="b">' . $h($code) . ' - ' . $h($name) . '</td></tr>'
        . '<tr><td colspan="8" class="r b">Opening Balance</td><td class="r b">' . $n($bal) . '</td></tr>';
    $sumDr = $sumCr = $refDr = $refCr = 0.0;
    $refCount = 0;
    $ref = null;
    $refTotal = function () use (&$refCount, &$refDr, &$refCr, &$ref, $h, $n): string {
        return $refCount > 1 ? '<tr><td colspan="6" class="r">Total Instrument Amount For Transaction Ref. <b>' . $h($ref) . '</b></td>'
            . '<td class="r">' . $n($refDr) . '</td><td class="r">' . $n($refCr) . '</td><td></td></tr>' : '';
    };
    foreach ($lines as $l) {
        $dr = (float)$l['DR_AMT'];
        $cr = (float)$l['CR_AMT'];
        $bal = $bal + $dr - $cr;
        if ($ref !== null && $ref !== $l['REF_ID']) {
            $html .= $refTotal();
            $refCount = 0;
            $refDr = $refCr = 0.0;
        }
        $html .= '<tr><td class="c">' . $h($l['TRAN_DT']) . '</td><td>' . $h($l['REF_ID']) . '</td><td>' . $h($l['ACCT_CODE']) . '</td>'
            . '<td>' . $h($l['DOC']) . '</td><td>' . $h($l['CHEQ_NO']) . '</td><td>' . $h($l['REMARKS']) . '</td>'
            . '<td class="r">' . $n($dr) . '</td><td class="r">' . $n($cr) . '</td><td class="r">' . $n($bal) . '</td></tr>';
        $refDr += $dr;
        $refCr += $cr;
        $ref = $l['REF_ID'];
        $refCount++;
        $sumDr += $dr;
        $sumCr += $cr;
    }
    $html .= $refTotal();
    if (!$lines) {
        $html .= '<tr><td colspan="9" class="c">No transactions in the period.</td></tr>';
    }
    return $html . '<tr><td colspan="6" class="r b">Total</td><td class="r b">' . $n($sumDr) . '</td><td class="r b">' . $n($sumCr) . '</td>'
        . '<td class="r b">' . $n($bal) . '</td></tr></tbody></table>';
}

/** Payable ageing details of a supplier / transporter as on $asOn (old rep_payable_ageing, by due date), as HTML. */
function eppBcmPayAgeingHtml(string $company, string $site, string $type, string $code, string $name, string $asOn): string
{
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $n = fn($v) => number_format((float)$v, 3, '.', '');
    [$c0, $c1, $c2, $c3] = EPP_PDCM_AGEING;
    $rows = multiRec(
        "SELECT * FROM (
            SELECT p.TRAN_ID, p.REF_NO, p.REF_SER_ORG AS TRAN_SER, TO_CHAR(p.TRAN_DATE, 'DD-Mon-YYYY') AS TRAN_DT,
                   TO_CHAR(p.DUE_DATE, 'DD-Mon-YYYY') AS DUE_DT, p.DUE_DATE AS DUE_D, p.BILL_NO, TO_CHAR(p.BILL_DATE, 'DD-Mon-YYYY') AS BILL_DT, p.ACCT_CODE,
                   ROUND(DECODE(p.REF_SER_ORG, 'MDRCRD', ABS(p.TOT_AMT) * -1, 'DRNPAY', ABS(p.TOT_AMT) * -1, 'M-ADV', p.TOT_AMT * -1, p.TOT_AMT), 3) AS TOT_AMT,
                   ROUND(GET_PAYABLE_ADJ_AMT(p.TRAN_ID, TO_DATE(:p_dt, 'YYYY-MM-DD')), 3) AS ADJ_AMT,
                   TO_DATE(:p_dt, 'YYYY-MM-DD') - TRUNC(p.DUE_DATE) AS DAYS,
                   CASE WHEN p.REF_SER_ORG = 'DRNPAY' THEN
                        (SELECT MAX(v.BILL_NO || '|' || TO_CHAR(v.BILL_DATE, 'DD-Mon-YYYY')) FROM BCS_PO_RECEIPT n
                           JOIN BCS_PO_RECEIPT r ON r.TRAN_ID = n.TRAN_ID_REF JOIN BCS_PO_VOUCHER_DETAILS vd ON r.TRAN_ID = vd.TRAN_ID_RCP
                           JOIN BCS_PO_VOUCHER v ON v.TRAN_ID = vd.TRAN_ID WHERE n.TRAN_ID = p.BILL_NO) END AS DRN_BILL
              FROM BCS_MISC_PAYABLES p
             WHERE p.SUNDRY_TYPE = :p_type AND p.SUNDRY_CODE = :p_code AND p.SITE_CODE = :p_site
               AND p.DUE_DATE <= TO_DATE(:p_dt, 'YYYY-MM-DD'))
          WHERE ABS(TOT_AMT) <> ABS(ADJ_AMT)
          ORDER BY DUE_D, REF_NO",
        [':p_dt' => $asOn, ':p_type' => $type, ':p_code' => $code, ':p_site' => $site]
    ) ?: [];
    $msme = $type === 'S' && trim((string)(multiRec("SELECT GET_SUPPLIER_MSMENO(:p_c) AS M FROM DUAL", [':p_c' => $code])[0]['M'] ?? '')) !== '' ? 'Y' : 'N';

    $net = 0.0;
    $seen = [];
    $body = '';
    $sum = [0.0, 0.0, 0.0, 0.0, 0.0];
    foreach ($rows as $r) {
        $ser = trim((string)$r['TRAN_SER']);
        $adj = (float)$r['ADJ_AMT'];
        if (in_array($ser, ['MDRCRD', 'DRNPAY', 'M-ADV'], true)) {
            $adj = -$adj;
        }
        $amt = (float)$r['TOT_AMT'] - $adj;
        $net += $amt;
        if (isset($seen[$r['TRAN_ID']])) {
            continue;
        }
        $seen[$r['TRAN_ID']] = true;
        [$billNo, $billDate] = [$r['BILL_NO'], $r['BILL_DT']];
        if ($ser === 'DRNPAY') {
            [$billNo, $billDate] = array_pad(explode('|', (string)($r['DRN_BILL'] ?? '')), 2, '');
        }
        $days = (int)($r['DAYS'] ?? 0);
        $b = [0.0, 0.0, 0.0, 0.0, 0.0];
        $b[$days < $c0 ? 0 : ($days <= $c1 ? 1 : ($days <= $c2 ? 2 : ($days <= $c3 ? 3 : 4)))] = round($amt, 3);
        foreach ($b as $i => $v) {
            $sum[$i] += $v;
        }
        $body .= '<tr><td>' . $h($r['REF_NO']) . '</td><td class="c">' . $h($ser) . '</td><td class="c">' . $h($r['TRAN_DT']) . '</td>'
            . '<td class="c">' . $h($r['DUE_DT']) . '</td><td>' . $h($billNo) . '</td><td class="c">' . $h($billDate) . '</td>'
            . '<td class="c">' . $h($r['ACCT_CODE']) . '</td><td class="r">' . $n(array_sum($b)) . '</td>'
            . implode('', array_map(fn($v) => '<td class="r">' . $n($v) . '</td>', $b)) . '</tr>';
    }
    if (!$rows) {
        $body = '<tr><td colspan="13" class="c">Nothing is due.</td></tr>';
    }
    $html = '<div class="head"><div class="co">' . $h($company) . '</div>Site Code : ' . $h($site) . '<br>Report Name : Payable Ageing Details'
        . '<br>As On Date : ' . date('d-M-Y', strtotime($asOn)) . '<br>Report By : Due Date</div><table class="grid"><thead><tr>';
    foreach (['Ref No' => 9, 'Tran Ser' => 7, 'Tran Date' => 8, 'Due Date' => 8, 'Bill No' => 9, 'Bill Date' => 8, 'A/c' => 6, 'Doc Amt' => 8,
              "&lt;{$c0}" => 7, "{$c0}-{$c1}" => 7, ($c1 + 1) . "-{$c2}" => 7, ($c2 + 1) . "-{$c3}" => 7, "&gt;{$c3}" => 7] as $label => $w) {
        $html .= '<th style="width:' . $w . '%">' . $label . '</th>';
    }
    return $html . '</tr></thead><tbody><tr><td colspan="7" class="b">' . $h($code) . ' - ' . $h($name) . ' - MSME ( ' . $msme . ' )</td>'
        . '<td colspan="3"></td><td colspan="3" class="b">Net Amount : ' . $n($net) . '</td></tr>' . $body
        . '<tr><td colspan="7" class="r b">Total Amount</td><td class="r b">' . $n(array_sum($sum)) . '</td>'
        . implode('', array_map(fn($v) => '<td class="r b">' . $n($v) . '</td>', $sum)) . '</tr></tbody></table>';
}

/** A party's ageing PDF (receivable for customers, payable otherwise) as a string. */
function eppBcmAgeingPdf(string $company, string $site, string $type, array $row, string $date): string
{
    if ($type === 'C') {
        $a = eppPdcmAgeingFor("SELECT :p_c0 FROM DUAL", [':p_site' => $site, ':p_c0' => $row['code']], $date)[$row['code']] ?? null;
        $html = eppPdcmAgeingHtml($company, $site, $row['code'], $a, date('d-M-Y', strtotime($date)));
        return eppPdcmPdf($html, "Receivable Ageing {$row['code']}");
    }
    return eppPdcmPdf(eppBcmPayAgeingHtml($company, $site, $type, $row['code'], $row['name'], $date), "Payable Ageing {$row['code']}");
}

/** A party's ledger PDF (from the year start of $date) as a string. */
function eppBcmLedgerPdf(string $company, string $site, string $type, array $row, string $date): string
{
    $from = eppBcmYearStart($date) ?: $date;
    $title = EPP_BCM_KINDS[$type]['ledger'];
    return eppPdcmPdf(eppBcmLedgerHtml($company, $site, $type, $row['code'], $row['name'], $from, $date), "{$title} {$row['code']}");
}
