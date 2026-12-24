<?php
/*
 * Voucher > Bank Reconciliation (old banktran_log_sv.php saveData, see bankRecoCommon.php):
 * reconciles the entries ticked. Final (no authorization).
 * Request:  POST { bank, from, to, type, rows: [{ id (the entry's ID), date (statement date), amount }] }
 * Response: the page with the list again.   Field errors: date_<id>, amt_<id>.
 */

require_once __DIR__ . "/bankRecoCommon.php";
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppBrAccess($empCode, true);
    $ctx = eppVchContext();
    $errors = [];
    $filter = eppBrFilter($errors, $data, $ctx);
    eppTsErrors($errors);
    $bank = $filter[0];
    $picked = is_array($data['rows'] ?? null) ? $data['rows'] : [];
    if (!$picked) {
        apiResponse(false, "Please tick the entries to reconcile.", null, 400);
    }
    if (count($picked) > EPP_BR_MAX) {
        apiResponse(false, "At most " . EPP_BR_MAX . " entries can be reconciled at a time.", null, 400);
    }
    $today = date('Y-m-d');
    $by = eppAcBy($empCode);
    $done = 0;

    foreach ($picked as $r) {
        $id = preg_replace('/\D/', '', (string)($r['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        // The entry, locked so it isn't reconciled twice at the same time.
        $b = [':p_id' => $id, ':p_bank' => $bank];
        $entry = multiRec(
            "SELECT TRIM(A.TRAN_ID) AS TRAN_ID, A.TRAN_TYPE, A.STATUS, A.REF_NO, A.REF_MODE, " . eppObAmtSql('A.AMOUNT') . " AS AMT,
                    TO_CHAR(A.TRAN_DATE, 'DD-MM-YYYY') AS DT
               FROM BCS_BANKTRAN_LOG A WHERE A.ID = TO_NUMBER(:p_id) AND A.BANK_CODE = :p_bank FOR UPDATE",
            $b
        )[0] ?? null;
        if (!$entry) {
            $errors["amt_{$id}"] = "This entry isn't one of {$bank}'s any more. Please get the data again.";
            continue;
        }
        $reco = multiRec(
            "SELECT " . eppObAmtSql('SUM(R.AMOUNT)') . " AS AMT FROM BCS_BANKRECO_LOG R
               JOIN BCS_BANK_STATEMENT S ON S.TRAN_ID = R.TRAN_ID_STAT AND S.BANK_CODE = :p_bank AND S.TRAN_TYPE = :p_tt
              WHERE R.TRAN_ID_LOG = :p_tran",
            [':p_bank' => $bank, ':p_tt' => $entry['TRAN_TYPE'], ':p_tran' => $entry['TRAN_ID']]
        )[0]['AMT'] ?? '0.00';
        $left = eppObSub($entry['AMT'], $reco);
        $label = "{$entry['TRAN_ID']} of {$entry['DT']}";
        if ((float)$left === 0.0) {
            $errors["amt_{$id}"] = "{$label} is reconciled in full already.";
            continue;
        }

        $date = eppObDate($errors, "date_{$id}", $r['date'] ?? '', "statement date of {$label}");
        if ($date !== '' && !isset($errors["date_{$id}"]) && $date > $today) {
            $errors["date_{$id}"] = "The statement date can't be after today.";
        }
        // A debit: all that is left on it; a credit: up to that, with its sign (as the old page).
        $amt = $entry['TRAN_TYPE'] === 'R'
            ? number_format((float)$left, 2, '.', '')
            : eppObAmt($errors, "amt_{$id}", $r['amount'] ?? '', 'amount', 11, true);
        if (!isset($errors["amt_{$id}"])) {
            $negLeft = (float)$left < 0;
            if ((float)$amt === 0.0) {
                $errors["amt_{$id}"] = "Please enter the amount to reconcile.";
            } elseif (((float)$amt < 0) !== $negLeft) {
                $errors["amt_{$id}"] = $negLeft ? "This entry is negative: please enter a negative amount." : "The amount can't be negative.";
            } elseif (abs((float)$amt) - abs((float)$left) > 0.0001) {
                $errors["amt_{$id}"] = "At most " . number_format((float)$left, 2, '.', '') . " is left to reconcile on {$label}.";
            }
        }
        if (isset($errors["date_{$id}"]) || isset($errors["amt_{$id}"])) {
            continue;
        }

        // What the statement row copies from the entry: its description (party) and accounting period.
        $src = multiRec(
            "SELECT SUBSTRB(" . eppVchPartySql('A') . ", 1, 100) AS REM, TO_CHAR(P.FR_DATE, 'YYYY-MM-DD') AS PF, TO_CHAR(P.TO_DATE, 'YYYY-MM-DD') AS PT
               FROM BCS_BANKTRAN_LOG A
               LEFT JOIN BCS_PERIOD P ON A.TRAN_DATE BETWEEN P.FR_DATE AND P.TO_DATE
               " . eppVchPartyJoins('A') . "
              WHERE A.ID = TO_NUMBER(:p_id)",
            [':p_id' => $id]
        )[0] ?? [];
        $ins = [
            ':p_bank' => $bank, ':p_site' => $ctx['site'], ':p_ref' => $entry['REF_NO'], ':p_date' => $date, ':p_mode' => $entry['REF_MODE'],
            ':p_amt' => $amt, ':p_tt' => $entry['TRAN_TYPE'], ':p_rem' => ($src['REM'] ?? '') === '' ? null : $src['REM'], ':p_by' => $by,
            ':p_pf' => $src['PF'] ?? null, ':p_pt' => $src['PT'] ?? null, ':p_rate' => $ctx['rate'], ':p_curr' => $ctx['curr'], ':o_sid' => '',
        ];
        eppTaskExec(
            "INSERT INTO BCS_BANK_STATEMENT (TRAN_ID, BANK_CODE, SITE_CODE, REF_NO, REF_DATE, REF_MODE, AMOUNT, TRAN_TYPE, REMARKS, STATUS,
                                             CHG_ON, CHG_BY, DATE_FROM, DATE_TO, STATUS_DATE, AUTO_ENTRY, EXCH_RATE, CURR_CODE)
             VALUES (NULL, :p_bank, :p_site, :p_ref, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_mode, " . eppObN(':p_amt') . ", :p_tt, :p_rem, 'R',
                     SYSDATE, :p_by, TO_DATE(:p_pf, 'YYYY-MM-DD'), TO_DATE(:p_pt, 'YYYY-MM-DD'), SYSDATE, 'A', " . eppObN(':p_rate') . ", :p_curr)
             RETURNING TO_CHAR(TRAN_ID) INTO :o_sid",
            $ins,
            [':o_sid']
        );
        $link = [':p_tran' => $entry['TRAN_ID'], ':p_sid' => $ins[':o_sid'], ':p_amt' => $amt];
        eppTaskExec("INSERT INTO BCS_BANKRECO_LOG (ID, TRAN_ID_LOG, TRAN_ID_STAT, AMOUNT) VALUES (NULL, :p_tran, TO_NUMBER(:p_sid), " . eppObN(':p_amt') . ")", $link);
        $st = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_BANKTRAN_LOG SET STATUS = 'R' WHERE ID = TO_NUMBER(:p_id)", $st);
        $done++;
    }
    if ($errors) {
        eppTsRollback();
        eppTsErrors($errors);
    }
    if (!$done) {
        eppTsRollback();
        apiResponse(false, "Please tick the entries to reconcile.", null, 400);
    }
    eppTsCommit();
    apiResponse(true, $done === 1 ? "1 entry reconciled." : "{$done} entries reconciled.", eppBrPage($ctx, 'edit', $filter));
} catch (Throwable $e) {
    eppAcFail($e, "saveBankReco", "Unable to save the reconciliation.");
}
