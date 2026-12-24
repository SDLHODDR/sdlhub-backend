<?php
/*
 * Voucher > Netting of Journal Voucher (old journal_knowking_sv.php saveData, see
 * nettingCommon.php): adds or changes a voucher's head, with an optional document. A side whose
 * party is changed loses its lines.
 * Request:  POST multipart { id ("" = new), date, remarks, typeFrom, codeFrom, typeTo, codeTo } + file "document"
 * Response: the page (getNetting.php ?id=) of the voucher saved.
 */

require_once __DIR__ . "/nettingCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$stored = '';
try {
    eppNjAccess($empCode, true);
    $ctx = eppVchContext();
    $in = !empty($_POST) ? $_POST : $data;
    $id = eppItemText($in['id'] ?? '');
    $old = $id !== '' ? eppNjRow($id, $ctx['site']) : null;
    if ($id !== '' && !$old) {
        apiResponse(false, "This voucher isn't there any more. Please reload the page.", null, 404);
    }

    $errors = [];
    $date = eppVchYearDate($errors, 'date', $in['date'] ?? '', 'voucher date', $ctx);
    $remarks = eppTsText($errors, 'remarks', $in['remarks'] ?? '', 'remark', 60);
    $party = function (string $side, array $types, bool $glAllowed) use (&$errors, $in, $ctx, $old): array {
        $type = strtoupper(trim((string)($in["type{$side}"] ?? '')));
        $code = $type === 'G' ? '' : eppItemText($in["code{$side}"] ?? '');
        $keep = $old && $old[$side === 'From' ? 'TF' : 'TT'] === $type && (string)$old[$side === 'From' ? 'CF' : 'CT'] === $code;
        if (!in_array($type, $types, true) && !($glAllowed && $type === 'G')) {
            $errors["type{$side}"] = "Please select the sundry type " . strtolower($side) . ".";
        } elseif ($type !== 'G' && $code === '') {
            $errors["code{$side}"] = "Please select the sundry " . strtolower($side) . ".";
        } elseif ($type !== 'G' && !$keep && !eppTsIn($code, eppObParties($ctx['site'], $type))) {
            $errors["code{$side}"] = "Please select a party of this sundry type at {$ctx['site']}.";
        }
        return [$type, $code];
    };
    [$tf, $cf] = $party('From', EPP_NJ_FROM, false);
    [$tt, $ct] = $party('To', EPP_NJ_TO, true);
    eppTsErrors($errors);
    $doc = eppVchDocument();

    $by = eppAcBy($empCode);
    $b = [
        ':p_date' => $date, ':p_fin' => $ctx['fin'], ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate'], ':p_rem' => $remarks,
        ':p_by' => $by, ':p_tf' => $tf, ':p_cf' => $cf, ':p_tt' => $tt, ':p_ct' => $ct === '' ? null : $ct,
    ];
    if ($old) {
        $old = eppNjLockForChange($id, $ctx, $empCode);
        $id = $old['TRAN_ID'];
        // A side whose party changed loses its lines (as the old page); one side left with the same party both ways.
        $d = [':p_id' => $id];
        if ($old['TF'] !== $tf || (string)$old['CF'] !== $cf) {
            eppTaskExec("DELETE FROM BCS_JOURNAL_ADJ WHERE TRAN_ID = :p_id AND TAB_FLAG = '1'", $d);
        }
        if ($old['TT'] !== $tt || (string)$old['CT'] !== $ct || ($tf === $tt && $cf === $ct)) {
            eppTaskExec("DELETE FROM BCS_JOURNAL_ADJ WHERE TRAN_ID = :p_id AND TAB_FLAG = '2'", $d);
        }
        $b[':p_id'] = $id;
        eppTaskExec(
            "UPDATE BCS_JOURNAL
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = SYSDATE, FIN_ENTITY = :p_fin, CURR_CODE = :p_curr,
                    EXCH_RATE = " . eppObN(':p_rate') . ", REMARKS = :p_rem, STATUS = 'N', CONFIRMED = 'N', CHG_DATE = SYSDATE, CHG_USER = :p_by,
                    SUNDRY_TYPE_FROM = :p_tf, SUNDRY_CODE_FROM = :p_cf, SUNDRY_TYPE_TO = :p_tt, SUNDRY_CODE_TO = :p_ct
              WHERE TRAN_ID = :p_id",
            $b
        );
        eppNjRetotal($id, $by);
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
                     '-', 'N', 'N', SYSDATE, 'JOUR', :p_site, SYSDATE, :p_by, 'K', :p_tf, :p_cf, :p_tt, :p_ct)",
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
    apiResponse(true, $old ? "Netting voucher {$id} saved." : "Netting voucher {$id} created. Now add its details.", eppNjPage($ctx, 'edit', $id));
} catch (Throwable $e) {
    if ($stored !== '') {
        eppUploadDelete([$stored]);
    }
    eppAcFail($e, "saveNetting", "Unable to save the netting voucher.");
}
