<?php
/*
 * EPP > Production > Masters > BOM (old bom.php / bom_details.php / bom_sv.php): the bill of materials production uses
 * (work orders, MRP). The same as BOM (Standard) (bomStdCommon.php, which this runs on the tables without _STD), plus:
 *
 *   BCS_BOM.CONFIRMED      N not sent (also when empty), T pending authorization, Y authorized (CONF_DATE, EMP_CODE_APRV).
 *                          Any change -> N; Send For Authorization -> T (task "bom", the whole BOM); authorize -> Y, reject -> N.
 *   BCS_BOMDET.ACT_ID      the item's activity (BCS_PROD_ACTIVITY).
 *   BCS_BOMDET.EFF_COST    'N' on the one item whose rate the by products get (work orders read it).
 *   BCS_BOM_TIMESPAN       per stage (OPERATION): TOT_TIME the process time and CLEAN_TIME, both hh:mm. OPR_DAYS 0.
 *   BCS_BOM_PROCESS_MAP    the BMR processes in order: BPROC_ID, PRV_BPROC_ID, TEMPLATE_ID (BCS_BMR_TEMPLATE), PROC_SEQ,
 *                          EXP_COMP_HH / EXP_COMP_MI.
 *
 * Changed from the old page (besides BOM (Standard)'s):
 * - every change asks for a new authorization, and takes back a request still open. The old page left the BOM authorized
 *   when its tests, process mapping or lot / QC inheritance changed;
 * - ticking Base checks the item's other BOMs here; the old page cleared Base on BCS_BOM_STD instead;
 * - an ended item is no longer the by products' rate item; the rate item is chosen on its own, not with a by product;
 * - the total time counts the cleaning time of a stage without process time too;
 * - a template has to be one of this company's for the chosen process.
 */

define('EPP_BSD_S', ''); // before bomStdCommon.php
require_once __DIR__ . "/bomStdCommon.php";

/** A new BOM number from UTILITY_PROC.GET_BOM_SEQ (as the old page); numbers in use are passed over. Stops when there is none. */
function eppBomNewCode(string $site): string
{
    $last = '';
    for ($i = 0; $i < 5000; $i++) {
        $r = multiRec("SELECT UTILITY_PROC.GET_BOM_SEQ(:p_site, 'BOM') AS C FROM DUAL", [':p_site' => $site]);
        $code = trim((string)($r[0]['C'] ?? ''));
        if ($code === '' || $code === $last) { // not set up, or it doesn't move on
            break;
        }
        if (!multiRec("SELECT 1 AS OK FROM BCS_BOM WHERE BOM_CODE = :p_bom AND ROWNUM = 1", [':p_bom' => $code])) {
            return $code;
        }
        $last = $code;
    }
    error_log("eppBomNewCode: no free number from UTILITY_PROC.GET_BOM_SEQ for {$site}" . ($last !== '' ? " (last {$last})" : ''));
    apiResponse(false, "Unable to generate the BOM number for {$site}. Please contact IT.", null, 500);
}

/** The BOM was changed: to be sent (again), and an open request is taken back. Doesn't commit. */
function eppBomChanged(string $bom, string $empCode): void
{
    $b = [':p_bom' => $bom, ':p_by' => eppItemBy($empCode, 'BCS_BOM', 'CHG_BY')];
    eppItemExec("UPDATE BCS_BOM SET CONFIRMED = 'N', CHG_ON = SYSDATE, CHG_BY = :p_by WHERE BOM_CODE = :p_bom", $b);
    eppTaskWithdraw('bom', $bom, 'CHANGED AFTER SENDING, SEND AGAIN', $empCode);
}

/** { activities, processes, templates } for the form; a template has the process it is for. */
function eppBomSetup(string $site): array
{
    return [
        'activities' => eppBomOpts("SELECT TO_CHAR(ACT_ID) AS V, ACT_DESC AS D FROM BCS_PROD_ACTIVITY ORDER BY ACT_DESC"),
        'processes'  => eppBomOpts("SELECT TO_CHAR(BPROC_ID) AS V, BPROC_DESC AS D FROM BCS_BMR_PROCESSES ORDER BY BPROC_DESC"),
        'templates'  => eppBomOpts("SELECT TO_CHAR(ID) AS V, TEMP_DESCR AS D, TO_CHAR(BPROC_ID) AS P FROM BCS_BMR_TEMPLATE WHERE SITE_CODE = :p_site ORDER BY TEMP_DESCR", [':p_site' => $site]),
    ];
}

