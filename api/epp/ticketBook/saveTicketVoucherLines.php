<?php
/*
 * Ticket Booking Voucher: saves a bill's lines and rounding (old ticket_book_sv.php?saveVouchDet).
 * Request:  POST { id: <bill id>, lines: { <ticket id>: { AMOUNT, ACCT_CODE, CCTR_CODE, ANAL_CODE, HSN_NO,
 *                  SERV_AMT, ACCT_CODE_SERV, CCTR_CODE_SERV, ANAL_CODE_SERV, TAX_ENV_SERV } } (ticked tickets),
 *                  rndAmt, rndAcct }
 * The bill's lines are replaced by these. The service charges' tax is worked out here
 * (UTILITY_PROC.GET_TAX, nothing kept); line NET_AMT = basic +/- (service charges + tax)
 * (- for a credit note), bill NET_AMT = lines + rounding. Accounts / cost centres are needed for
 * the amounts given, except on personal bookings (as before).
 * Response: { bill (as getTicketVoucher.php?kind=bill) }; errors as errors: { "<ticket id>.<FIELD>" | rndAmt | rndAcct: message }.
 */

require_once __DIR__ . "/ticketVoucherCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_TKV_PROC, EPP_TKV_SCREEN, null, true);
$ctx = eppTktContext();
$bill = eppTkvGetBill(trim((string)($data['id'] ?? '')), $ctx['site']);
if (!$bill) {
    apiResponse(false, "This bill is not of your EPP site.", null, 404);
}
if ($bill['STATUS'] === 'C') {
    apiResponse(false, "This bill is already posted and can't be changed.", null, 409);
}
$id = $bill['ID'];
$pers = $bill['PERS_BOOK'] === 'Y';
$lines = is_array($data['lines'] ?? null) ? $data['lines'] : [];

$offered = [];
foreach (eppTkvTickets($bill, $ctx['site']) as $t) {
    $offered[eppTktStr($t['ID'])] = true;
}
$accounts = eppTkvAccounts($ctx['fin']);
$acctLists = eppTkvAcctLists($accounts);
$taxEnvs = array_column(eppTkvTaxEnvs($bill['SUPP_CODE'], $ctx['site']), 'value');

