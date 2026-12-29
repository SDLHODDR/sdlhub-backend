<?php
/*
 * EPP > Accounts > Receipt > Other Receipt (old misc_receipt_other.php / misc_receipt_sv.php ...Other): a receipt from
 * a party (any sundry type but customers) at the site, BCS_MISC_RECEIPT TRAN_TYPE 'ORC', whose amount is the sum of
 * its lines (BCS_MISC_RCPDET: an 'O' account, its cost centre, amount, remarks; REF_NO = the receipt).
 *
 * As the old page:
 *   Save            TRAN_ID utility_proc.get_tranId(site, year, 'RV'), the site's company currency and rate, the
 *                   bank's balance account / cost centre, CONFIRMED 'N'.
 *   Add Details     a line; deleting one too. The receipt's AMOUNT / TAX_AMT / NET_AMT follow the lines (old updateTotal).
 *   Send            with lines, CONFIRMED 'T' and the "other_receipt" task (the party's name).
 *   Authorize       in the old EPP (as the Receipt and Misc Receipt, 2026-12-25): it posts the lines and the bank.
 *                   decideEppTask.php refuses the task here. The old page has no print.
 * Not carried over: the Currency Code dropdown wasn't saved (the company currency always was): it is shown, read-only;
 * saving the header blanked AMOUNT (the lines' total is kept now); a line's amount may be negative (posted as a
 * debit, as the old authorization does) but the total must be more than 0 to send.
 */

require_once __DIR__ . "/miscReceiptCommon.php";

const EPP_ORC_PROC = 'misc_receipt_other.php';
const EPP_ORC_SCREEN = 'Other Receipt';
const EPP_ORC_TASK = 'other_receipt';
const EPP_ORC_TYPE = 'ORC';

/** Sundry types without customers (as the old page). */
function eppOrcTypes(): array
{
    return array_values(array_filter(eppObSundryTypes(), fn($o) => $o['value'] !== 'C'));
}

/** {remarks, refNo, partyBank, lineRemarks}: sizes of the text inputs. */
function eppOrcSizes(): array
{
    $s = eppAcSizes(['BCS_MISC_RCPDET'])['BCS_MISC_RCPDET'] ?? [];
    return eppMrcSizes() + ['lineRemarks' => is_int($s['REMARKS'] ?? null) && $s['REMARKS'] > 0 ? $s['REMARKS'] : 60];
}

/** The line accounts (sundry type 'O', active), as the old Add Details. */
function eppOrcLineAccounts(): array
{
    return eppRcpOptions(
        "SELECT TRIM(ACCT_CODE) AS V, TRIM(ACCT_CODE) || ' - ' || DESCR AS D FROM BCS_ACCOUNTS
          WHERE STATUS = 'A' AND SUNDRY_TYPE = 'O' ORDER BY 1"
    );
}

/** The receipt's lines: [{id, acct, cctr, amount, remarks}] and their total. */
function eppOrcLines(string $tranId): array
{
    $n = EPP_RCP_NUM;
    $rows = multiRec(
        "SELECT D.ID, TRIM(D.ACCT_CODE) || NVL2(A.DESCR, ' - ' || A.DESCR, '') AS ACCT,
                TRIM(D.CCTR_CODE) || NVL2(C.DESCR, ' - ' || C.DESCR, '') AS CCTR, TO_CHAR(D.AMOUNT, {$n}) AS AMT, D.REMARKS
           FROM BCS_MISC_RCPDET D
           LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(D.ACCT_CODE)
           LEFT JOIN BCS_COSTCTR C ON TRIM(C.CCTR_CODE) = TRIM(D.CCTR_CODE)
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.ID",
        [':p_id' => $tranId]
    ) ?: [];
    $total = 0.0;
    $out = [];
    foreach ($rows as $r) {
        $total += (float)$r['AMT'];
        $out[] = [
            'id' => eppRcpT($r['ID']), 'acct' => eppRcpT($r['ACCT']), 'cctr' => eppRcpT($r['CCTR']),
            'amount' => eppRcpT($r['AMT']), 'remarks' => eppRcpT($r['REMARKS']),
        ];
    }
    return ['rows' => $out, 'total' => eppRcpMoney($total)];
}