function eppBomOpts(string $sql, array $binds = []): array
{
    return array_map(fn($r) => ['value' => trim((string)$r['V']), 'label' => trim((string)$r['D'])] + (isset($r['P']) ? ['process' => trim((string)$r['P'])] : []),
        multiRec($sql, $binds) ?: []);
}

/** The BOM's process mapping, in order. id: the ROWID. */
function eppBomMaps(string $bom): array
{
    $t = fn($v) => trim((string)($v ?? ''));
    return array_map(fn($r) => [
        'id' => $t($r['ID']), 'seq' => $t($r['PROC_SEQ']), 'process' => $t($r['PROCESS']), 'template' => $t($r['TEMPLATE']), 'prev' => $t($r['PREV']),
        'hours' => $t($r['HH']), 'minutes' => $t($r['MI']),
    ], multiRec(
        "SELECT ROWIDTOCHAR(M.ROWID) AS ID, TO_CHAR(M.PROC_SEQ) AS PROC_SEQ, TO_CHAR(M.EXP_COMP_HH) AS HH, TO_CHAR(M.EXP_COMP_MI) AS MI,
                (SELECT MAX(P.BPROC_DESC) FROM BCS_BMR_PROCESSES P WHERE P.BPROC_ID = M.BPROC_ID) AS PROCESS,
                (SELECT MAX(P.BPROC_DESC) FROM BCS_BMR_PROCESSES P WHERE P.BPROC_ID = M.PRV_BPROC_ID) AS PREV,
                (SELECT MAX(T.TEMP_DESCR) FROM BCS_BMR_TEMPLATE T WHERE T.ID = M.TEMPLATE_ID) AS TEMPLATE
           FROM BCS_BOM_PROCESS_MAP M WHERE M.BOM_CODE = :p_bom ORDER BY M.PROC_SEQ",
        [':p_bom' => $bom]
    ) ?: []);
}

/**
 * The BOM page's own actions (bomStdAction.php); the BOM's row $h is locked, the caller commits. Returns the message, or
 * null for an unknown action.
 *   saveTimes { times: [{ operation, time, clean }] }   hh:mm, or empty (both empty: not kept)
 *   saveRate  { lineId }                                the by products' rate item (empty: none)
 *   addMap    { processId, prevId, templateId, seq, hours, minutes }    removeMap { lineId }
 *   send      the whole BOM, for authorization
 */
