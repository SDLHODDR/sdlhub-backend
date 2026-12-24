<?php
/*
 * EPP > Accounts > Asset > Add Asset (old asset_add.php + asset_add_sv.php + asset_merge_details.php): the assets of a
 * GRN of item series AS.
 *
 * Flow (as the old pages):
 *   GRN authorized (prcCommon.php)      → task "add_asset" (TRAN_CODE = GRN)
 *   add_asset opened                   → one BCS_ASSET_REGISTER_DET row per unit of each GRN line (STATUS 'N')
 *   Save                               → each row's action: A New Asset, M Merge with New Asset (another A row of the
 *                                        GRN; ASSET_DET_ID = that row), O Merge with Existing Asset (ASSET_DET_ID =
 *                                        BCS_ASSET_REGISTER.ID), N Not an Asset Item
 *   Send For Authorization             → rows STATUS 'T' + TASK_ID, task "add_asset_conf"; add_asset closed
 *   add_asset_conf Authorize           → A: a BCS_ASSET_REGISTER asset (code from GET_ASSET_CODE) with its M rows' values;
 *                                        M: the A row's asset code; O: the values added to the existing asset; rows 'A'
 *   add_asset_conf Reject              → rows back to 'N', add_asset opened again (the old reject left them 'T' for good)
 *
 * Not carried over (old bugs): an M row before its A row got no asset code; an A row's total also took O rows whose
 * asset ID matched its row ID; RESIDUAL_VALUE_COMP of an existing asset was rebuilt from RESIDUAL_VALUE_IT.
 * Kept as old: new assets get ALOC_CODE 'SDLHO', ASSET_TYPE 'L', CURR_CODE 'INR', DEPR_TYPE 'N', STATUS 'N'.
 * Opened from the menu: a GRN of the site picked from the list (GRNs with asset rows, and authorized AS GRNs without
 * them yet: picking one makes its rows, as the old page's Get Data); the same Save / Send for users with the menu,
 * and Send closes the GRN's open add_asset task.
 */

require_once __DIR__ . "/acctCommon.php";        // eppAcBy
require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess, eppItemNumSql

const EPP_AAD_PROC = 'asset_add.php';
const EPP_AAD_SCREEN = 'Add Asset';
const EPP_AAD_TASK = 'add_asset';
const EPP_AAD_CONF = 'add_asset_conf';
const EPP_AAD_ACTIONS = ['A' => 'New Asset', 'M' => 'Merge with New Asset', 'O' => 'Merge with Existing Asset', 'N' => 'Not an Asset Item'];
const EPP_AAD_STATUS = ['N' => 'New', 'T' => 'Sent for authorization', 'A' => 'Authorized'];
const EPP_AAD_NUM = "'FM9999999999990.000'";

function eppAadT($v): string
{
    return trim((string)($v ?? ''));
}

/** Stops with a message (the transaction is rolled back). */
function eppAadFail(string $message, array $errors = [], int $code = 400): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message, null, $code, $errors);
}

/** The GRN's header: {grn, date, invoiceNo, invoiceDate, po, suppCode, supplier, site} or null. */
function eppAadGrn(string $grn): ?array
{
    $r = multiRec(
        "SELECT R.TRAN_ID, TO_CHAR(R.TRAN_DATE, 'DD-Mon-YYYY') AS TRAN_DT, R.INVOICE_NO,
                TO_CHAR(R.INVOICE_DATE, 'DD-Mon-YYYY') AS INV_DT, R.PURC_ORDER, R.SUPP_CODE, S.SUPP_NAME, R.SITE_CODE
           FROM BCS_PO_RECEIPT R LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = R.SUPP_CODE
          WHERE R.TRAN_ID = :p_grn",
        [':p_grn' => $grn]
    );
    if (empty($r)) {
        return null;
    }
    $x = $r[0];
    return [
        'grn' => eppAadT($x['TRAN_ID']), 'date' => eppAadT($x['TRAN_DT']), 'invoiceNo' => eppAadT($x['INVOICE_NO']),
        'invoiceDate' => eppAadT($x['INV_DT']), 'po' => eppAadT($x['PURC_ORDER']), 'suppCode' => eppAadT($x['SUPP_CODE']),
        'supplier' => eppAadT($x['SUPP_NAME']), 'site' => eppAadT($x['SITE_CODE']),
    ];
}