/** The page's data. */
function eppOrcLoad(array $ctx, ?array $orc, bool $canEdit, bool $withList = true): array
{
    $editable = $canEdit && (!$orc || $orc['status'] === 'N');
    $lines = $orc ? eppOrcLines($orc['id']) : ['rows' => [], 'total' => '0.00'];
    $lists = eppMrcLists($ctx['site']);
    return [
        'context'      => eppVchContextOut($ctx),
        'list'         => $withList ? eppMrcList($ctx, EPP_ORC_TYPE) : [],
        'receipt'      => $orc,
        'lines'        => $lines,
        'parties'      => $orc ? eppMrcParties($ctx['site'], $orc['type'], $orc['code'], $orc['party']) : [],
        'sizes'        => eppOrcSizes(),
        'canEdit'      => $editable,
        'canAdd'       => $canEdit,
        'canSend'      => $editable && $orc !== null && $lines['rows'] && (float)$lines['total'] > 0,
        'types'        => eppOrcTypes(),
        'modes'        => $lists['modes'],
        'banks'        => $lists['banks'],
        'analysis'     => $lists['analysis'],
        'lineAccounts' => eppOrcLineAccounts(),
    ];
}

/** The receipt's AMOUNT / TAX_AMT / NET_AMT: the sums of its lines (old updateTotal). */
function eppOrcTotals(string $tranId): void
{
    $b = [':p_id' => $tranId, ':p_id2' => $tranId];
    eppTaskExec(
        "UPDATE BCS_MISC_RECEIPT R SET (AMOUNT, TAX_AMT, NET_AMT) =
                (SELECT SUM(D.AMOUNT), SUM(D.TAX_AMT), NVL(SUM(D.NET_AMT), 0) FROM BCS_MISC_RCPDET D WHERE D.TRAN_ID = :p_id2)
          WHERE R.TRAN_ID = :p_id",
        $b
    );
}

/** Stops unless the receipt can still be changed. */
function eppOrcMustBeNew(?array $orc): void
{
    if ($orc && $orc['status'] !== 'N') {
        eppRcpFail("Receipt {$orc['id']} was sent for authorization; it can't be changed now.", [], 409);
    }
}

/**
 * Saves a new other receipt ($orc null) or the open New one; returns its TRAN_ID. Doesn't commit.
 * Field errors: date, type, code, mode, bank, partyBank, refNo, anal, remarks.
 */
