<?php
/*
 * Voucher > Netting Off JV - Ac (old journal_knowking_sv.php saveDataAc, see nettingAcCommon.php):
 * adds or changes a voucher's head, with an optional document. A new party moves the lines to it.
 * Request:  POST multipart { id ("" = new), date, remarks, type, code } + file "document"
 * Response: the page (getNettingAc.php ?id=) of the voucher saved.
 */

require_once __DIR__ . "/nettingAcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$stored = '';
try {
    eppNaAccess($empCode, true);
    $ctx = eppVchContext();
    $in = !empty($_POST) ? $_POST : $data;
    $id = eppItemText($in['id'] ?? '');
    $old = $id !== '' ? eppNaRow($id, $ctx['site']) : null;
    if ($id !== '' && !$old) {
        apiResponse(false, "This voucher isn't there any more. Please reload the page.", null, 404);
    }

    $errors = [];
    $date = eppVchYearDate($errors, 'date', $in['date'] ?? '', 'voucher date', $ctx);
    $remarks = eppTsText($errors, 'remarks', $in['remarks'] ?? '', 'remark', 60);
    $type = strtoupper(trim((string)($in['type'] ?? '')));
    $code = eppItemText($in['code'] ?? '');
    $keep = $old && $old['TF'] === $type && (string)$old['CF'] === $code;
    if (!in_array($type, EPP_NA_TYPES, true)) {
        $errors['type'] = "Please select the sundry type.";
    } elseif ($code === '') {
        $errors['code'] = "Please select the sundry name.";
    } elseif (!$keep && !eppTsIn($code, eppObParties($ctx['site'], $type))) {
        $errors['code'] = "Please select a party of this sundry type at {$ctx['site']}.";
    }
    eppTsErrors($errors);
    $doc = eppVchDocument();

    $by = eppAcBy($empCode);
    $b = [
        ':p_date' => $date, ':p_fin' => $ctx['fin'], ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate'], ':p_rem' => $remarks,
        ':p_by' => $by, ':p_type' => $type, ':p_code' => $code,
    ];
    if ($old) {
        $old = eppNaLockForChange($id, $ctx, $empCode);
        $id = $old['TRAN_ID'];
        $b[':p_id'] = $id;
        eppTaskExec(
            "UPDATE BCS_JOURNAL
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = SYSDATE, FIN_ENTITY = :p_fin, CURR_CODE = :p_curr,
                    EXCH_RATE = " . eppObN(':p_rate') . ", REMARKS = :p_rem, STATUS = 'N', CONFIRMED = 'N', CHG_DATE = SYSDATE, CHG_USER = :p_by,
                    SUNDRY_TYPE_FROM = :p_type, SUNDRY_CODE_FROM = :p_code, SUNDRY_TYPE_TO = :p_type, SUNDRY_CODE_TO = :p_code
              WHERE TRAN_ID = :p_id",
            $b
        );
        if (!$keep) {
            $lb = [':p_type' => $type, ':p_code' => $code, ':p_id' => $id];
            eppTaskExec("UPDATE BCS_JOURNAL_DET SET SUNDRY_TYPE = :p_type, SUNDRY_CODE = :p_code WHERE TRAN_ID = :p_id", $lb);
        }
    } else {
        $id = trim((string)(multiRec(
            "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, 'JV') AS TRAN_ID FROM DUAL",
            [':p_site' => $ctx['site'], ':p_year' => $ctx['year']]
        )[0]['TRAN_ID'] ?? ''));
        if ($id === '') {
            throw new RuntimeException("No voucher number from GET_TRANID for {$ctx['site']} {$ctx['year']}");
        }
        $b[':p_id'] = $id;
        $b[':p_site'] = $ctx['site'];
        eppTaskExec(
            "INSERT INTO BCS_JOURNAL (TRAN_ID, TRAN_DATE, TRAN_TYPE, EFF_DATE, FIN_ENTITY, CURR_CODE, EXCH_RATE, DR_AMT, CR_AMT, REMARKS,
                                      REVERSIBLE, STATUS, CONFIRMED, CONF_DATE, REF_SER, SITE_CODE, CHG_DATE, CHG_USER, JV_TYPE,
                                      SUNDRY_TYPE_FROM, SUNDRY_CODE_FROM, SUNDRY_TYPE_TO, SUNDRY_CODE_TO)
             VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), 'JV', SYSDATE, :p_fin, :p_curr, " . eppObN(':p_rate') . ", 0, 0, :p_rem,
                     '-', 'N', 'N', SYSDATE, 'JOUR', :p_site, SYSDATE, :p_by, 'A', :p_type, :p_code, :p_type, :p_code)",
            $b
        );
    }
    if ($doc) {
        $stored = eppUploadStore($doc, 'jv', strtolower($id) . '_');
        $db = [':p_doc' => $stored, ':p_id' => $id];
        eppTaskExec("UPDATE BCS_JOURNAL SET TRAN_DOC_URL = :p_doc WHERE TRAN_ID = :p_id", $db);
    }
    eppTsCommit();
    if ($doc && $old) {
        eppUploadDelete([(string)$old['TRAN_DOC_URL']]); // only files this server stored
    }
    apiResponse(true, $old ? "Netting voucher {$id} saved." : "Netting voucher {$id} created. Now add its lines.", eppNaPage($ctx, 'edit', $id));
} catch (Throwable $e) {
    if ($stored !== '') {
        eppUploadDelete([$stored]);
    }
    eppAcFail($e, "saveNettingAc", "Unable to save the netting voucher.");
}