function eppBomAct(string $action, array $h, string $site, array $data, string $empCode): ?string
{
    $bom = trim((string)$h['BOM_CODE']);
    $txt = fn($v) => is_scalar($v) ? trim((string)$v) : '';
    $in = fn($k) => $txt($data[$k] ?? '');
    $exists = fn($sql, $b) => !empty(multiRec("SELECT 1 AS OK FROM {$sql} AND ROWNUM = 1", $b));
    $errors = [];

    if ($action === 'saveTimes') {
        $stages = array_map(fn($r) => eppBsdVal($r['OPR']), multiRec(
            "SELECT DISTINCT " . eppBsdTxt('D.OPERATION') . " AS OPR FROM BCS_BOMDET D WHERE D.BOM_CODE = :p_bom AND " . EPP_BSD_CURRENT, [':p_bom' => $bom]
        ) ?: []);
        $times = [];
        foreach (is_array($data['times'] ?? null) ? $data['times'] : [] as $row) {
            $op = is_array($row) ? $txt($row['operation'] ?? '') : '';
            if (!in_array($op, $stages, true)) {
                continue; // a stage without items any more
            }
            foreach (['time' => 'Process time', 'clean' => 'Cleaning time'] as $k => $label) {
                $v = $txt($row[$k] ?? '');
                if ($v !== '' && !preg_match('/^\d{1,2}:[0-5]\d$/', $v)) {
                    $errors["{$k}_{$op}"] = "{$label} must be hh:mm, e.g. 08:30.";
                }
                $times[$op][$k] = $v === '' ? null : str_pad($v, 5, '0', STR_PAD_LEFT);
            }
        }
        eppBsdStopOnErrors($errors);
        $b = [':p_bom' => $bom];
        eppItemExec("DELETE FROM BCS_BOM_TIMESPAN WHERE BOM_CODE = :p_bom", $b);
        foreach ($times as $op => $v) {
            if ($v['time'] === null && $v['clean'] === null) {
                continue;
            }
            $b = [':p_bom' => $bom, ':p_op' => (string)$op, ':p_time' => $v['time'], ':p_clean' => $v['clean'], ':p_by' => eppItemBy($empCode, 'BCS_BOM_TIMESPAN', 'CHG_BY')];
            eppItemExec(
                "INSERT INTO BCS_BOM_TIMESPAN (BOM_CODE, OPERATION, OPR_DAYS, TOT_TIME, CLEAN_TIME, CHG_ON, CHG_BY)
                 VALUES (:p_bom, " . eppBsdNum(':p_op') . ", 0, :p_time, :p_clean, SYSDATE, :p_by)",
                $b
            );
        }
        return "Stage times saved.";
    }

    if ($action === 'saveRate') {
        $line = $in('lineId'); // checked to be a ROWID when given
        if ($line !== '' && !$exists("BCS_BOM_BY A WHERE A.BOM_CODE = :p_bom", [':p_bom' => $bom])) {
            apiResponse(false, "Please add a by product first.", null, 400);
        }
        $b = [':p_bom' => $bom];
        eppItemExec("UPDATE BCS_BOMDET SET EFF_COST = NULL WHERE BOM_CODE = :p_bom AND EFF_COST = 'N'", $b);
        if ($line === '') {
            return "Rate considered item cleared.";
        }
        $b[':p_id'] = $line;
        if (eppItemExec("UPDATE BCS_BOMDET D SET D.EFF_COST = 'N' WHERE D.BOM_CODE = :p_bom AND D.ROWID = CHARTOROWID(:p_id) AND " . EPP_BSD_CURRENT, $b) !== 1) {
            eppBsdStopOnErrors(['lineId' => "This item was removed. Please open the BOM again."]);
        }
        return "Rate considered item saved.";
    }

    if ($action === 'addMap') {
        $v = [];
        foreach (['processId', 'prevId', 'templateId', 'seq', 'hours', 'minutes'] as $k) {
            $v[$k] = $in($k);
        }
        $isProcess = fn($id) => $exists("BCS_BMR_PROCESSES P WHERE TO_CHAR(P.BPROC_ID) = :p_id", [':p_id' => $id]);
        if ($v['processId'] === '' || !$isProcess($v['processId'])) {
            $errors['processId'] = "Please select the process.";
        }
        if ($v['prevId'] !== '' && $v['prevId'] === $v['processId']) {
            $errors['prevId'] = "The previous process can't be the process itself.";
        } elseif ($v['prevId'] !== '' && !$isProcess($v['prevId'])) {
            $errors['prevId'] = "Please select the previous process from the list.";
        }
        if ($v['templateId'] === '') {
            $errors['templateId'] = "Please select the template.";
        } elseif (!isset($errors['processId']) && !$exists(
            "BCS_BMR_TEMPLATE T WHERE TO_CHAR(T.ID) = :p_id AND TO_CHAR(T.BPROC_ID) = :p_proc AND T.SITE_CODE = :p_site",
            [':p_id' => $v['templateId'], ':p_proc' => $v['processId'], ':p_site' => $site]
        )) {
            $errors['templateId'] = "This template isn't for the chosen process.";
        }
        foreach (['seq' => ['process sequence', 4], 'hours' => ['expected completion hours', 4], 'minutes' => ['expected completion minutes', 2]] as $k => [$label, $len]) {
            if ($v[$k] === '') {
                $errors[$k] = "Please enter the {$label}.";
            } elseif (!ctype_digit($v[$k]) || strlen($v[$k]) > $len) {
                $errors[$k] = ucfirst($label) . " must be a whole number of at most {$len} digits.";
            }
        }
        if (!isset($errors['minutes']) && (int)$v['minutes'] > 59) {
            $errors['minutes'] = "Minutes can be at most 59.";
        }
        if (!$errors && $exists("BCS_BOM_PROCESS_MAP M WHERE M.BOM_CODE = :p_bom AND TO_CHAR(M.BPROC_ID) = :p_proc AND M.PROC_SEQ = TO_NUMBER(:p_seq)",
            [':p_bom' => $bom, ':p_proc' => $v['processId'], ':p_seq' => $v['seq']])) {
            $errors['seq'] = "This process is already mapped with sequence {$v['seq']}.";
        }
        eppBsdStopOnErrors($errors);
        $b = [
            ':p_bom' => $bom, ':p_proc' => $v['processId'], ':p_prev' => $v['prevId'] === '' ? null : $v['prevId'], ':p_tpl' => $v['templateId'],
            ':p_seq' => $v['seq'], ':p_hh' => $v['hours'], ':p_mi' => $v['minutes'], ':p_by' => eppItemBy($empCode, 'BCS_BOM_PROCESS_MAP', 'CHG_BY'),
        ];
        // ID comes from the table's trigger, as the old page.
        eppItemExec(
            "INSERT INTO BCS_BOM_PROCESS_MAP (ID, BOM_CODE, BPROC_ID, PRV_BPROC_ID, TEMPLATE_ID, PROC_SEQ, EXP_COMP_HH, EXP_COMP_MI, CHG_ON, CHG_BY)
             VALUES (NULL, :p_bom, :p_proc, :p_prev, :p_tpl, TO_NUMBER(:p_seq), TO_NUMBER(:p_hh), TO_NUMBER(:p_mi), SYSDATE, :p_by)",
            $b
        );
        return "Process added.";
    }

    if ($action === 'removeMap') {
        $b = [':p_bom' => $bom, ':p_id' => $in('lineId')];
        if (eppItemExec("DELETE FROM BCS_BOM_PROCESS_MAP WHERE BOM_CODE = :p_bom AND ROWID = CHARTOROWID(:p_id)", $b) < 1) {
            eppBsdStopOnErrors(['lineId' => "This process was already removed. Please open the BOM again."]);
        }
        return "Process removed.";
    }

    if ($action === 'send') {
        $status = eppBsdStatus($h['CONFIRMED']);
        if ($status === 'Y') {
            eppBsdStopOnErrors(['send' => "This BOM has no changes to authorize."]);
        }
        if ($status === 'T' && eppVndOpenTask('bom', $bom) !== '') {
            eppBsdStopOnErrors(['send' => "This BOM is already sent for authorization."]);
        }
        if (!$exists("BCS_BOMDET D WHERE D.BOM_CODE = :p_bom AND " . EPP_BSD_CURRENT, [':p_bom' => $bom])) {
            eppBsdStopOnErrors(['send' => "Please add the BOM's items before sending it."]);
        }
        $b = [':p_bom' => $bom];
        eppItemExec("UPDATE BCS_BOM SET CONFIRMED = 'T' WHERE BOM_CODE = :p_bom", $b);
        if (eppTaskRaise('bom', $bom, $bom . ' - ' . trim((string)$h['DESCR']), $empCode) === null) {
            global $sql___func___con;
            oci_rollback($sql___func___con);
            apiResponse(false, "The BOM authorization task isn't set up. Please contact IT.", null, 500);
        }
        return "BOM {$bom} sent for authorization.";
    }

    return null;
}

