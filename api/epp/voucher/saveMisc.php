<?php
/*
 * Voucher > Miscellaneous / Advance Voucher (old misc_voucher_sv.php saveData / saveDataAdv, see
 * miscCommon.php): adds or changes a voucher's header, with an optional document.
 * Request:  POST multipart { kind, id ("" = new), date, type, code, billNo, billDate, acct, cctr, crTerm,
 *                            dueOn (MV: B | T), submitDate, submitBy, remarks } + file "document"
 * Response: the page (getMisc.php ?id=) of the voucher saved.
 */

require_once __DIR__ . "/miscCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$stored = '';
try {
    $in = !empty($_POST) ? $_POST : $data;
    $kind = eppMvKind($in['kind'] ?? '');
    eppMvAccess($empCode, $kind, true);
    $ctx = eppVchContext();
    $id = eppItemText($in['id'] ?? '');
    $old = $id !== '' ? eppMvMustEdit(eppMvRow($kind, $id, $ctx['site']), $ctx) : null;

    $errors = [];
    $date = eppVchYearDate($errors, 'date', $in['date'] ?? '', 'voucher date', $ctx);
    $type = strtoupper(trim((string)($in['type'] ?? '')));
    $code = eppItemText($in['code'] ?? '');
    $sameParty = $old && $old['TYPE'] === $type && $old['CODE'] === $code;
    if (!eppTsIn($type, eppObSundryTypes()) && !$sameParty) {
        $errors['type'] = "Please select the sundry type.";
    } elseif ($code === '') {
        $errors['code'] = "Please select the sundry name.";
    } elseif (!$sameParty && !eppTsIn($code, eppObParties($ctx['site'], $type))) {
        $errors['code'] = "Please select a party of this sundry type at {$ctx['site']}.";
    }
    $billNo = eppTsText($errors, 'billNo', $in['billNo'] ?? '', 'bill no', 30, false);
    $billDate = eppObDate($errors, 'billDate', $in['billDate'] ?? '', 'bill date', false);

    $acct = eppItemText($in['acct'] ?? '');
    $cctr = eppItemText($in['cctr'] ?? '');
    if ($acct === '') {
        $errors['acct'] = "Please select the account.";
    } elseif (!isset($errors['type']) && !eppTsPickable($acct, eppMvHeaderAccounts($kind, $type, [$acct]), $old && $old['ACCT'] === $acct ? [$acct] : [])) {
        $errors['acct'] = "Please select an active account of this sundry type.";
    }
    if ($cctr === '') {
        $errors['cctr'] = "Please select the cost centre.";
    } elseif (!isset($errors['acct']) && !eppTsPickable($cctr, eppObAcctCctrs($acct, [$cctr]), $old && $old['ACCT'] === $acct && $old['CCTR'] === $cctr ? [$cctr] : [])) {
        $errors['cctr'] = "Please select a cost centre of this account.";
    }

    $crTerm = eppItemText($in['crTerm'] ?? '');
    $terms = eppMvCreditTerms([$crTerm]);
    $term = null;
    foreach ($terms as $t) {
        $term = $t['value'] === $crTerm ? $t : $term;
    }
    if ($crTerm === '') {
        $errors['crTerm'] = "Please select the credit term.";
    } elseif (!$term || (!empty($term['inactive']) && !($old && $old['CR_TERM'] === $crTerm))) {
        $errors['crTerm'] = "Please select an active credit term.";
    }
    $dueOn = null;
    $due = null;
    if ($kind === 'MV') {
        $dueOn = strtoupper(trim((string)($in['dueOn'] ?? '')));
        if (!in_array($dueOn, ['B', 'T'], true)) {
            $errors['dueOn'] = "Please select what the due date counts from.";
        } elseif ($dueOn === 'B' && $billDate === '' && !isset($errors['billDate'])) {
            $errors['billDate'] = "Please enter the bill date: the due date counts from it.";
        }
        $from = $dueOn === 'B' ? $billDate : $date;
        if ($from !== '' && $term) {
            $due = date('Y-m-d', strtotime($from . ' +' . (int)$term['days'] . ' days'));
        }
    }
    $submitDate = eppObDate($errors, 'submitDate', $in['submitDate'] ?? '', 'document submitted date');
    $submitBy = eppItemText($in['submitBy'] ?? '');
    if ($submitBy !== '' && !eppTsPickable($submitBy, eppTsEmployees([$submitBy]), $old && $old['SUBMT_BY'] === $submitBy ? [$submitBy] : [])) {
        $errors['submitBy'] = "Please select an employee who is still with us.";
    }
    $remarks = eppTsText($errors, 'remarks', $in['remarks'] ?? '', 'remarks', 60, false);
    eppTsErrors($errors);
    $doc = eppVchDocument();

    $by = eppAcBy($empCode);
    $b = [
        ':p_date' => $date, ':p_code' => $code, ':p_bill' => $billNo === '' ? null : $billNo, ':p_billdt' => $billDate === '' ? null : $billDate,
        ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate'], ':p_acct' => $acct, ':p_cctr' => $cctr, ':p_term' => $crTerm,
        ':p_due' => $due, ':p_dueon' => $dueOn, ':p_days' => $kind === 'MV' ? (string)(int)$term['days'] : null, ':p_type' => $type,
        ':p_rem' => $remarks === '' ? null : $remarks, ':p_by' => $by, ':p_sdate' => $submitDate, ':p_sby' => $submitBy === '' ? null : $submitBy,
    ];
    $rate = "TO_NUMBER(:p_rate, '99999999999D999999', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    $dueSql = $kind === 'MV' ? "TO_DATE(:p_due, 'YYYY-MM-DD')" : "SYSDATE";
    if ($kind !== 'MV') {
        unset($b[':p_due']);
    }
    if ($old) {
        $b[':p_id'] = $old['TRAN_ID'];
        $done = eppTaskExec(
            "UPDATE BCS_MISC_VOUCHER
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), SUNDRY_CODE = :p_code,
                    BILL_NO = :p_bill, BILL_DATE = TO_DATE(:p_billdt, 'YYYY-MM-DD'), CURR_CODE = :p_curr, EXCH_RATE = {$rate},
                    ACCT_CODE_AP = :p_acct, CCTR_CODE_AP = :p_cctr, CR_TERM = :p_term, DUE_DATE = {$dueSql}, DUE_DATE_ON = :p_dueon,
                    CREDIT_DAYS = :p_days, SUNDRY_TYPE = :p_type, REMARKS = :p_rem, CONFIRMED = 'N', CHG_ON = SYSDATE, CHG_BY = :p_by,
                    BILL_SUBMT_DATE = TO_DATE(:p_sdate, 'YYYY-MM-DD'), BILL_SUBMT_BY = :p_sby
              WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') IN ('N', 'T')",
            $b
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, "Voucher {$old['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
        }
        $id = $old['TRAN_ID'];
        if ($old['CONFIRMED'] === 'T') {
            eppTaskWithdraw(EPP_MV_KINDS[$kind]['task'], $id, 'Voucher changed after it was sent', $empCode);
        }
        if (!$sameParty) { // another party's voucher: the advances it adjusted aren't this party's
            $ab = [':p_id' => $id];
            eppTaskExec("DELETE FROM BCS_MISC_VOUCHER_ADJ WHERE TRAN_ID = :p_id", $ab);
        }
    } else {
        $id = trim((string)(multiRec(
            "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, 'MV') AS TRAN_ID FROM DUAL",
            [':p_site' => $ctx['site'], ':p_year' => $ctx['year']]
        )[0]['TRAN_ID'] ?? ''));
        if ($id === '') {
            throw new RuntimeException("No voucher number from GET_TRANID for {$ctx['site']} {$ctx['year']}");
        }
        $b += [':p_id' => $id, ':p_kind' => $kind, ':p_site' => $ctx['site'], ':p_fin' => $ctx['fin']];
        eppTaskExec(
            "INSERT INTO BCS_MISC_VOUCHER (TRAN_ID, TRAN_DATE, TRAN_TYPE, EFF_DATE, VOUCH_TYPE, SUNDRY_CODE, BILL_NO, BILL_DATE, CURR_CODE,
                                           EXCH_RATE, ACCT_CODE_AP, CCTR_CODE_AP, CR_TERM, DUE_DATE, DUE_DATE_ON, CREDIT_DAYS, SITE_CODE,
                                           FIN_ENTITY, BILL_AMT, TAX_AMT, TOT_AMT, CONFIRMED, SUNDRY_TYPE, REMARKS, CHG_ON, CHG_BY,
                                           BILL_SUBMT_DATE, BILL_SUBMT_BY)
             VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_kind, TO_DATE(:p_date, 'YYYY-MM-DD'), 'P', :p_code, :p_bill,
                     TO_DATE(:p_billdt, 'YYYY-MM-DD'), :p_curr, {$rate}, :p_acct, :p_cctr, :p_term, {$dueSql}, :p_dueon, :p_days,
                     :p_site, :p_fin, 0, 0, 0, 'N', :p_type, :p_rem, SYSDATE, :p_by, TO_DATE(:p_sdate, 'YYYY-MM-DD'), :p_sby)",
            $b
        );
    }

    $oldDocs = [];
    if ($doc) {
        $oldDocs = array_column(multiRec(
            "SELECT DOC_PATH FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = :p_ser",
            [':p_id' => $id, ':p_ser' => EPP_MV_DOC_SER]
        ) ?: [], 'DOC_PATH');
        $stored = eppUploadStore($doc, 'misc_voucher', strtolower($id) . '_');
        $db = [':p_id' => $id, ':p_ser' => EPP_MV_DOC_SER];
        eppTaskExec("DELETE FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = :p_ser", $db);
        $db += [':p_name' => mb_substr(pathinfo($doc['name'], PATHINFO_FILENAME) ?: $id, 0, 500), ':p_path' => $stored, ':p_by' => $by];
        eppTaskExec(
            "INSERT INTO BCS_TRAN_DOC (TRAN_ID, TRAN_SER, REF_ID, DOC_NAME, DOC_PATH, CHG_BY, CHG_ON)
             VALUES (:p_id, :p_ser, NULL, :p_name, :p_path, :p_by, SYSDATE)",
            $db
        );
    }
    eppTsCommit();
    if ($oldDocs) {
        eppUploadDelete($oldDocs); // only files this server stored
    }

    $name = EPP_MV_KINDS[$kind]['name'];
    apiResponse(true, $old ? "{$name} {$id} saved." : "{$name} {$id} created. Now add its lines.", eppMvPage($kind, $ctx, 'edit', $id));
} catch (Throwable $e) {
    if ($stored !== '') {
        eppUploadDelete([$stored]);
    }
    eppAcFail($e, "saveMisc", "Unable to save the voucher.");
}
