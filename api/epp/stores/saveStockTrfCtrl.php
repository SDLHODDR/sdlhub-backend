<?php
/*
 * Stock Transfer Control: adds a row, or changes one (id).
 * Request:  POST { id?, siteFrom, siteTo, acctRcp, cctrRcp, acctPay, cctrPay }
 * Response: { id, list }
 *
 * Both sites must be the finance entity's and differ; one row per site pair (as before); the accounts are required and
 * must be active, the cost centres are optional (active when given).
 */

require_once __DIR__ . "/stockTrfCtrlCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppStcAccess($empCode, true);
    $fe = eppStcFinEntity();
    $opts = eppStcOptions($fe);
    $in = fn($k) => mb_strtoupper(trim((string)($data[$k] ?? '')));
    $id = trim((string)($data['id'] ?? ''));
    $v = [
        'siteFrom' => $in('siteFrom'), 'siteTo' => $in('siteTo'),
        'acctRcp' => $in('acctRcp'), 'cctrRcp' => $in('cctrRcp'),
        'acctPay' => $in('acctPay'), 'cctrPay' => $in('cctrPay'),
    ];
    $has = fn($list, $val) => in_array($val, array_column($list, 'value'), true);

    if ($id !== '' && !multiRec("SELECT 1 AS OK FROM BCS_STOCK_TRANSFER_CTRL WHERE ID = :p_id AND FIN_ENTITY_FROM = :p_fe",
            [':p_id' => $id, ':p_fe' => $fe])) {
        apiResponse(false, "This row wasn't found for the chosen company's finance entity.", null, 404);
    }

    $errors = [];
    foreach (['siteFrom' => 'site from', 'siteTo' => 'site to'] as $k => $what) {
        if ($v[$k] === '') {
            $errors[$k] = "Please select the {$what}.";
        } elseif (!$has($opts['sites'], $v[$k])) {
            $errors[$k] = "Please select a site of finance entity {$fe}.";
        }
    }
    if (!isset($errors['siteTo']) && $v['siteFrom'] !== '' && $v['siteFrom'] === $v['siteTo']) {
        $errors['siteTo'] = "Site to must differ from site from.";
    }
    foreach (['acctRcp' => 'receipt', 'acctPay' => 'payment'] as $k => $what) {
        if ($v[$k] === '') {
            $errors[$k] = "Please select the {$what} account.";
        } elseif (!$has($opts['accounts'], $v[$k])) {
            $errors[$k] = "Please select an active account.";
        }
    }
    foreach (['cctrRcp', 'cctrPay'] as $k) {
        if ($v[$k] !== '' && !$has($opts['cctrs'], $v[$k])) {
            $errors[$k] = "Please select an active cost centre.";
        }
    }
    if (!$errors) {
        $dup = multiRec(
            "SELECT ID FROM BCS_STOCK_TRANSFER_CTRL
              WHERE FIN_ENTITY_FROM = :p_fe AND FIN_ENTITY_TO = :p_fe AND SITE_CODE_FROM = :p_from AND SITE_CODE_TO = :p_to
                AND (:p_id IS NULL OR ID <> :p_id)",
            [':p_fe' => $fe, ':p_from' => $v['siteFrom'], ':p_to' => $v['siteTo'], ':p_id' => $id === '' ? null : $id]
        );
        if ($dup) {
            $errors['siteTo'] = "{$v['siteFrom']} → {$v['siteTo']} already exists.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $b = [
        ':p_from' => $v['siteFrom'], ':p_to' => $v['siteTo'],
        ':p_ar' => $v['acctRcp'], ':p_cr' => $v['cctrRcp'] ?: null, ':p_ap' => $v['acctPay'], ':p_cp' => $v['cctrPay'] ?: null,
        ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10),
    ];
    if ($id !== '') {
        $b[':p_id'] = $id;
        eppTaskExec(
            "UPDATE BCS_STOCK_TRANSFER_CTRL SET SITE_CODE_FROM = :p_from, SITE_CODE_TO = :p_to, ACCT_CODE_RCP = :p_ar,
                    CCTR_CODE_RCP = :p_cr, ACCT_CODE_PAY = :p_ap, CCTR_CODE_PAY = :p_cp, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = :p_id",
            $b
        );
        $msg = "{$v['siteFrom']} → {$v['siteTo']} updated.";
    } else {
        $b[':p_fe'] = $fe;
        eppTaskExec(
            "INSERT INTO BCS_STOCK_TRANSFER_CTRL (FIN_ENTITY_FROM, FIN_ENTITY_TO, SITE_CODE_FROM, SITE_CODE_TO, ACCT_CODE_RCP,
                                                  CCTR_CODE_RCP, ACCT_CODE_PAY, CCTR_CODE_PAY, STATUS, CHG_ON, CHG_BY)
             VALUES (:p_fe, :p_fe, :p_from, :p_to, :p_ar, :p_cr, :p_ap, :p_cp, 'A', SYSDATE, :p_by)",
            $b
        );
        $msg = "{$v['siteFrom']} → {$v['siteTo']} added.";
    }
    oci_commit($sql___func___con);

    $list = eppStcList($fe);
    $saved = array_values(array_filter($list, fn($r) => $r['siteFrom'] === $v['siteFrom'] && $r['siteTo'] === $v['siteTo']));
    apiResponse(true, $msg, ['id' => $saved[0]['id'] ?? $id, 'list' => $list]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveStockTrfCtrl: " . $e->getMessage());
    apiResponse(false, "Unable to save the stock transfer control. Please try again.", null, 500);
}
