<?php
/*
 * Expense Setup > Column: adds a column to a setup, changes one (length and required only, as
 * before), or deletes one (BCS_EXP_SETUP_COL).
 * Request:  POST { setup, id (empty for a new one), values: { COL_LBL, COL_TYPE, COL_LN, COL_REQ } }
 *           POST { setup, id, delete: true }
 * Response: { setup }; field errors come back as errors: { FIELD: message }.
 * A new column's sequence is the setup's highest plus one. The label is saved as typed.
 */

require_once __DIR__ . "/expSetupCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $setupId = trim((string)($data['setup'] ?? ''));
    $setup = eppExpNeedSetup($setupId);
    $id = trim((string)($data['id'] ?? ''));
    $isNew = $id === '';
    if (!$isNew && !in_array($id, array_column($setup['columns'], 'id'), true)) {
        apiResponse(false, "This column is no longer in the setup. Please reload.", null, 404);
    }

    if (!empty($data['delete'])) {
        if ($isNew) {
            apiResponse(false, "Please choose the column to delete.", null, 400);
        }
        $b = [':p_id' => $id, ':p_s' => $setupId];
        eppItemExec("DELETE FROM BCS_EXP_SETUP_COL WHERE ID = TO_NUMBER(:p_id) AND SETUP_ID = TO_NUMBER(:p_s)", $b);
        eppTsCommit();
        apiResponse(true, "Column deleted successfully.", ['setup' => eppExpSetup($setupId)]);
    }

    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $sizes = eppExpSizes()['BCS_EXP_SETUP_COL'] ?? [];
    $errors = [];
    $label = '';
    $type = '';
    if ($isNew) {
        $label = eppTsText($errors, 'COL_LBL', $in['COL_LBL'] ?? '', 'column name', $sizes['COL_LBL'] ?? 20, true, false);
        $type = eppItemText($in['COL_TYPE'] ?? '');
        if (!eppTsIn($type, EPP_EXP_COL_TYPES)) {
            $errors['COL_TYPE'] = "Please select the data type.";
        }
        if (!isset($errors['COL_LBL']) && in_array(mb_strtoupper($label), array_map(fn($c) => mb_strtoupper(trim($c['label'])), $setup['columns']), true)) {
            $errors['COL_LBL'] = "This setup already has a column with this name.";
        }
    }
    $length = trim((string)($in['COL_LN'] ?? ''));
    $maxLen = $sizes['COL_LN'] ?? 5;
    if ($length === '') {
        $errors['COL_LN'] = "Please enter the length.";
    } elseif (!preg_match('/^\d+$/', $length) || (int)$length < 1 || strlen($length) > $maxLen) {
        $errors['COL_LN'] = "Length must be a whole number from 1 (at most {$maxLen} digits).";
    }
    $req = eppItemText($in['COL_REQ'] ?? '');
    if (!eppTsIn($req, EPP_EXP_COL_REQ)) {
        $errors['COL_REQ'] = "Please select whether it is required.";
    }
    eppTsErrors($errors);

    $by = eppAcBy($empCode, $sizes['CHG_BY'] ?? 15);
    if ($isNew) {
        $b = [':p_s' => $setupId, ':p_l' => $label, ':p_t' => $type, ':p_n' => (string)(int)$length, ':p_r' => $req, ':p_by' => $by];
        eppItemExec(
            "INSERT INTO BCS_EXP_SETUP_COL (SETUP_ID, COL_SEQ, COL_LBL, COL_TYPE, COL_LN, COL_REQ, CHG_ON, CHG_BY)
             SELECT TO_NUMBER(:p_s), NVL(MAX(COL_SEQ), 0) + 1, :p_l, :p_t, :p_n, :p_r, SYSDATE, :p_by
               FROM BCS_EXP_SETUP_COL WHERE SETUP_ID = TO_NUMBER(:p_s)",
            $b
        );
    } else {
        $b = [':p_id' => $id, ':p_n' => (string)(int)$length, ':p_r' => $req, ':p_by' => $by];
        eppItemExec("UPDATE BCS_EXP_SETUP_COL SET COL_LN = :p_n, COL_REQ = :p_r, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)", $b);
    }
    eppTsCommit();
    apiResponse(true, $isNew ? "Column added successfully." : "Column updated successfully.", ['setup' => eppExpSetup($setupId)]);
} catch (Throwable $e) {
    eppAcFail($e, "saveExpSetupCol", "Unable to save. Please try again.");
}