function eppOrcSave(?array $orc, array $in, array $ctx, string $empCode): string
{
    eppOrcMustBeNew($orc);
    $v = fn($k) => eppRcpT($in[$k] ?? '');
    $sizes = eppOrcSizes();
    $lists = eppMrcLists($ctx['site']);
    $in_ = fn($val, $list) => in_array($val, array_column($list, 'value'), true);
    $errors = [];

    $date = eppTsDate($v('date'));
    if (!$date) {
        $errors['date'] = $date === false ? "Please enter a valid date." : "Please enter the receipt date.";
    } elseif ($date < $ctx['yearStart'] || ($ctx['yearEnd'] !== '' && $date > $ctx['yearEnd'])) {
        $errors['date'] = "The date must be within the EPP year {$ctx['year']}.";
    }
    $type = strtoupper($v('type'));
    $code = $v('code');
    if ($type === '') {
        $errors['type'] = "Please select the sundry type.";
    } elseif (!$in_($type, eppOrcTypes())) {
        $errors['type'] = "Please select the sundry type from the list.";
    }
    if ($code === '') {
        $errors['code'] = "Please select the sundry name.";
    } elseif (!isset($errors['type']) && !($orc && $type === $orc['type'] && $code === $orc['code'])
              && !$in_($code, eppObParties($ctx['site'], $type))) {
        $errors['code'] = "Please select a party of your site from the list.";
    }
    foreach (['mode' => ['modes', 'receipt mode'], 'bank' => ['banks', 'bank / cash'], 'anal' => ['analysis', 'account analysis']] as $k => [$list, $what]) {
        if ($v($k) === '') {
            $errors[$k] = "Please select the {$what}.";
        } elseif (!$in_($v($k), $lists[$list]) && $v($k) !== ($orc[$k] ?? null)) {
            $errors[$k] = "Please select the {$what} from the list.";
        }
    }
    $bank = null;
    foreach ($lists['banks'] as $o) {
        if ($o['value'] === $v('bank')) {
            $bank = $o;
        }
    }
    $acctBal = $bank['acct'] ?? ($v('bank') === ($orc['bank'] ?? null) ? $orc['acctBal'] : '');
    $cctrBal = $bank['cctr'] ?? ($v('bank') === ($orc['bank'] ?? null) ? $orc['cctrBal'] : '');
    if (!isset($errors['bank']) && ($acctBal === '' || $cctrBal === '')) {
        $errors['bank'] = "This bank has no balance account / cost center. Please set them in the Bank master.";
    }
    if ($v('remarks') === '') {
        $errors['remarks'] = "Please enter the remarks.";
    }
    foreach (['remarks' => 'remarks', 'refNo' => 'reference no', 'partyBank' => 'sundry bank'] as $k => $what) {
        if (mb_strlen($v($k)) > $sizes[$k]) {
            $errors[$k] = "The {$what} can be at most {$sizes[$k]} characters.";
        }
    }
    if ($errors) {
        eppRcpFail(reset($errors), $errors);
    }

    $nul = fn($x) => $x === '' ? null : $x;
    $b = [
        ':p_date' => $date, ':p_type' => $type, ':p_code' => $code, ':p_anal' => $v('anal'), ':p_mode' => $v('mode'),
        ':p_bank' => $v('bank'), ':p_ref' => $nul($v('refNo')), ':p_rem' => $v('remarks'), ':p_curr' => $ctx['curr'],
        ':p_rate' => $ctx['rate'], ':p_fin' => $ctx['fin'], ':p_abal' => $acctBal, ':p_cbal' => $cctrBal,
        ':p_site' => $ctx['site'], ':p_pbank' => $nul($v('partyBank')), ':p_by' => eppItemBy($empCode, 'BCS_MISC_RECEIPT', 'CHG_BY'),
    ];
    $set = [
        'TRAN_DATE' => "TO_DATE(:p_date, 'YYYY-MM-DD')", 'SUNDRY_TYPE' => ':p_type', 'SUNDRY_CODE' => ':p_code',
        'ANAL_CODE' => ':p_anal', 'RCP_MODE' => ':p_mode', 'BANK_CODE' => ':p_bank', 'REF_NO' => ':p_ref', 'REMARKS' => ':p_rem',
        'CURR_CODE' => ':p_curr', 'EXCH_RATE' => eppRcpN(':p_rate'), 'FIN_ENTITY' => ':p_fin', 'ACCT_CODE_BAL' => ':p_abal',
        'CCTR_CODE_BAL' => ':p_cbal', 'SITE_CODE' => ':p_site', 'CONFIRMED' => "'N'", 'EFF_DATE' => "TO_DATE(:p_date, 'YYYY-MM-DD')",
        'PARTY_BANK_REF' => ':p_pbank', 'CHG_ON' => 'SYSDATE', 'CHG_BY' => ':p_by',
    ];
    if ($orc) {
        $b[':p_id'] = $orc['id'];
        $count = eppTaskExec(
            "UPDATE BCS_MISC_RECEIPT SET " . implode(', ', array_map(fn($c, $x) => "{$c} = {$x}", array_keys($set), $set)) . "
              WHERE TRAN_ID = :p_id AND NVL(TRIM(CONFIRMED), 'N') = 'N'",
            $b
        );
        if ($count !== 1) {
            eppRcpFail("Receipt {$orc['id']} was just sent or changed by someone else. Please reload the page.", [], 409);
        }
        return $orc['id'];
    }
    $id = eppRcpNewId($ctx);
    $b[':p_id'] = $id;
    $set = ['TRAN_ID' => ':p_id', 'TRAN_TYPE' => "'" . EPP_ORC_TYPE . "'"] + $set + ['NET_AMT' => '0', 'RND_AMT' => '0'];
    eppTaskExec("INSERT INTO BCS_MISC_RECEIPT (" . implode(', ', array_keys($set)) . ") VALUES (" . implode(', ', $set) . ")", $b);
    return $id;
}