$errors = [];
$clean = [];
foreach ($lines as $tid => $l) {
    $tid = (string)$tid;
    if (!isset($offered[$tid]) || !is_array($l)) {
        apiResponse(false, "Ticket {$tid} can't be on this bill. Please reload.", null, 409);
    }
    $e = fn($k, $m) => $errors["{$tid}.{$k}"] = $m;
    $c = [];
    foreach (['AMOUNT', 'SERV_AMT'] as $k) {
        $n = eppTktNum($l[$k] ?? '');
        if ($n === null || (float)$n < 0) {
            $e($k, "Enter an amount (0 or more, 2 decimals).");
            $n = '0';
        }
        $c[$k] = (float)$n;
    }
    foreach (['ACCT_CODE', 'CCTR_CODE', 'ANAL_CODE', 'ACCT_CODE_SERV', 'CCTR_CODE_SERV', 'ANAL_CODE_SERV', 'TAX_ENV_SERV'] as $k) {
        $c[$k] = trim((string)($l[$k] ?? ''));
    }
    $c['HSN_NO'] = eppItemText($l['HSN_NO'] ?? '');
    if (mb_strlen($c['HSN_NO']) > 50) {
        $e('HSN_NO', "At most 50 characters.");
    }
    foreach ([['ACCT_CODE', 'CCTR_CODE', 'ANAL_CODE', 'AMOUNT'], ['ACCT_CODE_SERV', 'CCTR_CODE_SERV', 'ANAL_CODE_SERV', 'SERV_AMT']] as [$a, $cc, $an, $amt]) {
        if ($c[$a] !== '' && !isset($acctLists[$c[$a]])) {
            $e($a, "Please select an account from the list.");
            continue;
        }
        $list = $acctLists[$c[$a]] ?? ['cctrs' => [], 'anals' => []];
        if ($c[$cc] !== '' && !in_array($c[$cc], array_column($list['cctrs'], 'value'), true)) {
            $e($cc, "Please select a cost centre of the account.");
        }
        if ($c[$an] !== '' && !in_array($c[$an], array_column($list['anals'], 'value'), true)) {
            $e($an, "Please select an analysis code of the account.");
        }
        if (!$pers && $c[$amt] > 0) {
            if ($c[$a] === '') {
                $e($a, "Please select the A/c.");
            } elseif ($c[$cc] === '') {
                $e($cc, "Please select the cost centre.");
            }
        }
    }
    if ($c['TAX_ENV_SERV'] !== '' && !in_array($c['TAX_ENV_SERV'], $taxEnvs, true)) {
        $e('TAX_ENV_SERV', "Please select a tax environment from the list.");
    }
    $clean[$tid] = $c;
}
$rnd = eppTktNum($data['rndAmt'] ?? '');
$rndAcct = trim((string)($data['rndAcct'] ?? ''));
if ($rnd === null) {
    $errors['rndAmt'] = "Enter the rounding amount (2 decimals).";
    $rnd = '0';
} elseif (abs((float)$rnd) >= 100) {
    $errors['rndAmt'] = "Rounding must be less than 100.";
}
if ($rndAcct !== '' && !in_array($rndAcct, array_column(eppTkvRoundingAccounts(), 'value'), true)) {
    $errors['rndAcct'] = "Please select the rounding A/c from the list.";
} elseif ((float)$rnd != 0 && $rndAcct === '') {
    $errors['rndAcct'] = "Please select the rounding A/c.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

try {
    eppTkvLock($id);
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $db = [':p_id' => $id];
    eppItemExec("DELETE FROM BCS_TRVL_BILLS_DET WHERE BILL_ID = :p_id", $db);

    foreach ($clean as $tid => $c) {
        [$tax, $gross] = eppTkvPreviewTax($id, $bill['TRAN_DATE'], $c['TAX_ENV_SERV'], $c['SERV_AMT'], $empCode);
        $servNet = $c['SERV_AMT'] > 0 ? $gross : 0.0;
        $net = $bill['TRAN_TYPE'] === 'C' ? $c['AMOUNT'] - $servNet : $c['AMOUNT'] + $servNet;
        $b = [
            ':p_bill' => $id, ':p_tkt' => $tid, ':p_acct' => $c['ACCT_CODE'], ':p_cctr' => $c['CCTR_CODE'], ':p_anal' => $c['ANAL_CODE'],
            ':p_hsn' => $c['HSN_NO'], ':p_acct_s' => $c['ACCT_CODE_SERV'], ':p_cctr_s' => $c['CCTR_CODE_SERV'],
            ':p_anal_s' => $c['ANAL_CODE_SERV'], ':p_env' => $c['TAX_ENV_SERV'],
            ':p_amt' => number_format($c['AMOUNT'], 2, '.', ''), ':p_serv' => number_format($c['SERV_AMT'], 2, '.', ''),
            ':p_tax' => number_format($c['SERV_AMT'] > 0 ? $tax : 0, 2, '.', ''), ':p_net' => number_format($net, 2, '.', ''),
            ':p_by' => $by,
        ];
        $num = fn($n) => "TO_NUMBER({$n}, '999999999999999D99', 'NLS_NUMERIC_CHARACTERS=''.,''')";
        eppItemExec(
            "INSERT INTO BCS_TRVL_BILLS_DET (BILL_ID, TICKET_ID, ACCT_CODE, CCTR_CODE, ANAL_CODE, HSN_NO, ACCT_CODE_SERV, CCTR_CODE_SERV,
                    ANAL_CODE_SERV, TAX_ENV_SERV, AMOUNT, SERV_AMT, TAX_AMT, NET_AMT, STATUS, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_bill), TO_NUMBER(:p_tkt), :p_acct, :p_cctr, :p_anal, :p_hsn, :p_acct_s, :p_cctr_s,
                    :p_anal_s, :p_env, {$num(':p_amt')}, {$num(':p_serv')}, {$num(':p_tax')}, {$num(':p_net')}, 'A', SYSDATE, :p_by)",
            $b
        );
    }
    $rb = [':p_acct' => $rndAcct, ':p_rnd' => number_format((float)$rnd, 2, '.', ''), ':p_id' => $id];
    eppItemExec(
        "UPDATE BCS_TRVL_BILLS SET ACCT_CODE_RND = :p_acct,
                RND_AMT = TO_NUMBER(:p_rnd, '999999999999999D99', 'NLS_NUMERIC_CHARACTERS=''.,''') WHERE ID = :p_id",
        $rb
    );
    eppTkvUpdateTotals($id);
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    apiResponse(true, "Saved.", ['bill' => eppTkvRecord(eppTkvGetBill($id, $ctx['site']), $ctx)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveTicketVoucherLines: " . $e->getMessage());
    apiResponse(false, "Unable to save the bill's lines.", null, 500);
}
