<?php
/*
 * EPP > Accounts > Payment > Mahapay Upload (old payment_asonlist.php and misc_payment_sv.php
 * createTextFile): a day's Maha Pay payments (BCS_MISC_PAYMENT, PAY_MODE M) of the site. The
 * authorized ones not yet in a file (AUTO_PAID N) can be ticked; Create Payment Text File makes
 * the bank's upload file of them and marks them done (AUTO_PAID Y), in one transaction.
 *
 * The file is as the old one: a heading line, then one line per payment
 *   bank a/c no|TRAN_TYPE|beneficiary a/c no|name|amount||||||||IFSC|branch|bank|C|remarks||payment no
 * with the beneficiary's bank details typed on the payment first, else the party's (employee,
 * supplier, customer, transporter, sales person).
 *
 * Changes to the old page:
 *   - a salary payment (no party on the payment) gets one line per employee, of what they are
 *     paid less what is recovered, as the salary page's own Mahapay file (old payment_csv.php);
 *     the old upload wrote one line with no name and no account for it;
 *   - a payment (or an employee on it) with no account no, IFSC or name can't be put in the file:
 *     the page says what is missing; an employee with nothing to pay is left out;
 *   - "|" and line breaks in names and remarks are taken out (they would break the file's lines);
 *   - the file isn't kept on the server; the date is picked from a calendar (any day up to today).
 */

require_once __DIR__ . "/spCommon.php";

const EPP_MH_PROC = 'payment_asonlist.php';
const EPP_MH_TITLE = 'Mahapay Upload';
const EPP_MH_HEAD = 'Debit Account No|Mode of Payment|Benf Account No|Benf Name|Amount|Benf Add1|Benf Add2|Benf Add3|Benf PinCode'
    . '|Benf Mobile No|Benf email ID|DD Payable at|Benf IFSC|Branch Name|Bank Name|Benf Account Type|Narration1|Narration2|Payment Ref No';

function eppMhAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_MH_PROC, EPP_MH_TITLE, null, $needEdit);
}

/** A field of the file: no "|" or line break, trimmed. */
function eppMhField($v): string
{
    return trim((string)preg_replace('/[|\r\n\t]+/', ' ', (string)$v));
}

/** An amount as the file has it (old num2): 2 decimals, no separators. */
function eppMhAmt($v): string
{
    return number_format((float)$v, 2, '.', '');
}

/**
 * The day's Maha Pay payments of the site: [{id, bank, party, remarks, net, state, statusText,
 * uploaded, pendingWith}], by payment no. Salary payments show as SALARY, as the old page.
 */
function eppMhPayments(array $ctx, string $date): array
{
    $rows = multiRec(
        "SELECT TRIM(M.TRAN_ID) AS ID, TRIM(M.BANK_CODE) AS BANK, B.BANK_NAME AS BANK_NAME, TRIM(M.SUNDRY_TYPE) AS TYPE,
                TRIM(M.SUNDRY_CODE) AS CODE, " . eppVchPartySql('M') . " AS PARTY, M.REMARKS, " . eppObAmtSql('M.NET_AMT') . " AS NET,
                CASE WHEN M.CONFIRMED = 'Y' THEN 'Y' ELSE NVL(TRIM(M.STATUS), 'N') END AS STATE, NVL(TRIM(M.AUTO_PAID), 'N') AS DONE,
                (SELECT MAX(" . eppSpNameSql('E') . ") FROM BCS_USER_TASKS T JOIN BCS_EMPLOYEE E ON E.EMP_CODE = T.EMP_CODE_FOR
                  WHERE T.TRAN_CODE = M.TRAN_ID AND T.STATUS = 'O') AS PENDING
           FROM BCS_MISC_PAYMENT M
           LEFT JOIN BCS_BANK B ON TRIM(B.BANK_CODE) = TRIM(M.BANK_CODE)
           " . eppVchPartyJoins('M') . "
          WHERE M.PAY_MODE = 'M' AND M.SITE_CODE = :p_site AND M.TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD')
          ORDER BY M.TRAN_ID",
        [':p_site' => $ctx['site'], ':p_date' => $date]
    ) ?: [];
    return array_map(function ($r) {
        $salary = $r['TYPE'] === 'E' && (string)$r['CODE'] === '';
        $party = $salary ? 'SALARY' : ((string)$r['CODE'] === '' ? 'VOUCHER' : eppPayPartyName((string)$r['TYPE'], (string)$r['CODE'], (string)$r['PARTY']));
        return [
            'id' => $r['ID'], 'bank' => trim((string)$r['BANK_NAME']) ?: (string)$r['BANK'], 'party' => $party, 'salary' => $salary,
            'remarks' => trim((string)$r['REMARKS']), 'net' => $r['NET'], 'state' => $r['STATE'],
            'statusText' => eppMpStatusText($r['STATE']), 'uploaded' => $r['DONE'] === 'Y', 'pendingWith' => trim((string)$r['PENDING']),
        ];
    }, $rows);
}

