<?php
/*
 * Instrument: the changes (saved straight away, no task).
 * Request:  POST { action: "save", id ("" for a new one), code, descr, make, freq, sop, asset, calLabel, maintLabel,
 *                  cal: [parameter], maint: [parameter] }
 *           POST { action: "delete", id }   only while it has no test
 * Response: { instrument (null after delete), list }
 * Errors:   code, descr, make, freq, sop, asset, calLabel, maintLabel, cal, maint, "cal.<n>", "maint.<n>"
 */

require_once __DIR__ . "/instrumentCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppInsAccess($empCode, true);
    $site = eppInsSite();
    $action = (string)($data['action'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    $old = $id === '' ? null : eppInsLoad($site, $id);
    if ($id !== '' && !$old) {
        apiResponse(false, "This instrument isn't an instrument of {$site}.", null, 404);
    }
    $by = mb_substr(mb_strtoupper($empCode), 0, 15);

    if ($action === 'save') {
        [$v, $errors] = eppInsCheck(is_array($data) ? $data : [], $site, $id);
        if ($errors) {
            apiResponse(false, reset($errors), null, 400, $errors);
        }
        $b = [
            ':p_code' => $v['code'], ':p_descr' => $v['descr'], ':p_make' => $v['make'] === '' ? null : $v['make'],
            ':p_freq' => $v['freq'], ':p_sop' => $v['sop'], ':p_asset' => $v['asset'],
            ':p_cl' => $v['calLabel'] === '' ? null : $v['calLabel'], ':p_cr' => (string)count($v['cal']),
            ':p_ml' => $v['maintLabel'] === '' ? null : $v['maintLabel'], ':p_mr' => (string)count($v['maint']),
            ':p_by' => $by,
        ];
        if ($old) {
            $b[':p_id'] = $id;
            eppTaskExec(
                "UPDATE BCS_QC_INSTRU SET CODE = :p_code, DESCR = :p_descr, MAKE = :p_make, FREQ = TO_NUMBER(:p_freq),
                        SOP_REF = :p_sop, ASSET_REF = :p_asset, TSTPMTR_LABEL = :p_cl, TSTPMTR_RANGE = TO_NUMBER(:p_cr),
                        PRVMNT_LABEL = :p_ml, PRVMNT_RANGE = TO_NUMBER(:p_mr), CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE ID = :p_id",
                $b
            );
        } else {
            $b += [':p_site' => $site, ':p_new' => ''];
            eppTaskExec(
                "INSERT INTO BCS_QC_INSTRU (CODE, DESCR, SITE_CODE, MAKE, FREQ, SOP_REF, ASSET_REF, TSTPMTR_LABEL, TSTPMTR_RANGE,
                                            PRVMNT_LABEL, PRVMNT_RANGE, CHG_ON, CHG_BY)
                 VALUES (:p_code, :p_descr, :p_site, :p_make, TO_NUMBER(:p_freq), :p_sop, :p_asset, :p_cl, TO_NUMBER(:p_cr),
                         :p_ml, TO_NUMBER(:p_mr), SYSDATE, :p_by)
                 RETURNING ID INTO :p_new",
                $b,
                [':p_new']
            );
            $id = trim((string)$b[':p_new']);
            if ($id === '') {
                throw new RuntimeException("No ID for the new instrument.");
            }
        }
        eppInsSaveParams($id, $v);
        oci_commit($sql___func___con);
        apiResponse(true, "Instrument {$v['code']} saved.", ['instrument' => eppInsLoad($site, $id), 'list' => eppInsList($site)]);
    }

    if ($action === 'delete') {
        if (!$old) {
            apiResponse(false, "Please select the instrument.", null, 400);
        }
        if ($old['tests'] > 0) {
            apiResponse(false, "{$old['code']} has {$old['tests']} calibration / maintenance test(s), so it can't be deleted.", null, 400);
        }
        foreach (EPP_INS_KINDS as [$table]) {
            $b = [':p_id' => $id];
            eppTaskExec("DELETE FROM {$table} WHERE QCINST_ID = :p_id", $b);
        }
        $b = [':p_id' => $id, ':p_site' => $site];
        if (eppTaskExec(
            "DELETE FROM BCS_QC_INSTRU I WHERE I.ID = :p_id AND I.SITE_CODE = :p_site
                AND NOT EXISTS (SELECT 1 FROM BCS_QC_INSTRU_TEST T WHERE T.QCINST_ID = I.ID)",
            $b
        ) === 0) {
            oci_rollback($sql___func___con);
            apiResponse(false, "{$old['code']} now has a test, so it can't be deleted.", null, 409);
        }
        oci_commit($sql___func___con);
        apiResponse(true, "Instrument {$old['code']} deleted.", ['instrument' => null, 'list' => eppInsList($site)]);
    }

    apiResponse(false, "Invalid action.", null, 400);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveInstrument: " . $e->getMessage());
    apiResponse(false, "Unable to save the instrument. Please try again.", null, 500);
}