/** The GRN's asset rows: [{id, item, descr, qty, rate, tax, net, action, target, targetText, assetCode, status}]. */
function eppAadRows(string $grn): array
{
    $n = EPP_AAD_NUM;
    return array_map(fn($r) => [
        'id' => eppAadT($r['ID']), 'item' => eppAadT($r['ITEM_CODE']), 'descr' => eppAadT($r['DESCR']) ?: eppAadT($r['ITEM_CODE']),
        'qty' => eppAadT($r['QTY']), 'rate' => eppAadT($r['RATE']), 'tax' => eppAadT($r['TAX']), 'net' => eppAadT($r['NET']),
        'action' => eppAadT($r['ACTION_TYPE']), 'target' => eppAadT($r['ASSET_DET_ID']),
        'targetText' => eppAadT($r['O_TEXT']), 'assetCode' => eppAadT($r['ASSET_CODE']), 'status' => eppAadT($r['STATUS']),
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, D.ITEM_CODE, UTILITY_PROC.GET_ITEM_DESC(D.ITEM_CODE) AS DESCR,
                TO_CHAR(D.QUANTITY, {$n}) AS QTY, TO_CHAR(D.RATE, {$n}) AS RATE, TO_CHAR(D.TAX_AMT, {$n}) AS TAX,
                TO_CHAR(D.TOTAL_AMOUNT, {$n}) AS NET, TRIM(D.ACTION_TYPE) AS ACTION_TYPE, TO_CHAR(D.ASSET_DET_ID) AS ASSET_DET_ID,
                D.ASSET_CODE, TRIM(D.STATUS) AS STATUS,
                CASE WHEN TRIM(D.ACTION_TYPE) = 'O' THEN
                     (SELECT MAX(A.ASSET_CODE || ' - ' || A.DESCR) FROM BCS_ASSET_REGISTER A WHERE A.ID = D.ASSET_DET_ID) END AS O_TEXT
           FROM BCS_ASSET_REGISTER_DET D
          WHERE D.TRAN_ID = :p_grn
          ORDER BY D.ID",
        [':p_grn' => $grn]
    ) ?: []);
}

/** The rows' status ('' = none yet): all rows of a GRN move together. */
function eppAadStatus(array $rows): string
{
    foreach (['T', 'A'] as $s) {
        if (in_array($s, array_column($rows, 'status'), true)) {
            return $s;
        }
    }
    return $rows ? 'N' : '';
}