/**
 * The file's lines of the payments (only the site's Maha Pay ones): [TRAN_ID => {lines: [text],
 * problem: "" | what is missing}]. A payment missing anywhere gets no lines.
 */
function eppMhLines(array $ctx, array $ids): array
{
    if (!$ids) {
        return [];
    }
    $b = [':p_site' => $ctx['site']];
    $in = [];
    foreach (array_values($ids) as $i => $id) {
        $in[] = ":p_i{$i}";
        $b[":p_i{$i}"] = $id;
    }
    $list = implode(', ', $in);
    $pays = multiRec(
        "SELECT TRIM(M.TRAN_ID) AS ID, TRIM(M.TRAN_TYPE) AS TT, TRIM(M.SUNDRY_TYPE) AS TYPE, TRIM(M.SUNDRY_CODE) AS CODE,
                M.NET_AMT AS NET, M.REMARKS, M.CHQ_NAME, BK.AC_NO AS DEBIT_AC,
                M.SUNDRY_BANK, M.SUNDRY_BRANCH, M.SUNDRY_IFSC, M.SUNDRY_ACNO,
                COALESCE(" . eppSpNameSql('E') . ", S.SUPP_NAME, C.CUST_NAME, T.TRAN_NAME, P.SP_NAME) AS NM,
                COALESCE(E.BANK_ACCT, S.AC_NO, C.AC_NO, T.AC_NO, P.AC_NO) AS ACNO,
                COALESCE(E.AC_IFSC_NO, S.AC_IFSC_NO, C.AC_IFSC_NO, T.AC_IFSC_NO, P.IFSC_NO) AS IFSC,
                COALESCE(E.AC_BRANCH_NAME, S.AC_BRANCH_NAME, C.AC_BRANCH_NAME, T.AC_BRANCH_NAME, P.BRANCH_NAME) AS BRANCH,
                COALESCE(E.BANK_NAME, S.BANK_NAME, C.BANK_NAME, T.BANK_NAME, P.BANK_NAME) AS BANKNM
           FROM BCS_MISC_PAYMENT M
           LEFT JOIN BCS_BANK BK ON TRIM(BK.BANK_CODE) = TRIM(M.BANK_CODE)
           LEFT JOIN BCS_EMPLOYEE E ON M.SUNDRY_TYPE = 'E' AND E.EMP_CODE = M.SUNDRY_CODE
           LEFT JOIN BCS_SUPPLIER S ON M.SUNDRY_TYPE = 'S' AND S.SUPP_CODE = M.SUNDRY_CODE
           LEFT JOIN BCS_CUSTOMER C ON M.SUNDRY_TYPE = 'C' AND C.CUST_CODE = M.SUNDRY_CODE
           LEFT JOIN BCS_TRANSPORTER T ON M.SUNDRY_TYPE = 'T' AND T.TRAN_CODE = M.SUNDRY_CODE
           LEFT JOIN BCS_SALES_PERS P ON M.SUNDRY_TYPE = 'P' AND P.SALES_PERS = M.SUNDRY_CODE
          WHERE M.SITE_CODE = :p_site AND M.PAY_MODE = 'M' AND M.TRAN_ID IN ({$list})",
        $b
    ) ?: [];
    // Salary payments: one line per employee (paid - recovered), as old payment_csv.php.
    $emps = [];
    foreach (multiRec(
        "SELECT TRIM(D.TRAN_ID) AS ID, " . eppSpNameSql('E') . " AS NM, E.BANK_ACCT AS ACNO, E.AC_IFSC_NO AS IFSC,
                E.AC_BRANCH_NAME AS BRANCH, E.BANK_NAME AS BANKNM,
                SUM(DECODE(D.DRCR_FLAG, 'C', -D.PAY_AMT, D.PAY_AMT)) AS AMT
           FROM BCS_MISC_PAYMENT_DET D
           JOIN BCS_MISC_PAYMENT M ON M.TRAN_ID = D.TRAN_ID
           LEFT JOIN BCS_EMPLOYEE E ON E.EMP_CODE = D.SUNDRY_CODE
          WHERE M.SITE_CODE = :p_site AND M.PAY_MODE = 'M' AND M.SUNDRY_TYPE = 'E' AND M.SUNDRY_CODE IS NULL AND D.TRAN_ID IN ({$list})
          GROUP BY TRIM(D.TRAN_ID), D.SUNDRY_CODE, " . eppSpNameSql('E') . ", E.BANK_ACCT, E.AC_IFSC_NO, E.AC_BRANCH_NAME, E.BANK_NAME
          ORDER BY 2",
        $b
    ) ?: [] as $r) {
        $emps[$r['ID']][] = $r;
    }

    $out = [];
    foreach ($pays as $p) {
        $line = fn($acNo, $name, $amt, $ifsc, $branch, $bank) => implode('|', [
            eppMhField($p['DEBIT_AC']), eppMhField($p['TT']), eppMhField($acNo), eppMhField($name), eppMhAmt($amt), '', '', '', '', '', '', '',
            eppMhField($ifsc), eppMhField($branch), eppMhField($bank), 'C', eppMhField($p['REMARKS']), '', $p['ID'],
        ]);
        $missing = fn($acNo, $ifsc, $name) => implode(', ', array_keys(array_filter([
            'account no' => eppMhField($acNo) === '', 'IFSC' => eppMhField($ifsc) === '', 'name' => eppMhField($name) === '',
        ])));
        $lines = [];
        $problems = [];
        if (eppMhField($p['DEBIT_AC']) === '') {
            $problems[] = "the bank has no account no in the Bank master";
        }
        if ($p['TYPE'] === 'E' && (string)$p['CODE'] === '') {
            $n = 0;
            foreach ($emps[$p['ID']] ?? [] as $e) {
                if ((float)$e['AMT'] == 0) {
                    continue; // nothing to pay this employee
                }
                $name = trim((string)$e['NM']) ?: 'An employee';
                if ((float)$e['AMT'] < 0) {
                    $problems[] = "{$name} would be paid " . number_format((float)$e['AMT'], 2);
                } elseif (($m = $missing($e['ACNO'], $e['IFSC'], $e['NM'])) !== '') {
                    $problems[] = "{$name} has no {$m}";
                } else {
                    $lines[] = $line($e['ACNO'], $e['NM'], $e['AMT'], $e['IFSC'], $e['BRANCH'], $e['BANKNM']);
                    $n++;
                }
            }
            if (!$n && !$problems) {
                $problems[] = "no employee has anything to pay";
            }
        } else {
            $pick = fn($typed, $own) => trim((string)$typed) !== '' ? $typed : $own;
            $acNo = $pick($p['SUNDRY_ACNO'], $p['ACNO']);
            $ifsc = $pick($p['SUNDRY_IFSC'], $p['IFSC']);
            $name = trim((string)$p['NM']) !== '' ? $p['NM'] : $p['CHQ_NAME'];
            if (($m = $missing($acNo, $ifsc, $name)) !== '') {
                $problems[] = "no beneficiary {$m}";
            } elseif ((float)$p['NET'] <= 0) {
                $problems[] = "its amount is " . number_format((float)$p['NET'], 2);
            } else {
                $lines[] = $line($acNo, $name, $p['NET'], $ifsc, $pick($p['SUNDRY_BRANCH'], $p['BRANCH']), $pick($p['SUNDRY_BANK'], $p['BANKNM']));
            }
        }
        $out[$p['ID']] = ['lines' => $problems ? [] : $lines, 'problem' => $problems ? ucfirst(implode('; ', $problems)) . '.' : ''];
    }
    return $out;
}

