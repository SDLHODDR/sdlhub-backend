<?php
/*
 * IBCA Payment / IBCA Receipt / Fund Transfer: adds a row or changes one.
 * Request:  POST { kind: pay|rcp|fund, id (empty for a new one),
 *                  values: { SITE_CODE_FROM, SITE_CODE_TO, ACCT_CODE_RCP, CCTR_CODE_RCP, ACCT_CODE_PAY, CCTR_CODE_PAY } }
 * Response: { rows, options }; field errors come back as errors: { FIELD: message }.
 */

require_once __DIR__ . "/ctrlCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $k = eppCtrlKind((string)($data['kind'] ?? ''), $empCode);
    [, $fin] = eppAcSite();
    $id = trim((string)($data['id'] ?? ''));
    $isNew = $id === '';
    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $v = [];
    foreach (EPP_CTRL_FIELDS as $f) {
        $v[$f] = eppItemText($in[$f] ?? '');
    }

    $old = null;
    if (!$isNew) {
        $old = ctype_digit($id) ? (multiRec(
            "SELECT ID, ACCT_CODE_RCP, CCTR_CODE_RCP, ACCT_CODE_PAY, CCTR_CODE_PAY FROM {$k['table']}
              WHERE ID = TO_NUMBER(:p_id) AND TRIM(FIN_ENTITY_FROM) = :p_fin",
            [':p_id' => $id, ':p_fin' => $fin]
        )[0] ?? null) : null;
        if (!$old) {
            apiResponse(false, "This row no longer exists. Please reload.", null, 404);
        }
    }
    // A row keeps an account / cost centre that has since been closed.
    $keepAcct = $old ? [trim((string)$old['ACCT_CODE_RCP']), trim((string)$old['ACCT_CODE_PAY'])] : [];
    $keepCctr = $old ? [trim((string)$old['CCTR_CODE_RCP']), trim((string)$old['CCTR_CODE_PAY'])] : [];
    $sites = eppTsCompanySites($fin);
    $accounts = eppTsAccounts($keepAcct);
    $cctrs = eppTsCctrs($keepCctr);

    $errors = [];
    foreach (['SITE_CODE_FROM' => 'site from', 'SITE_CODE_TO' => 'site to'] as $f => $label) {
        if (!eppTsIn($v[$f], $sites)) {
            $errors[$f] = "Please select the {$label}.";
        }
    }
    if (!isset($errors['SITE_CODE_TO']) && $v['SITE_CODE_TO'] === $v['SITE_CODE_FROM']) {
        $errors['SITE_CODE_TO'] = "Site to must be another site.";
    }
    foreach (['ACCT_CODE_RCP' => 'receipt account', 'ACCT_CODE_PAY' => 'payment account'] as $f => $label) {
        if (!eppTsPickable($v[$f], $accounts, $keepAcct)) {
            $errors[$f] = "Please select the {$label}.";
        }
    }
    foreach (['CCTR_CODE_RCP' => 'receipt cost center', 'CCTR_CODE_PAY' => 'payment cost center'] as $f => $label) {
        if (!eppTsPickable($v[$f], $cctrs, $keepCctr)) {
            $errors[$f] = "Please select the {$label}.";
        }
    }
    $dupMsg = "These sites are already set up.";
    if (!$errors) {
        $dup = multiRec(
            "SELECT 1 AS OK FROM {$k['table']}
              WHERE TRIM(FIN_ENTITY_FROM) = :p_fin AND TRIM(FIN_ENTITY_TO) = :p_fin
                AND SITE_CODE_FROM = :p_from AND SITE_CODE_TO = :p_to AND ID <> NVL(TO_NUMBER(:p_id), -1)",
            [':p_fin' => $fin, ':p_from' => $v['SITE_CODE_FROM'], ':p_to' => $v['SITE_CODE_TO'], ':p_id' => $isNew ? null : $id]
        );
        if ($dup) {
            $errors['SITE_CODE_TO'] = $dupMsg;
        }
    }
    eppTsErrors($errors);

    $sizes = eppAcSizes([$k['table']])[$k['table']] ?? [];
    $binds = [
        ':p_from' => $v['SITE_CODE_FROM'], ':p_to' => $v['SITE_CODE_TO'],
        ':p_ar' => $v['ACCT_CODE_RCP'], ':p_cr' => $v['CCTR_CODE_RCP'],
        ':p_ap' => $v['ACCT_CODE_PAY'], ':p_cp' => $v['CCTR_CODE_PAY'],
        ':p_by' => eppAcBy($empCode, $sizes[$k['by']] ?? 10),
    ];
    $status = $k['status'] ? ", STATUS = 'A'" : '';
    try {
        if ($isNew) {
            $binds[':p_fin'] = $fin;
            $cols = "FIN_ENTITY_FROM, FIN_ENTITY_TO, SITE_CODE_FROM, SITE_CODE_TO, ACCT_CODE_RCP, CCTR_CODE_RCP, ACCT_CODE_PAY, CCTR_CODE_PAY, {$k['on']}, {$k['by']}";
            $vals = ":p_fin, :p_fin, :p_from, :p_to, :p_ar, :p_cr, :p_ap, :p_cp, SYSDATE, :p_by";
            if ($k['status']) {
                $cols .= ", STATUS";
                $vals .= ", 'A'";
            }
            if ($k['link']) {
                $cols .= ", LINK_TYPE, AUTO_CONFIRM";
                $vals .= ", 'A', 'N'";
            }
            eppItemExec("INSERT INTO {$k['table']} ({$cols}) VALUES ({$vals})", $binds);
        } else {
            $binds[':p_id'] = $id;
            eppItemExec(
                "UPDATE {$k['table']} SET SITE_CODE_FROM = :p_from, SITE_CODE_TO = :p_to, ACCT_CODE_RCP = :p_ar, CCTR_CODE_RCP = :p_cr,
                        ACCT_CODE_PAY = :p_ap, CCTR_CODE_PAY = :p_cp{$status}, {$k['on']} = SYSDATE, {$k['by']} = :p_by
                  WHERE ID = TO_NUMBER(:p_id)",
                $binds
            );
        }
    } catch (RuntimeException $e) {
        eppTsRollback();
        if ($e->getCode() === 1) {
            apiResponse(false, $dupMsg, null, 400, ['SITE_CODE_TO' => $dupMsg]);
        }
        throw $e;
    }
    eppTsCommit();

    $rows = eppCtrlRows($k, $fin);
    apiResponse(true, $isNew ? "Added successfully." : "Updated successfully.", ['rows' => $rows, 'options' => eppCtrlOptions($rows, $fin)]);
} catch (Throwable $e) {
    eppAcFail($e, "saveAcctCtrl", "Unable to save. Please try again.");
}
