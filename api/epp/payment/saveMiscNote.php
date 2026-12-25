<?php
/*
 * Payment > Misc Debit / Credit Note (old misc_drcr_sv.php saveSuppDr / saveSuppCr, see
 * mnCommon.php): adds or changes a note's header, with an optional document.
 * Request:  POST multipart { kind, id ("" = new), date, type, code, divsn, acct, cctr, remarks } + file "document"
 * Response: the page (getMiscNote.php ?id=) of the note saved.
 */

require_once __DIR__ . "/mnCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$stored = '';
try {
    $in = !empty($_POST) ? $_POST : $data;
    $kind = eppMnKind($in['kind'] ?? '');
    eppMnAccess($kind, $empCode, true);
    $ctx = eppVchContext();
    $id = eppItemText($in['id'] ?? '');
    $old = $id !== '' ? eppMnMustEdit($kind, eppMnRow($kind, $id, $ctx['site']), $ctx) : null;

    $errors = [];
    $date = eppVchYearDate($errors, 'date', $in['date'] ?? '', 'note date', $ctx);
    $type = count($kind['types']) === 1 ? $kind['types'][0] : strtoupper(trim((string)($in['type'] ?? '')));
    $code = eppItemText($in['code'] ?? '');
    $sameParty = $old && $old['TYPE'] === $type && $old['CODE'] === $code;
    if (!in_array($type, $kind['types'], true)) {
        $errors['type'] = "Please select the sundry type.";
    } elseif ($code === '') {
        $errors['code'] = $type === 'S' && count($kind['types']) === 1 ? "Please select the supplier." : "Please select the sundry name.";
    } elseif (!$sameParty && !eppTsPickable($code, eppMnParties($kind, $type, $ctx))) {
        $errors['code'] = "Please select a party of this sundry type at {$ctx['site']}.";
    }
    $divsn = trim((string)($in['divsn'] ?? ''));
    if ($divsn !== '' && !eppTsPickable($divsn, eppMnDivisions([$divsn]), $old && $old['DIVSN'] === $divsn ? [$divsn] : [])) {
        $errors['divsn'] = "Please select a division of the list.";
    }
    [$acct, $cctr] = eppObAcctCctr($errors, $in, 'mapped', true, $old ? [(string)$old['ACCT'], (string)$old['CCTR']] : ['', '']);
    $remarks = eppTsText($errors, 'remarks', $in['remarks'] ?? '', 'remark', 100, false, false);
    eppTsErrors($errors);
    $doc = eppVchDocument();

    $by = eppAcBy($empCode);
    $b = [
        ':p_date' => $date, ':p_type' => $type, ':p_code' => $code, ':p_div' => $divsn === '' ? null : $divsn, ':p_acct' => $acct,
        ':p_cctr' => $cctr, ':p_rem' => $remarks === '' ? null : $remarks, ':p_by' => $by,
    ];
    if ($old) {
        $b[':p_id'] = $old['TRAN_ID'];
        $done = eppTaskExec(
            "UPDATE BCS_MISC_DRCR_RCP
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), DIVSN = :p_div, SUNDRY_TYPE = :p_type,
                    SUNDRY_CODE = :p_code, ACCT_CODE = :p_acct, CCTR_CODE = :p_cctr, REMARKS = :p_rem, CHG_USER = :p_by, CHG_DATE = SYSDATE
              WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') IN ('N', 'T') AND TRAN_TYPE = 'M'",
            $b
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, ucfirst($kind['noun']) . " {$old['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
        }
        $id = $old['TRAN_ID'];
    } else {
        $id = trim((string)(multiRec(
            "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, :p_ser) AS TRAN_ID FROM DUAL",
            [':p_site' => $ctx['site'], ':p_year' => $ctx['year'], ':p_ser' => $kind['num']]
        )[0]['TRAN_ID'] ?? ''));
        if ($id === '') {
            throw new RuntimeException("No note number from GET_TRANID for {$ctx['site']} {$ctx['year']} {$kind['num']}");
        }
        $b += [
            ':p_id' => $id, ':p_ser' => $kind['ser'], ':p_site' => $ctx['site'], ':p_fin' => $ctx['fin'], ':p_curr' => $ctx['curr'],
            ':p_rate' => $ctx['rate'], ':p_flag' => $kind['flag'],
        ];
        eppTaskExec(
            "INSERT INTO BCS_MISC_DRCR_RCP (TRAN_ID, TRAN_SER, DIVSN, TRAN_DATE, EFF_DATE, FIN_ENTITY, SUNDRY_TYPE, SUNDRY_CODE, ACCT_CODE,
                                            SITE_CODE, CCTR_CODE, AMOUNT, CURR_CODE, REMARKS, EXCH_RATE, DRCR_FLAG, CONFIRMED, TRAN_TYPE,
                                            CHG_USER, CHG_DATE)
             VALUES (:p_id, :p_ser, :p_div, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_fin, :p_type, :p_code, :p_acct,
                     :p_site, :p_cctr, 0, :p_curr, :p_rem, TO_NUMBER(:p_rate, '99999999999D999999', 'NLS_NUMERIC_CHARACTERS=''.,'''),
                     :p_flag, 'N', 'M', :p_by, SYSDATE)",
            $b
        );
    }
    eppMnChanged($kind, $old ?: ['TRAN_ID' => $id, 'STATE' => 'N'], $empCode);

    $oldDocs = [];
    if ($doc) {
        $oldDocs = array_column(multiRec(
            "SELECT DOC_PATH FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = :p_ser",
            [':p_id' => $id, ':p_ser' => $kind['ser']]
        ) ?: [], 'DOC_PATH');
        $stored = eppUploadStore($doc, 'misc_note', strtolower($id) . '_');
        $db = [':p_id' => $id, ':p_ser' => $kind['ser']];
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
    $noun = ucfirst($kind['noun']);
    apiResponse(true, $old ? "{$noun} {$id} saved." : "{$noun} {$id} created. Now add its details.", eppMnPage($kind, $ctx, 'edit', $id));
} catch (Throwable $e) {
    if ($stored !== '') {
        eppUploadDelete([$stored]);
    }
    eppAcFail($e, "saveMiscNote", "Unable to save the note.");
}
