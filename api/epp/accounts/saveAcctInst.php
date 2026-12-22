<?php
/*
 * A/c Instruction: adds a row, changes one, or deletes one.
 * Request:  POST { filter: { site, series, tranRef, ordType }, id (empty for a new one),
 *                  values: { PARAM_ID, ACCT_CODE, ACTION, STATUS } }
 *           POST { filter, id, delete: true }
 * Response: { filter, rows, accounts }; field errors come back as errors: { FIELD: message }.
 *
 * A new row gets the search's site, series, reference and order type; a changed one keeps its
 * own. A parameter is used once per site / series / reference / order type (rows already
 * sharing one on live keep it when changed).
 */

require_once __DIR__ . "/acctInstCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $opts = eppAciOptions();
    $f = eppAciFilter(is_array($data['filter'] ?? null) ? $data['filter'] : [], $opts);
    $id = trim((string)($data['id'] ?? ''));
    $isNew = $id === '';
    $answer = function (string $message) use ($f) {
        $rows = eppAciRows($f);
        apiResponse(true, $message, ['filter' => $f, 'rows' => $rows, 'accounts' => eppTsAccounts(array_column($rows, 'acct'))]);
    };

    $old = null;
    if (!$isNew) {
        $old = ctype_digit($id) ? (multiRec(
            "SELECT ID, SITE_CODE, ITEM_SER, TRAN_REF, ORD_TYPE, PARAM_ID, ACCT_CODE FROM BCS_ACCT_INST WHERE ID = TO_NUMBER(:p_id)",
            [':p_id' => $id]
        )[0] ?? null) : null;
        if (!$old) {
            apiResponse(false, "This row no longer exists. Please reload.", null, 404);
        }
    }

    if (!empty($data['delete'])) {
        if ($isNew) {
            apiResponse(false, "Please choose the row to delete.", null, 400);
        }
        $b = [':p_id' => $id];
        eppItemExec("DELETE FROM BCS_ACCT_INST WHERE ID = TO_NUMBER(:p_id)", $b);
        eppTsCommit();
        $answer("Deleted successfully.");
    }

    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $v = [
        'PARAM_ID'  => eppItemText($in['PARAM_ID'] ?? ''),
        'ACCT_CODE' => eppItemText($in['ACCT_CODE'] ?? ''),
        'ACTION'    => eppItemText($in['ACTION'] ?? ''),
        'STATUS'    => eppItemText($in['STATUS'] ?? ''),
    ];
    // The row's own key: the search's for a new row, its own when changed.
    $key = $old ? [
        'site'    => trim((string)$old['SITE_CODE']),
        'series'  => trim((string)$old['ITEM_SER']),
        'tranRef' => trim((string)$old['TRAN_REF']),
        'ordType' => trim((string)($old['ORD_TYPE'] ?? '')),
    ] : $f;
    $keptAcct = $old ? [trim((string)($old['ACCT_CODE'] ?? ''))] : [];
    $accounts = eppTsAccounts($keptAcct);

    $errors = [];
    if (!eppTsIn($v['PARAM_ID'], $opts['params'])) {
        $errors['PARAM_ID'] = "Please select the parameter ID.";
    } elseif (!$old || $v['PARAM_ID'] !== trim((string)$old['PARAM_ID'])) {
        $used = multiRec(
            "SELECT 1 AS OK FROM BCS_ACCT_INST
              WHERE SITE_CODE = :p_site AND ITEM_SER = :p_ser AND TRAN_REF = :p_ref AND NVL(ORD_TYPE, '~') = NVL(:p_ord, '~')
                AND PARAM_ID = :p_param AND ID <> NVL(TO_NUMBER(:p_id), -1) AND ROWNUM = 1",
            [':p_site' => $key['site'], ':p_ser' => $key['series'], ':p_ref' => $key['tranRef'],
             ':p_ord' => $key['ordType'] === '' ? null : $key['ordType'], ':p_param' => $v['PARAM_ID'], ':p_id' => $isNew ? null : $id]
        );
        if ($used) {
            $errors['PARAM_ID'] = "{$v['PARAM_ID']} is already set up here.";
        }
    }
    if (!eppTsPickable($v['ACCT_CODE'], $accounts, $keptAcct)) {
        $errors['ACCT_CODE'] = "Please select the account.";
    }
    if (!eppTsIn($v['ACTION'], EPP_ACI_ACTIONS)) {
        $errors['ACTION'] = "Please select debit or credit.";
    }
    if (!eppTsIn($v['STATUS'], EPP_TS_STATUSES)) {
        $errors['STATUS'] = "Please select the status.";
    }
    eppTsErrors($errors);

    $sizes = eppAcSizes(['BCS_ACCT_INST'])['BCS_ACCT_INST'] ?? [];
    $descr = trim((string)(multiRec("SELECT DESCR FROM BCS_ACCOUNTS WHERE ACCT_CODE = :p_a", [':p_a' => $v['ACCT_CODE']])[0]['DESCR'] ?? ''));
    $binds = [
        ':p_param'  => $v['PARAM_ID'],
        ':p_pdescr' => mb_substr($descr, 0, $sizes['PARAM_DESC'] ?? 100),
        ':p_acct'   => $v['ACCT_CODE'],
        ':p_action' => $v['ACTION'],
        ':p_status' => $v['STATUS'],
        ':p_by'     => eppAcBy($empCode, $sizes['CHG_BY'] ?? 10),
    ];
    if ($isNew) {
        $binds += [':p_ref' => $key['tranRef'], ':p_site' => $key['site'], ':p_ser' => $key['series'], ':p_ord' => $key['ordType'] === '' ? null : $key['ordType']];
        eppItemExec(
            "INSERT INTO BCS_ACCT_INST (TRAN_REF, SITE_CODE, ITEM_SER, PARAM_ID, PARAM_DESC, ACCT_CODE, ACTION, STATUS, CHG_ON, CHG_BY, ORD_TYPE)
             VALUES (:p_ref, :p_site, :p_ser, :p_param, :p_pdescr, :p_acct, :p_action, :p_status, SYSDATE, :p_by, :p_ord)",
            $binds
        );
    } else {
        $binds[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_ACCT_INST SET PARAM_ID = :p_param, PARAM_DESC = :p_pdescr, ACCT_CODE = :p_acct, ACTION = :p_action,
                    STATUS = :p_status, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id)",
            $binds
        );
    }
    eppTsCommit();
    $answer($isNew ? "Added successfully." : "Updated successfully.");
} catch (Throwable $e) {
    eppAcFail($e, "saveAcctInst", "Unable to save. Please try again.");
}