/** Add Details (old saveDetOther): a line, then the totals. Field errors: acct, cctr, amount, remarks. Doesn't commit. */
function eppOrcAddLine(array $orc, array $in): void
{
    eppOrcMustBeNew($orc);
    $v = fn($k) => eppRcpT($in[$k] ?? '');
    $sizes = eppOrcSizes();
    $errors = [];
    if ($v('acct') === '') {
        $errors['acct'] = "Please select the account.";
    } elseif (!in_array($v('acct'), array_column(eppOrcLineAccounts(), 'value'), true)) {
        $errors['acct'] = "Please select the account from the list.";
    }
    if ($v('cctr') === '') {
        $errors['cctr'] = "Please select the cost center.";
    } elseif ($v('acct') !== '' && !in_array($v('cctr'), array_column(eppRcpCctrs($v('acct')), 'value'), true)) {
        $errors['cctr'] = "Please select a cost center of the account.";
    }
    if (!preg_match('/^-?\d{1,12}(\.\d{1,2})?$/', $v('amount')) || (float)$v('amount') == 0.0) {
        $errors['amount'] = "Please enter the amount (not 0, 2 decimals).";
    }
    if ($v('remarks') === '') {
        $errors['remarks'] = "Please enter the remarks.";
    } elseif (mb_strlen($v('remarks')) > $sizes['lineRemarks']) {
        $errors['remarks'] = "The remarks can be at most {$sizes['lineRemarks']} characters.";
    }
    if ($errors) {
        eppRcpFail(reset($errors), $errors);
    }
    $b = [':p_id' => $orc['id'], ':p_acct' => $v('acct'), ':p_cctr' => $v('cctr'), ':p_rem' => $v('remarks'), ':p_amt' => $v('amount'), ':p_ref' => $orc['id']];
    eppTaskExec(
        "INSERT INTO BCS_MISC_RCPDET (TRAN_ID, ACCT_CODE, CCTR_CODE, REMARKS, AMOUNT, NET_AMT, REF_NO)
         VALUES (:p_id, :p_acct, :p_cctr, :p_rem, " . eppRcpN(':p_amt') . ", " . eppRcpN(':p_amt') . ", :p_ref)",
        $b
    );
    eppOrcTotals($orc['id']);
}

/** Deletes a line of the receipt (old delAcc), then the totals. Doesn't commit. */
function eppOrcDeleteLine(array $orc, string $lineId): void
{
    eppOrcMustBeNew($orc);
    $b = [':p_line' => $lineId, ':p_id' => $orc['id']];
    if (eppTaskExec("DELETE FROM BCS_MISC_RCPDET WHERE ID = " . eppRcpN(':p_line') . " AND TRAN_ID = :p_id", $b) !== 1) {
        eppRcpFail("This line was already deleted. Please reload the page.", [], 409);
    }
    eppOrcTotals($orc['id']);
}

/** Send For Authorization (old sendAuthOther): with lines, CONFIRMED 'T' and the "other_receipt" task. Doesn't commit. */
function eppOrcSend(array $orc, string $empCode): void
{
    eppOrcMustBeNew($orc);
    $lines = eppOrcLines($orc['id']);
    if (!$lines['rows']) {
        eppRcpFail("Please add the details first.");
    }
    if ((float)$lines['total'] <= 0) {
        eppRcpFail("The details' total must be more than 0 to send.");
    }
    $b = [':p_id' => $orc['id']];
    if (eppTaskExec("UPDATE BCS_MISC_RECEIPT SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id AND NVL(TRIM(CONFIRMED), 'N') = 'N'", $b) !== 1) {
        eppRcpFail("Receipt {$orc['id']} was just sent or changed by someone else. Please reload the page.", [], 409);
    }
    $taskId = eppTaskRaise(EPP_ORC_TASK, $orc['id'], $orc['party'] !== '' ? $orc['party'] : $orc['code'], $empCode, null, $orc['site']);
    if ($taskId === null) {
        eppRcpFail("The other receipt authorization task isn't set up. Please contact IT.", [], 500);
    }
}
