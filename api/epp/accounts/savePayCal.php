<?php
/*
 * Statutory Calendar: adds an entry, changes one, or deletes one that has no due items yet.
 * Request:  POST { id (empty for a new one), values: { TITLE, SITE_CODE, DESCR, TASK_TYPE, GROUP_ID, FREQ, PRD_MNTH,
 *                  DUE_DT (YYYY-MM-DD), REMINDER, TASK_FROM_EMP, TASK_TO_EMP, STATUS, VIEWERS: [emp] } }
 *           POST { id, delete: true }
 * Response: { id, list, entry }; field errors come back as errors: { FIELD: message }.
 * Texts are saved in capitals, as before. The viewers are replaced by those sent.
 */

require_once __DIR__ . "/payCalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    if (eppPcalAccess($empCode) !== 'edit') {
        apiResponse(false, "You can't change the " . EPP_PCAL_SCREEN . ".", null, 403);
    }
    [, $fin] = eppAcSite();
    $id = trim((string)($data['id'] ?? ''));
    $isNew = $id === '';
    $old = $isNew ? null : eppPcalEntry($id, $empCode);
    if (!$isNew && !$old) {
        apiResponse(false, "This entry doesn't exist or isn't yours to change.", null, 404);
    }

    if (!empty($data['delete'])) {
        if ($isNew) {
            apiResponse(false, "Please choose the entry to delete.", null, 400);
        }
        if ($old['items'] > 0) {
            apiResponse(false, "This entry has due items already, so it can't be deleted. Make it Inactive instead.", null, 400);
        }
        $b = [':p_id' => $id];
        eppItemExec("DELETE FROM BCS_PAY_CALENDAR_VIEWER WHERE REF_ID = TO_NUMBER(:p_id)", $b);
        $b = [':p_id' => $id];
        $gone = eppItemExec(
            "DELETE FROM BCS_PAY_CALENDAR P WHERE P.ID = TO_NUMBER(:p_id)
                AND NOT EXISTS (SELECT 1 FROM BCS_PAY_CAL_TASK T WHERE T.CAL_ID = P.ID)",
            $b
        );
        if ($gone !== 1) {
            eppTsRollback();
            apiResponse(false, "This entry has due items already, so it can't be deleted.", null, 409);
        }
        eppTsCommit();
        apiResponse(true, "Entry deleted successfully.", ['id' => '', 'list' => eppPcalList($empCode), 'entry' => null]);
    }

    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $sizes = eppPcalSizes()['BCS_PAY_CALENDAR'] ?? [];
    $kept = $old ? array_merge([$old['values']['TASK_FROM_EMP'], $old['values']['TASK_TO_EMP']], $old['values']['VIEWERS']) : [];
    $opts = eppPcalOptions($fin, $kept);
    $errors = [];
    $v = [
        'TITLE'     => eppTsText($errors, 'TITLE', $in['TITLE'] ?? '', 'title', $sizes['TITLE'] ?? 50),
        'SITE_CODE' => eppItemText($in['SITE_CODE'] ?? ''),
        'DESCR'     => eppTsText($errors, 'DESCR', $in['DESCR'] ?? '', 'description', $sizes['DESCR'] ?? 500),
        'TASK_TYPE' => eppItemText($in['TASK_TYPE'] ?? ''),
        'GROUP_ID'  => trim((string)($in['GROUP_ID'] ?? '')),
        'FREQ'      => eppItemText($in['FREQ'] ?? ''),
        'PRD_MNTH'  => trim((string)($in['PRD_MNTH'] ?? '')),
        'DUE_DT'    => eppTsDate($in['DUE_DT'] ?? ''),
        'REMINDER'  => trim((string)($in['REMINDER'] ?? '')),
        'FROM'      => eppItemText($in['TASK_FROM_EMP'] ?? ''),
        'TO'        => eppItemText($in['TASK_TO_EMP'] ?? ''),
        'STATUS'    => eppItemText($in['STATUS'] ?? ''),
    ];
    $viewers = array_values(array_unique(array_filter(
        array_map(fn($e) => eppItemText($e), is_array($in['VIEWERS'] ?? null) ? $in['VIEWERS'] : []),
        fn($e) => $e !== ''
    )));

    $checks = [
        'SITE_CODE' => [$opts['sites'], "Please select the site."],
        'TASK_TYPE' => [EPP_PCAL_TYPES, "Please select the type."],
        'GROUP_ID'  => [$opts['groups'], "Please select the category."],
        'FREQ'      => [EPP_PCAL_FREQS, "Please select the frequency."],
        'STATUS'    => [EPP_TS_STATUSES, "Please select the status."],
    ];
    foreach ($checks as $f => [$list, $msg]) {
        if (!eppTsIn($v[$f], $list)) {
            $errors[$f] = $msg;
        }
    }
    if ($v['FREQ'] === 'P') {
        if ($v['PRD_MNTH'] === '') {
            $errors['PRD_MNTH'] = "Please enter the number of months.";
        } elseif (($err = eppItemNumError($v['PRD_MNTH'], $sizes['PRD_MNTH'] ?? [3, 0], 'number of months', true)) || (int)$v['PRD_MNTH'] < 1) {
            $errors['PRD_MNTH'] = $err ?: "Number of months must be at least 1.";
        }
    } else {
        $v['PRD_MNTH'] = '';
    }
    if ($v['DUE_DT'] === '') {
        $errors['DUE_DT'] = "Please select the due date.";
    } elseif ($v['DUE_DT'] === false) {
        $errors['DUE_DT'] = "Please select a valid due date.";
    }
    if ($v['REMINDER'] === '') {
        $errors['REMINDER'] = "Please enter the reminder days.";
    } elseif ($err = eppItemNumError($v['REMINDER'], $sizes['REMINDER'] ?? [2, 0], 'reminder days', true)) {
        $errors['REMINDER'] = $err;
    } elseif ((int)$v['REMINDER'] < 0) {
        $errors['REMINDER'] = "Reminder days can't be negative.";
    }
    foreach (['FROM' => ['TASK_FROM_EMP', 'task from'], 'TO' => ['TASK_TO_EMP', 'task to']] as $k => [$f, $label]) {
        if (!eppTsPickable($v[$k], $opts['employees'], $kept)) {
            $errors[$f] = "Please select the {$label} employee.";
        }
    }
    foreach ($viewers as $e) {
        if (!eppTsPickable($e, $opts['employees'], $kept)) {
            $errors['VIEWERS'] = "Please select listed employees.";
        }
    }
    eppTsErrors($errors);

    $binds = [
        ':p_site' => $v['SITE_CODE'], ':p_title' => $v['TITLE'], ':p_descr' => $v['DESCR'], ':p_freq' => $v['FREQ'],
        ':p_prd' => $v['PRD_MNTH'], ':p_due' => $v['DUE_DT'], ':p_type' => $v['TASK_TYPE'], ':p_grp' => $v['GROUP_ID'],
        ':p_rem' => $v['REMINDER'], ':p_status' => $v['STATUS'], ':p_from' => $v['FROM'], ':p_to' => $v['TO'],
        ':p_by' => eppAcBy($empCode, $sizes['CHG_BY'] ?? 10),
    ];
    $prd = eppItemNumSql(':p_prd');
    if ($isNew) {
        $binds[':p_new'] = '';
        eppTaskExec(
            "INSERT INTO BCS_PAY_CALENDAR (SITE_CODE, TITLE, DESCR, FREQ, PRD_MNTH, DUE_DT, TASK_TYPE, GROUP_ID, REMINDER, CHG_ON, CHG_BY,
                                           STATUS, TASK_FROM_EMP, TASK_TO_EMP)
             VALUES (:p_site, :p_title, :p_descr, :p_freq, {$prd}, TO_DATE(:p_due, 'YYYY-MM-DD'), :p_type, TO_NUMBER(:p_grp),
                     TO_NUMBER(:p_rem), SYSDATE, :p_by, :p_status, :p_from, :p_to)
             RETURNING TO_CHAR(ID) INTO :p_new",
            $binds,
            [':p_new']
        );
        $id = (string)$binds[':p_new'];
    } else {
        $binds[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_PAY_CALENDAR SET SITE_CODE = :p_site, TITLE = :p_title, DESCR = :p_descr, FREQ = :p_freq, PRD_MNTH = {$prd},
                    DUE_DT = TO_DATE(:p_due, 'YYYY-MM-DD'), TASK_TYPE = :p_type, GROUP_ID = TO_NUMBER(:p_grp), REMINDER = TO_NUMBER(:p_rem),
                    STATUS = :p_status, TASK_FROM_EMP = :p_from, TASK_TO_EMP = :p_to, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id)",
            $binds
        );
    }
    $b = [':p_id' => $id];
    eppItemExec("DELETE FROM BCS_PAY_CALENDAR_VIEWER WHERE REF_ID = TO_NUMBER(:p_id)", $b);
    foreach ($viewers as $e) {
        $b = [':p_id' => $id, ':p_emp' => $e];
        eppItemExec("INSERT INTO BCS_PAY_CALENDAR_VIEWER (REF_ID, EMP_CODE) VALUES (TO_NUMBER(:p_id), :p_emp)", $b);
    }
    eppTsCommit();
    apiResponse(true, $isNew ? "Entry added successfully." : "Entry updated successfully.", [
        'id'    => $id,
        'list'  => eppPcalList($empCode),
        'entry' => eppPcalEntry($id, $empCode),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "savePayCal", "Unable to save. Please try again.");
}
