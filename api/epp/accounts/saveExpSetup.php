<?php
/*
 * Expense Setup: adds a setup or changes one (BCS_EXP_SETUP).
 * Request:  POST { id (empty for a new one), values: { DESCR, EXP_TYPE } }
 * Response: { id, list, setup }; field errors come back as errors: { FIELD: message }.
 */

require_once __DIR__ . "/expSetupCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $id = trim((string)($data['id'] ?? ''));
    $isNew = $id === '';
    if (!$isNew) {
        eppExpNeedSetup($id);
    }
    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $sizes = eppExpSizes()['BCS_EXP_SETUP'] ?? [];
    $errors = [];
    $descr = eppTsText($errors, 'DESCR', $in['DESCR'] ?? '', 'description', $sizes['DESCR'] ?? 100);
    $type = eppItemText($in['EXP_TYPE'] ?? '');
    if ($type !== '' && !eppTsIn($type, EPP_EXP_TYPES)) {
        $errors['EXP_TYPE'] = "Please select a listed type.";
    }
    if (!isset($errors['DESCR']) && multiRec(
        "SELECT 1 AS OK FROM BCS_EXP_SETUP WHERE UPPER(TRIM(DESCR)) = :p_d AND ID <> NVL(TO_NUMBER(:p_id), -1)",
        [':p_d' => $descr, ':p_id' => $isNew ? null : $id]
    )) {
        $errors['DESCR'] = "This description already exists.";
    }
    eppTsErrors($errors);

    $binds = [':p_d' => $descr, ':p_t' => $type === '' ? null : $type, ':p_by' => eppAcBy($empCode, $sizes['CHG_BY'] ?? 15)];
    if ($isNew) {
        $binds[':p_new'] = '';
        eppTaskExec(
            "INSERT INTO BCS_EXP_SETUP (DESCR, EXP_TYPE, CHG_ON, CHG_BY) VALUES (:p_d, :p_t, SYSDATE, :p_by) RETURNING TO_CHAR(ID) INTO :p_new",
            $binds,
            [':p_new']
        );
        $id = (string)$binds[':p_new'];
    } else {
        $binds[':p_id'] = $id;
        eppItemExec("UPDATE BCS_EXP_SETUP SET DESCR = :p_d, EXP_TYPE = :p_t, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)", $binds);
    }
    eppTsCommit();
    apiResponse(true, $isNew ? "Expense setup added successfully." : "Expense setup updated successfully.", [
        'id'    => $id,
        'list'  => eppExpList(),
        'setup' => eppExpSetup($id),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "saveExpSetup", "Unable to save. Please try again.");
}
