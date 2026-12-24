<?php
/*
 * Voucher > Netting of Journal Voucher (old journal_knowking_sv.php saveAdjData, see
 * nettingCommon.php): the items of a side, replacing what the side had.
 * Request:  POST { tranId, tab (1 | 2), rows: [{ id (the item's TRAN_ID), amount }] }   (amount empty / 0 = not on it)
 * Response: the page (getNetting.php ?id=).   Field errors: amt_<id>.
 */

require_once __DIR__ . "/nettingCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppNjAccess($empCode, true);
    $ctx = eppVchContext();
    $jv = eppNjLockForChange(eppItemText($data['tranId'] ?? ''), $ctx, $empCode);
    $side = eppNjSide($jv, trim((string)($data['tab'] ?? '')));
    if (!$side || $side['type'] === 'G') {
        eppTsRollback();
        apiResponse(false, "This side of the voucher has no party items.", null, 400);
    }
    $open = [];
    foreach (eppNjOpenItems($jv, $side, $ctx) as $it) {
        $open[$it['id']] = $it;
    }

    $errors = [];
    $picked = [];
    foreach (is_array($data['rows'] ?? null) ? $data['rows'] : [] as $r) {
        $rid = eppItemText($r['id'] ?? '');
        $field = "amt_{$rid}";
        $amt = eppNjAmt($errors, $field, $r['amount'] ?? '', 'amount', true);
        if (isset($errors[$field]) || in_array($amt, ['0.000', '-0.000'], true)) {
            continue;
        }
        $it = $open[$rid] ?? null;
        if (!$it) {
            $errors[$field] = "This item can't be netted any more. Please reload the page.";
            continue;
        }
        // The amount keeps the item's sign and is at most what is left on it.
        $negLeft = str_starts_with($it['left'], '-');
        if ($negLeft !== str_starts_with($amt, '-')) {
            $errors[$field] = $negLeft ? "This item's balance is negative: please enter a negative amount." : "The amount can't be negative.";
        } elseif (str_starts_with(eppObSub(ltrim($it['left'], '-'), ltrim($amt, '-')), '-')) {
            $errors[$field] = "At most {$it['left']} is left on {$it['id']}.";
        } else {
            $picked[$rid] = $amt;
        }
    }
    if ($errors) {
        eppTsRollback();
        eppTsErrors($errors);
    }

    $d = [':p_id' => $jv['TRAN_ID'], ':p_tab' => $side['tab']];
    eppTaskExec("DELETE FROM BCS_JOURNAL_ADJ WHERE TRAN_ID = :p_id AND TAB_FLAG = :p_tab", $d);
    $table = $side['type'] === 'C' ? 'BCS_RECEIVABLES' : 'BCS_MISC_PAYABLES';
    foreach ($picked as $rid => $amt) {
        $b = [
            ':p_id' => $jv['TRAN_ID'], ':p_item' => $rid, ':p_amt' => $amt, ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate'],
            ':p_type' => $side['type'], ':p_code' => $side['code'], ':p_drcr' => $open[$rid]['drcr'], ':p_tab' => $side['tab'],
        ];
        $n = eppTaskExec(
            "INSERT INTO BCS_JOURNAL_ADJ (ID, TRAN_ID, TRAN_SER, VOUCH_NO, VOUCH_DATE, NET_AMT, PAY_AMT, CURR_CODE, EXCH_RATE_VOUCH,
                                          ACCT_CODE_AP, CCTR_CODE_AP, SUNDRY_TYPE, SUNDRY_CODE, DRCR_FLAG, TAB_FLAG)
             SELECT NULL, :p_id, I.TRAN_SER, I.TRAN_ID, I.TRAN_DATE, I.TOT_AMT,
                    TO_NUMBER(:p_amt, '999999999999999999D999', 'NLS_NUMERIC_CHARACTERS=''.,'''), :p_curr, " . eppObN(':p_rate') . ",
                    I.ACCT_CODE, I.CCTR_CODE, :p_type, :p_code, :p_drcr, :p_tab
               FROM {$table} I WHERE I.TRAN_ID = :p_item AND ROWNUM = 1",
            $b
        );
        if ($n !== 1) {
            throw new RuntimeException("Netting item {$rid} not found");
        }
    }
    eppNjRetotal($jv['TRAN_ID'], eppAcBy($empCode));
    eppTsCommit();
    apiResponse(true, $picked ? "Details saved." : "The side's items were taken off the voucher.", eppNjPage($ctx, 'edit', $jv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveNettingDet", "Unable to save the details.");
}
