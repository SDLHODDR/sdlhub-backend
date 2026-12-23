<?php
/*
 * Chart of Account > Account > extra fields (BCS_ACCOUNTS_UDF): adds one, changes one or deletes one.
 * Request:  POST { acct, id (empty for a new one), delete: true to delete,
 *                  values: { UDF_SEQ, UDF_LBL, UDF_TYPE, UDF_LNTH, UDF_REQ } }
 * Response: { udfs }; field errors come back as errors: { FIELD: message }. The ID comes from the trigger.
 */

require_once __DIR__ . "/chartCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $acct = eppItemText($data['acct'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    if ($acct === '' || empty(multiRec("SELECT 1 AS OK FROM BCS_ACCOUNTS WHERE ACCT_CODE = :p_a", [':p_a' => $acct]))) {
        apiResponse(false, "This account no longer exists. Please reload.", null, 404);
    }
    if ($id !== '' && (!ctype_digit($id)
        || empty(multiRec("SELECT 1 AS OK FROM BCS_ACCOUNTS_UDF WHERE ID = :p_id AND ACCT_CODE = :p_a", [':p_id' => $id, ':p_a' => $acct])))) {
        apiResponse(false, "This field no longer exists. Please reload.", null, 404);
    }

    if (!empty($data['delete'])) {
        if ($id === '') {
            apiResponse(false, "Please choose the field to delete.", null, 400);
        }
        $b = [':p_id' => $id, ':p_a' => $acct];
        eppItemExec("DELETE FROM BCS_ACCOUNTS_UDF WHERE ID = :p_id AND ACCT_CODE = :p_a", $b);
        oci_commit($sql___func___con);
        apiResponse(true, "Field deleted successfully.", ['udfs' => eppCoaUdfs($acct)]);
    }

    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $v = [
        'UDF_SEQ'  => trim((string)($in['UDF_SEQ'] ?? '')),
        'UDF_LBL'  => trim(preg_replace('/\s+/u', ' ', (string)($in['UDF_LBL'] ?? ''))),
        'UDF_TYPE' => eppItemText($in['UDF_TYPE'] ?? ''),
        'UDF_LNTH' => trim((string)($in['UDF_LNTH'] ?? '')),
        'UDF_REQ'  => eppItemText($in['UDF_REQ'] ?? ''),
    ];
    $sizes = eppCoaSizes()['BCS_ACCOUNTS_UDF'] ?? [];

    $errors = [];
    if ($v['UDF_SEQ'] === '') {
        $errors['UDF_SEQ'] = "Please enter the sequence.";
    } elseif ($err = eppItemNumError($v['UDF_SEQ'], $sizes['UDF_SEQ'] ?? [2, 0], 'sequence', true)) {
        $errors['UDF_SEQ'] = $err;
    }
    if ($v['UDF_LBL'] === '') {
        $errors['UDF_LBL'] = "Please enter the label.";
    } elseif (mb_strlen($v['UDF_LBL']) > ($sizes['UDF_LBL'] ?? 30)) {
        $errors['UDF_LBL'] = "Label can be at most " . ($sizes['UDF_LBL'] ?? 30) . " characters.";
    }
    if (!eppCoaIn($v['UDF_TYPE'], EPP_COA_UDF_TYPES)) {
        $errors['UDF_TYPE'] = "Please select the type.";
    }
    if ($v['UDF_LNTH'] === '') {
        $errors['UDF_LNTH'] = "Please enter the length.";
    } elseif ($err = eppItemNumError($v['UDF_LNTH'], $sizes['UDF_LNTH'] ?? [5, 0], 'length', true)) {
        $errors['UDF_LNTH'] = $err;
    } elseif ((int)$v['UDF_LNTH'] < 1) {
        $errors['UDF_LNTH'] = "Length must be at least 1.";
    }
    if (!in_array($v['UDF_REQ'], ['Y', 'N'], true)) {
        $errors['UDF_REQ'] = "Please select whether it is mandatory.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $binds = [
        ':p_a'    => $acct,
        ':p_seq'  => $v['UDF_SEQ'],
        ':p_lbl'  => $v['UDF_LBL'],
        ':p_type' => $v['UDF_TYPE'],
        ':p_len'  => $v['UDF_LNTH'],
        ':p_req'  => $v['UDF_REQ'],
        ':p_by'   => eppAcBy($empCode, $sizes['CHG_BY'] ?? 10),
    ];
    $seq = eppItemNumSql(':p_seq');
    $len = eppItemNumSql(':p_len');
    if ($id === '') {
        eppItemExec(
            "INSERT INTO BCS_ACCOUNTS_UDF (ID, ACCT_CODE, UDF_SEQ, UDF_LBL, UDF_TYPE, UDF_LNTH, UDF_REQ, CHG_ON, CHG_BY)
             VALUES (NULL, :p_a, {$seq}, :p_lbl, :p_type, {$len}, :p_req, SYSDATE, :p_by)",
            $binds
        );
    } else {
        $binds[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_ACCOUNTS_UDF SET UDF_SEQ = {$seq}, UDF_LBL = :p_lbl, UDF_TYPE = :p_type, UDF_LNTH = {$len},
                    UDF_REQ = :p_req, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = :p_id AND ACCT_CODE = :p_a",
            $binds
        );
    }
    oci_commit($sql___func___con);
    apiResponse(true, $id === '' ? "Field added successfully." : "Field updated successfully.", ['udfs' => eppCoaUdfs($acct)]);
} catch (Throwable $e) {
    eppAcFail($e, "saveAccountUdf", "Unable to save. Please try again.");
}