/* ---------- the "bom" task (tasks/decideEppTask.php) ---------- */

/** Stops unless the BOM is pending authorization and belongs to the chosen company. */
function eppBomCheckDecide(string $bom): void
{
    $r = multiRec("SELECT SITE_CODE, CONFIRMED FROM BCS_BOM WHERE BOM_CODE = :p_bom", [':p_bom' => $bom]);
    if (!$r) {
        apiResponse(false, "This BOM no longer exists.", null, 404);
    }
    if (eppBsdStatus($r[0]['CONFIRMED']) !== 'T') {
        apiResponse(false, "This BOM isn't pending authorization.", null, 409);
    }
    $site = trim((string)$r[0]['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This BOM belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
}

/** Authorize ('C'): the BOM can be used. Reject ('X'): back to not sent. Runs inside the caller's transaction. */
function eppBomDecided(string $bom, string $decision, string $empCode): void
{
    $b = [':p_bom' => $bom];
    $set = "CONFIRMED = 'N'";
    if ($decision === 'C') {
        $set = "CONFIRMED = 'Y', CONF_DATE = SYSDATE, EMP_CODE_APRV = :p_by";
        $b[':p_by'] = eppItemBy($empCode, 'BCS_BOM', 'EMP_CODE_APRV');
    }
    // Only one of two authorizers gets past this, and not when the BOM was just changed.
    if (eppItemExec("UPDATE BCS_BOM SET {$set} WHERE BOM_CODE = :p_bom AND CONFIRMED = 'T'", $b) !== 1) {
        global $sql___func___con;
        oci_rollback($sql___func___con);
        apiResponse(false, "This BOM isn't pending authorization any more. Please reload.", null, 409);
    }
}
