<?php
/*
 * Voucher > Journal Voucher (old journal_sv.php saveData, see journalCommon.php): adds or changes
 * a voucher's header, with an optional document.
 * Request:  POST multipart { id ("" = new), date, reversible Y|N, revDate, autoRev Y|N, remarks } + file "document"
 * Response: the page (getJournal.php ?id=) of the voucher saved.
 */

require_once __DIR__ . "/journalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$stored = '';
try {
    eppJvAccess($empCode, true);
    $ctx = eppVchContext();
    $in = !empty($_POST) ? $_POST : $data;
    $id = eppItemText($in['id'] ?? '');

    $errors = [];
    $date = eppVchYearDate($errors, 'date', $in['date'] ?? '', 'voucher date', $ctx);
    $reversible = eppVchYesNo($errors, 'reversible', $in['reversible'] ?? '', 'whether it is reversible');
    $revDate = '';
    if ($reversible === 'Y') {
        $revDate = eppObDate($errors, 'revDate', $in['revDate'] ?? '', 'reversal date');
        if ($revDate !== '' && $date !== '' && !isset($errors['revDate']) && $revDate < $date) {
            $errors['revDate'] = "The reversal date can't be before the voucher date.";
        }
    }
    $autoRev = eppVchYesNo($errors, 'autoRev', $in['autoRev'] ?? '', 'whether it reverses by itself');
    $remarks = eppTsText($errors, 'remarks', $in['remarks'] ?? '', 'remarks', 60);
    eppTsErrors($errors);
    $doc = eppVchDocument();

    $by = eppAcBy($empCode);
    $old = null;
    if ($id !== '') {
        $old = eppJvLockForChange($id, $ctx, $empCode);
        $b = [
            ':p_date' => $date, ':p_fin' => $ctx['fin'], ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate'], ':p_rem' => $remarks,
            ':p_rev' => $reversible, ':p_revdt' => $revDate === '' ? null : $revDate, ':p_auto' => $autoRev, ':p_by' => $by,
            ':p_id' => $old['TRAN_ID'],
        ];
        eppTaskExec(
            "UPDATE BCS_JOURNAL
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), FIN_ENTITY = :p_fin, CURR_CODE = :p_curr, EXCH_RATE = TO_NUMBER(:p_rate, '99999999999D999999', 'NLS_NUMERIC_CHARACTERS=''.,'''),
                    REMARKS = :p_rem, REVERSIBLE = :p_rev, REV_DATE = TO_DATE(:p_revdt, 'YYYY-MM-DD'), AUTO_REV = :p_auto,
                    STATUS = 'N', CHG_DATE = SYSDATE, CHG_USER = :p_by
              WHERE TRAN_ID = :p_id",
            $b
        );
        $id = $old['TRAN_ID'];
    } else {
        $id = trim((string)(multiRec(
            "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, 'JV') AS TRAN_ID FROM DUAL",
            [':p_site' => $ctx['site'], ':p_year' => $ctx['year']]
        )[0]['TRAN_ID'] ?? ''));
        if ($id === '') {
            throw new RuntimeException("No voucher number from GET_TRANID for {$ctx['site']} {$ctx['year']}");
        }
        $b = [
            ':p_id' => $id, ':p_date' => $date, ':p_fin' => $ctx['fin'], ':p_rate' => $ctx['rate'], ':p_curr' => $ctx['curr'],
            ':p_rem' => $remarks, ':p_rev' => $reversible, ':p_revdt' => $revDate === '' ? null : $revDate, ':p_auto' => $autoRev,
            ':p_site' => $ctx['site'], ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_JOURNAL (TRAN_ID, TRAN_DATE, FIN_ENTITY, EXCH_RATE, CURR_CODE, DR_AMT, CR_AMT, REMARKS, REVERSIBLE, REV_DATE,
                                      AUTO_REV, SITE_CODE, STATUS, CHG_DATE, CHG_USER)
             VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_fin, TO_NUMBER(:p_rate, '99999999999D999999', 'NLS_NUMERIC_CHARACTERS=''.,'''), :p_curr, NULL, NULL, :p_rem, :p_rev,
                     TO_DATE(:p_revdt, 'YYYY-MM-DD'), :p_auto, :p_site, 'N', SYSDATE, :p_by)",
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

    apiResponse(true, $old ? "Journal voucher {$id} saved." : "Journal voucher {$id} created. Now add its lines.", eppJvPage($ctx, 'edit', $id));
} catch (Throwable $e) {
    if ($stored !== '') {
        eppUploadDelete([$stored]);
    }
    eppAcFail($e, "saveJournal", "Unable to save the journal voucher.");
}