/** Assets of the site a row may be merged with: [{value: ID, label}]. */
function eppAadAssets(string $site): array
{
    return array_map(fn($r) => ['value' => eppAadT($r['ID']), 'label' => eppAadT($r['ASSET_CODE']) . ' - ' . eppAadT($r['DESCR'])], multiRec(
        "SELECT TO_CHAR(ID) AS ID, ASSET_CODE, DESCR FROM BCS_ASSET_REGISTER WHERE SITE_CODE = :p_site ORDER BY ASSET_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/** GRNs of the site with asset rows, and authorized AS GRNs without them (the menu's picker): [{value, label, status}], latest first. */
function eppAadList(string $site): array
{
    return array_map(fn($r) => [
        'value' => eppAadT($r['TRAN_ID']),
        'label' => eppAadT($r['TRAN_ID']) . (eppAadT($r['SUPP_NAME']) !== '' ? ' - ' . eppAadT($r['SUPP_NAME']) : ''),
        'status' => eppAadT($r['ST']),
        'statusText' => EPP_AAD_STATUS[eppAadT($r['ST'])] ?? 'Not started',
        'date' => eppAadT($r['TRAN_DT']), 'supplier' => eppAadT($r['SUPP_NAME']), 'po' => eppAadT($r['PURC_ORDER']),
        'rows' => (int)$r['N'],
        'changedOn' => eppAadT($r['CHG_TXT']), 'changedBy' => eppAadT($r['BY_NAME']), 'changedKey' => eppAadT($r['CHG_KEY']),
    ], multiRec(
        "SELECT * FROM (
            SELECT R.TRAN_ID, TO_CHAR(R.TRAN_DATE, 'DD-Mon-YYYY') AS TRAN_DT, R.PURC_ORDER, S.SUPP_NAME,
                   CASE WHEN X.T > 0 THEN 'T' WHEN X.A > 0 THEN 'A' WHEN X.N > 0 THEN 'N' END AS ST, NVL(X.N, 0) AS N,
                   TO_CHAR(X.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(X.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                   NVL(GET_EMP_NAME(X.CHG_BY), X.CHG_BY) AS BY_NAME
              FROM BCS_PO_RECEIPT R
              LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = R.SUPP_CODE
              LEFT JOIN (SELECT D.TRAN_ID, COUNT(*) AS N, SUM(CASE WHEN TRIM(D.STATUS) = 'T' THEN 1 ELSE 0 END) AS T,
                                SUM(CASE WHEN TRIM(D.STATUS) = 'A' THEN 1 ELSE 0 END) AS A, MAX(D.CHG_ON) AS CHG_ON,
                                MAX(D.CHG_BY) KEEP (DENSE_RANK LAST ORDER BY D.CHG_ON) AS CHG_BY
                           FROM BCS_ASSET_REGISTER_DET D WHERE D.SITE_CODE = :p_site GROUP BY D.TRAN_ID) X ON X.TRAN_ID = R.TRAN_ID
             WHERE R.SITE_CODE = :p_site
               AND ((TRIM(R.ITEM_SER) = 'AS' AND TRIM(R.STATUS) = 'C') OR X.TRAN_ID IS NOT NULL)
             ORDER BY R.TRAN_DATE DESC, R.TRAN_ID DESC)
          WHERE ROWNUM <= 500",
        [':p_site' => $site]
    ) ?: []);
}

/**
 * First opening of the add_asset task: a row per unit of each GRN line (as the old page). Units already made into
 * assets from this GRN are left out (as the old Get Data). A line of a part quantity gets one row with the whole line.
 * Doesn't commit.
 */
function eppAadPrepare(string $grn, string $empCode): void
{
    if (!empty(multiRec("SELECT 1 AS X FROM BCS_ASSET_REGISTER_DET WHERE TRAN_ID = :p_grn AND ROWNUM = 1", [':p_grn' => $grn]))) {
        return;
    }
    $lines = multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, D.ITEM_CODE, TO_CHAR(D.QUANTITY, " . EPP_AAD_NUM . ") AS QTY
           FROM BCS_PO_RECEIPT_DETAILS D WHERE D.TRAN_ID = :p_grn ORDER BY D.ID",
        [':p_grn' => $grn]
    ) ?: [];
    $by = eppAcBy($empCode);
    $made = [];
    foreach ($lines as $l) {
        $qty = (float)$l['QTY'];
        if ($qty <= 0) {
            continue;
        }
        $item = eppAadT($l['ITEM_CODE']);
        $made[$item] ??= (int)(multiRec(
            "SELECT COUNT(*) AS N FROM BCS_ASSET_REGISTER WHERE TRAN_ID_CREATE = :p_grn AND ITEM_CODE = :p_item",
            [':p_grn' => $grn, ':p_item' => $item]
        )[0]['N'] ?? 0);
        $whole = $qty == floor($qty);
        $units = $whole ? (int)$qty : 1;
        $skip = min($units, $made[$item]);
        $made[$item] -= $skip;
        for ($i = $skip; $i < $units; $i++) {
            $b = [':p_line' => (string)$l['ID'], ':p_whole' => $whole ? 'Y' : 'N', ':p_by' => $by];
            eppTaskExec(
                "INSERT INTO BCS_ASSET_REGISTER_DET
                        (ACTION_TYPE, ASSET_CODE, TRAN_SER, TRAN_ID, ASSET_DET_ID, TRAN_DATE, ITEM_CODE, BATCH_NO, QUANTITY, UNIT, RATE,
                         ORGINAL_VALUE, TAX_AMT, OTHER_CHGS, EXCISE_AMT, COMM_CHGS, INSTALL_CHGS, INSUR_CHGS, TOTAL_AMOUNT,
                         TASK_ID, STATUS, CHG_ON, CHG_BY, AUTH_ON, AUTH_BY, SITE_CODE)
                 SELECT NULL, NULL, 'P-RCP', R.TRAN_ID, NULL, R.TRAN_DATE, D.ITEM_CODE, D.BATCH_NO,
                        CASE WHEN :p_whole = 'Y' THEN 1 ELSE D.QUANTITY END, D.UNIT, D.RATE,
                        ROUND(NVL(D.AMOUNT, 0) / CASE WHEN :p_whole = 'Y' THEN D.QUANTITY ELSE 1 END, 3),
                        ROUND(NVL(D.TAX_AMT, 0) / CASE WHEN :p_whole = 'Y' THEN D.QUANTITY ELSE 1 END, 3), 0, 0, 0, 0, 0,
                        ROUND(NVL(D.NET_AMT, 0) / CASE WHEN :p_whole = 'Y' THEN D.QUANTITY ELSE 1 END, 3),
                        NULL, 'N', SYSDATE, :p_by, NULL, NULL, R.SITE_CODE
                   FROM BCS_PO_RECEIPT_DETAILS D JOIN BCS_PO_RECEIPT R ON R.TRAN_ID = D.TRAN_ID
                  WHERE D.ID = TO_NUMBER(:p_line)",
                $b
            );
        }
    }
}

/** The open task of this page the user works on: [task, grn]. Stops with a 4xx response otherwise. */
function eppAadTaskFor(string $taskId, string $empCode): array
{
    $task = eppTaskLoad($taskId, $empCode);
    if (!$task || !in_array($task['group'], [EPP_AAD_TASK, EPP_AAD_CONF], true)) {
        apiResponse(false, "This add asset task wasn't found.", null, 404);
    }
    $grn = eppAadGrn($task['tranCode']);
    if (!$grn) {
        apiResponse(false, "This task's GRN wasn't found.", null, 404);
    }
    return [$task, $grn];
}

/** The page's data. $task: the task it was opened from (null from the menu); $menuEdit: the user has the menu. */
function eppAadView(?array $grn, ?array $task, string $site, bool $menuEdit = false): array
{
    $rows = $grn ? eppAadRows($grn['grn']) : [];
    $status = eppAadStatus($rows);
    $working = $task ? $task['group'] === EPP_AAD_TASK && $task['status'] === 'O' && $task['canDecide'] : $menuEdit && $grn !== null;
    $canEdit = $working && $status === 'N';
    return [
        'grn'     => $grn,
        'rows'    => $rows,
        'status'  => $status,
        'statusText' => EPP_AAD_STATUS[$status] ?? '',
        'actions' => array_map(fn($k, $v) => ['value' => $k, 'label' => $v], array_keys(EPP_AAD_ACTIONS), EPP_AAD_ACTIONS),
        'assets'  => $canEdit ? eppAadAssets($grn['site'] ?: $site) : [],
        'canEdit' => $canEdit,
        // Send needs every row's action saved (as the old page).
        'canSend' => $canEdit && $rows && !in_array('', array_column($rows, 'action'), true),
    ];
}

/**
 * Save: the rows' actions. $in: [{id, action, target}] for every row of the GRN. Errors by field "rows.<id>.action" /
 * "rows.<id>.target". Doesn't commit.
 */
function eppAadSave(array $grn, array $in, string $empCode): void
{
    $rows = eppAadRows($grn['grn']);
    if (!$rows) {
        eppAadFail("This GRN has no asset rows.");
    }
    if (eppAadStatus($rows) !== 'N') {
        eppAadFail("These assets were already sent for authorization.", [], 409);
    }
    $byId = [];
    foreach ($in as $r) {
        if (is_array($r)) {
            $byId[eppAadT($r['id'] ?? '')] = ['action' => strtoupper(eppAadT($r['action'] ?? '')), 'target' => eppAadT($r['target'] ?? '')];
        }
    }
    $assets = array_column(eppAadAssets($grn['site']), 'label', 'value');
    $errors = [];
    $newIds = [];
    foreach ($rows as $r) {
        if (($byId[$r['id']]['action'] ?? '') === 'A') {
            $newIds[$r['id']] = true;
        }
    }
    $no = array_flip(array_column($rows, 'id'));
    foreach ($rows as $r) {
        $id = $r['id'];
        $a = $byId[$id]['action'] ?? '';
        $t = $byId[$id]['target'] ?? '';
        $line = 'Row ' . ($no[$id] + 1);
        if (!isset(EPP_AAD_ACTIONS[$a])) {
            $errors["rows.{$id}.action"] = "{$line}: please select what it is.";
        } elseif ($a === 'M' && (!isset($newIds[$t]) || $t === $id)) {
            $errors["rows.{$id}.target"] = $newIds ? "{$line}: please select the new asset to merge with."
                : "{$line}: please mark at least one row as \"New Asset\" first.";
        } elseif ($a === 'O' && !isset($assets[$t])) {
            $errors["rows.{$id}.target"] = "{$line}: please select the existing asset to merge with.";
        }
    }
    if ($errors) {
        eppAadFail(reset($errors), $errors);
    }
    $by = eppAcBy($empCode);
    foreach ($rows as $r) {
        $a = $byId[$r['id']]['action'];
        $t = in_array($a, ['M', 'O'], true) ? $byId[$r['id']]['target'] : null;
        $b = [':p_a' => $a, ':p_t' => $t, ':p_by' => $by, ':p_id' => $r['id']];
        eppTaskExec(
            "UPDATE BCS_ASSET_REGISTER_DET
                SET ACTION_TYPE = :p_a, ASSET_DET_ID = TO_NUMBER(:p_t), CHG_ON = SYSDATE, CHG_BY = :p_by,
                    ASSET_CODE = CASE WHEN :p_a = 'O' THEN (SELECT MAX(A.ASSET_CODE) FROM BCS_ASSET_REGISTER A WHERE A.ID = TO_NUMBER(:p_t)) END
              WHERE ID = TO_NUMBER(:p_id) AND NVL(TRIM(STATUS), 'N') = 'N'",
            $b
        );
    }
}

/** Closes a task of this page (status C) and logs it. */
function eppAadCloseTask(array $task, string $empCode): void
{
    $b = [':p_by' => eppAcBy($empCode, 20), ':p_id' => $task['id']];
    if (eppTaskExec("UPDATE BCS_USER_TASKS SET STATUS = 'C', AUTH_BY = :p_by, AUTH_ON = SYSDATE WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'O'", $b)) {
        eppTaskLog($task['id'], $task['taskTypeId'], $task['tranCode'], $task['site'], 'C', null, $empCode);
    }
}

/** Send For Authorization: rows 'T', task add_asset_conf, the add_asset task(s) closed. $task null: from the menu. Doesn't commit. */
function eppAadSend(?array $task, array $grn, string $empCode): void
{
    $rows = eppAadRows($grn['grn']);
    if (eppAadStatus($rows) !== 'N') {
        eppAadFail("These assets were already sent for authorization.", [], 409);
    }
    if (!$rows || in_array('', array_column($rows, 'action'), true)) {
        eppAadFail("Please save what every row is before sending.");
    }
    $desc = $grn['grn'] . ($grn['supplier'] !== '' ? ' - ' . $grn['supplier'] : '');
    $newTask = eppTaskRaise(EPP_AAD_CONF, $grn['grn'], $desc, $empCode, null, $grn['site'] ?: null);
    if ($newTask === null) {
        eppAadFail("The \"" . EPP_AAD_CONF . "\" task isn't set up (BCS_TASK_MASTER).");
    }
    $b = [':p_task' => $newTask, ':p_grn' => $grn['grn']];
    eppTaskExec("UPDATE BCS_ASSET_REGISTER_DET SET STATUS = 'T', TASK_ID = TO_NUMBER(:p_task) WHERE TRAN_ID = :p_grn", $b);
    if ($task) {
        eppAadCloseTask($task, $empCode);
    }
    // Sent from the menu (or a second open one): the GRN's open add_asset tasks are done too.
    $master = eppTaskMaster(EPP_AAD_TASK);
    foreach ($master ? multiRec(
        "SELECT TO_CHAR(ID) AS ID, SITE_CODE FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_grn AND STATUS = 'O'",
        [':p_tid' => $master['ID'], ':p_grn' => mb_strtoupper($grn['grn'])]
    ) ?: [] : [] as $t) {
        eppAadCloseTask(['id' => $t['ID'], 'taskTypeId' => (string)$master['ID'], 'tranCode' => mb_strtoupper($grn['grn']),
                         'site' => eppAadT($t['SITE_CODE'])], $empCode);
    }
}

/** decideEppTask: add_asset_conf can be decided only while the GRN's rows are sent. */
function eppAadCheckDecide(string $grn): void
{
    if (eppAadStatus(eppAadRows($grn)) !== 'T') {
        apiResponse(false, "These assets aren't waiting for authorization any more.", null, 409);
    }
}

/** decideEppTask after the task is decided: Authorize makes the assets; Reject sends the rows back to the maker. */
function eppAadDecided(string $grnNo, string $decision, string $empCode): void
{
    $grn = eppAadGrn($grnNo);
    if (!$grn) {
        eppAadFail("This task's GRN wasn't found.", [], 404);
    }
    $by = eppAcBy($empCode);
    if ($decision !== 'C') {
        $b = [':p_grn' => $grnNo];
        eppTaskExec("UPDATE BCS_ASSET_REGISTER_DET SET STATUS = 'N', TASK_ID = NULL WHERE TRAN_ID = :p_grn AND TRIM(STATUS) = 'T'", $b);
        if (eppTaskRaise(EPP_AAD_TASK, $grnNo, $grn['po'], $empCode, null, $grn['site'] ?: null) === null) {
            eppAadFail("The \"" . EPP_AAD_TASK . "\" task isn't set up (BCS_TASK_MASTER).");
        }
        return;
    }

    $fin = eppAadT(multiRec("SELECT FIN_ENTITY FROM BCS_SITE WHERE SITE_CODE = :p_site", [':p_site' => $grn['site']])[0]['FIN_ENTITY'] ?? '');
    $year = eppAadT($_SESSION['epp_context']['year'] ?? '');
    if ($fin === '' || $year === '') {
        eppAadFail("Please choose your EPP year and site first.");
    }
    $rows = eppAadRows($grnNo);
    $n = EPP_AAD_NUM;
    $num = 'eppItemNumSql';
    $done = function (string $id, ?string $code) use ($by) {
        $b = [':p_code' => $code, ':p_by' => $by, ':p_id' => $id];
        eppTaskExec(
            "UPDATE BCS_ASSET_REGISTER_DET SET STATUS = 'A', ASSET_CODE = NVL(:p_code, ASSET_CODE), AUTH_ON = SYSDATE, AUTH_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
    };

    // New assets first, so the rows merged with them get their codes.
    $codes = [];
    foreach (array_filter($rows, fn($r) => $r['action'] === 'A') as $r) {
        $code = eppAadT(multiRec(
            "SELECT GET_ASSET_CODE(:p_fin, :p_site, :p_po, :p_prd) AS CODE FROM DUAL",
            [':p_fin' => $fin, ':p_site' => $grn['site'], ':p_po' => $grn['po'], ':p_prd' => $year]
        )[0]['CODE'] ?? '');
        if ($code === '') {
            eppAadFail("Unable to make the asset code (GET_ASSET_CODE) for " . $r['descr'] . ".");
        }
        $sum = multiRec(
            "SELECT TO_CHAR(SUM(NVL(ORGINAL_VALUE, 0)), {$n}) AS OV, TO_CHAR(SUM(NVL(TOTAL_AMOUNT, 0)), {$n}) AS TV,
                    TO_CHAR(SUM(NVL(TAX_AMT, 0)), {$n}) AS TX
               FROM BCS_ASSET_REGISTER_DET
              WHERE TRAN_ID = :p_grn AND (ID = TO_NUMBER(:p_id) OR (ASSET_DET_ID = TO_NUMBER(:p_id) AND TRIM(ACTION_TYPE) = 'M'))",
            [':p_grn' => $grnNo, ':p_id' => $r['id']]
        )[0] ?? [];
        $b = [
            ':p_code' => $code, ':p_item' => $r['item'], ':p_site' => $grn['site'], ':p_ov' => (string)($sum['OV'] ?? '0'),
            ':p_tv' => (string)($sum['TV'] ?? '0'), ':p_tx' => (string)($sum['TX'] ?? '0'), ':p_grn' => $grnNo,
            ':p_supp' => $grn['suppCode'], ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_ASSET_REGISTER
                    (ASSET_CODE, ITEM_SER, ITEM_CODE, SITE_CODE, ALOC_CODE, ASSET_TYPE, CURR_CODE, ORGINAL_VALUE, TOTAL_VALUE,
                     DEPR_TYPE, DESCR, RCP_DATE, SUPP_CODE, TAX_AMT, STATUS, RESIDUAL_VALUE_IT, CHG_ON, CHG_BY,
                     RESIDUAL_VALUE_COMP, TRAN_ID_CREATE, TRAN_SER_CREATE)
             VALUES (:p_code, 'AS', :p_item, :p_site, 'SDLHO', 'L', 'INR', " . $num(':p_ov') . ", " . $num(':p_tv') . ",
                     'N', UTILITY_PROC.GET_ITEM_DESC(:p_item), (SELECT TRAN_DATE FROM BCS_PO_RECEIPT WHERE TRAN_ID = :p_grn),
                     :p_supp, " . $num(':p_tx') . ", 'N', " . $num(':p_tv') . ", SYSDATE, :p_by, " . $num(':p_tv') . ", :p_grn, 'P-RCP')",
            $b
        );
        $codes[$r['id']] = $code;
        $done($r['id'], $code);
    }
    foreach ($rows as $r) {
        if ($r['action'] === 'M') {
            if (!isset($codes[$r['target']])) {
                eppAadFail("Row \"{$r['descr']}\" is merged with a row that isn't a new asset. Please reject it to correct.");
            }
            $done($r['id'], $codes[$r['target']]);
        } elseif ($r['action'] === 'O') {
            $b = [':p_det' => $r['id'], ':p_grn' => $grnNo];
            $hit = eppTaskExec(
                "UPDATE BCS_ASSET_REGISTER A
                    SET (ORGINAL_VALUE, TOTAL_VALUE, TAX_AMT, RESIDUAL_VALUE_IT, RESIDUAL_VALUE_COMP, TRAN_ID_CREATE, TRAN_SER_CREATE) =
                        (SELECT NVL(A.ORGINAL_VALUE, 0) + NVL(D.ORGINAL_VALUE, 0), NVL(A.TOTAL_VALUE, 0) + NVL(D.TOTAL_AMOUNT, 0),
                                NVL(A.TAX_AMT, 0) + NVL(D.TAX_AMT, 0), NVL(A.RESIDUAL_VALUE_IT, 0) + NVL(D.TOTAL_AMOUNT, 0),
                                NVL(A.RESIDUAL_VALUE_COMP, 0) + NVL(D.TOTAL_AMOUNT, 0), :p_grn, 'P-RCP'
                           FROM BCS_ASSET_REGISTER_DET D WHERE D.ID = TO_NUMBER(:p_det))
                  WHERE A.ID = (SELECT D2.ASSET_DET_ID FROM BCS_ASSET_REGISTER_DET D2 WHERE D2.ID = TO_NUMBER(:p_det))",
                $b
            );
            if ($hit !== 1) {
                eppAadFail("The existing asset of \"{$r['descr']}\" wasn't found. Please reject it to correct.");
            }
            $code = eppAadT(multiRec(
                "SELECT A.ASSET_CODE FROM BCS_ASSET_REGISTER A WHERE A.ID = TO_NUMBER(:p_t)",
                [':p_t' => $r['target']]
            )[0]['ASSET_CODE'] ?? '');
            $done($r['id'], $code === '' ? null : $code);
        } elseif ($r['action'] === 'N') {
            $done($r['id'], null);
        }
    }
}