/** The page's data for a day: {context, access, date, payments: [... canPick, problem], total}. */
function eppMhPage(array $ctx, string $access, string $date): array
{
    $pays = eppMhPayments($ctx, $date);
    $open = array_column(array_filter($pays, fn($p) => $p['state'] === 'Y' && !$p['uploaded']), 'id');
    $lines = eppMhLines($ctx, $open);
    $total = '0.000';
    foreach ($pays as &$p) {
        $p['canPick'] = $access === 'edit' && in_array($p['id'], $open, true) && ($lines[$p['id']]['problem'] ?? '') === '';
        $p['problem'] = in_array($p['id'], $open, true) ? ($lines[$p['id']]['problem'] ?? '') : '';
        $total = eppObSub($total, '-' . $p['net']);
    }
    unset($p);
    return ['context' => eppVchContextOut($ctx), 'access' => $access, 'date' => $date, 'payments' => $pays, 'total' => substr($total, 0, -1)];
}

/** The day asked for: YYYY-MM-DD, up to today (default today). 400 otherwise. */
function eppMhDate($v): string
{
    $d = trim((string)$v);
    $today = date('Y-m-d'); // the calendar day (the EPP context's "today" is kept within its year)
    if ($d === '') {
        return $today;
    }
    $t = DateTime::createFromFormat('!Y-m-d', $d);
    if (!$t || $t->format('Y-m-d') !== $d) {
        eppTsErrors(['date' => "Please pick a valid date."]);
    }
    if ($d > $today) {
        eppTsErrors(['date' => "The date can't be after today."]);
    }
    return $d;
}
