<?php
/*
 * Calibration / Maintenance Test: the changes.
 * Request:  POST { type: C|M, action: "save", id ("" for a new one), instrument, date (YYYY-MM-DD), remarks,
 *                  values: [value, in the order of the instrument's parameters], params: [their names, as shown] }
 *           POST { type, action: "send", id }     Send For Authorization (raises the task)
 *           POST { type, action: "delete", id }   while Not Sent
 * Response: { test (null after delete), list, instruments }
 * Errors:   instrument, date, remarks, "value.<n>"
 */

require_once __DIR__ . "/instrumentTestCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** The answer after a change: the test and the page's lists. */
function eppItsDone(array $t, string $site, string $message, ?string $id): void
{
    apiResponse(true, $message, [
        'test'        => $id === null ? null : eppItsLoad($t, $site, $id),
        'list'        => eppItsList($t, $site),
        'instruments' => eppItsInstruments($t, $site),
    ]);
}

try {
    $t = eppItsType($data['type'] ?? '');
    eppItsAccess($t, $empCode, true);
    $site = eppItsSite();
    $action = (string)($data['action'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    $old = $id === '' ? null : eppItsLoad($t, $site, $id);
    if ($id !== '' && !$old) {
        apiResponse(false, "This {$t['word']} test isn't a test of {$site}.", null, 404);
    }
    if ($old && $old['status'] !== 'N') {
        apiResponse(false, "This {$t['word']} test is {$old['statusText']}, so it can't be changed.", null, 409);
    }
    $by = mb_substr(mb_strtoupper($empCode), 0, 15);
    $Word = ucfirst($t['word']);

    if ($action === 'save') {
        $max = eppItsSizes($t);
        $errors = [];
        $ins = eppItsInstrument($t, $site, trim((string)($data['instrument'] ?? '')));
        if (!$ins) {
            $errors['instrument'] = "Please select an instrument of {$site} with {$t['word']} parameters.";
        }
        [, $fr, $to] = eppAdiYear();
        $fr = substr($fr, 0, 10);
        $to = substr($to, 0, 10);
        $date = eppAdiDate($data['date'] ?? '');
        if ($date === '') {
            $errors['date'] = "Please enter the test date.";
        } elseif ($date > date('Y-m-d')) {
            $errors['date'] = "The test date can't be after today.";
        } elseif ($fr !== '' && $to !== '' && ($date < $fr || $date > $to)) {
            $errors['date'] = "The test date must be in the EPP year (" . eppItsDateText($fr) . " to " . eppItsDateText($to) . ").";
        }
        $remarks = eppItsT($data['remarks'] ?? '');
        if (mb_strlen($remarks) > $max['remarks']) {
            $errors['remarks'] = "Remarks can be at most {$max['remarks']} characters.";
        }
        $values = [];
        if ($ins) {
            $sent = array_map(fn($p) => eppItsT(is_scalar($p) ? $p : ''), array_values(is_array($data['params'] ?? null) ? $data['params'] : []));
            if (array_map('mb_strtoupper', $sent) !== array_map('mb_strtoupper', $ins['params'])) {
                apiResponse(false, "The {$t['word']} parameters of {$ins['code']} have changed. Please select the instrument again.", null, 409);
            }
            $in = array_values(is_array($data['values'] ?? null) ? $data['values'] : []);
            foreach ($ins['params'] as $i => $p) {
                $v = eppItsT(is_scalar($in[$i] ?? null) ? $in[$i] : '');
                if ($v === '') {
                    $errors["value.{$i}"] = "Please enter {$p}.";
                } elseif (mb_strlen($v) > $max['value']) {
                    $errors["value.{$i}"] = "{$p} can be at most {$max['value']} characters.";
                }
                $values[] = $v;
            }
            if (!isset($errors['date']) && multiRec(
                "SELECT 1 AS OK FROM BCS_QC_INSTRU_TEST WHERE QCINST_ID = :p_ins AND TEST_TYPE = :p_type
                    AND ASON_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD') AND ID <> :p_id AND ROWNUM = 1",
                [':p_ins' => $ins['id'], ':p_type' => $t['type'], ':p_dt' => $date, ':p_id' => $id === '' ? '0' : $id]
            )) {
                $errors['date'] = "{$ins['code']} already has a {$t['word']} test on " . eppItsDateText($date) . ".";
            }
        }
        if ($errors) {
            apiResponse(false, reset($errors), null, 400, $errors);
        }

        $b = [':p_ins' => $ins['id'], ':p_dt' => $date, ':p_rem' => $remarks === '' ? null : $remarks, ':p_by' => $by];
        if ($old) {
            $b[':p_id'] = $id;
            eppTaskExec(
                "UPDATE BCS_QC_INSTRU_TEST SET QCINST_ID = :p_ins, ASON_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), REMARKS = :p_rem,
                        CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE ID = :p_id AND STATUS = 'N'",
                $b
            );
        } else {
            $b += [':p_type' => $t['type'], ':p_new' => ''];
            eppTaskExec(
                "INSERT INTO BCS_QC_INSTRU_TEST (QCINST_ID, ASON_DATE, REMARKS, TEST_TYPE, STATUS, CHG_ON, CHG_BY)
                 VALUES (:p_ins, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_rem, :p_type, 'N', SYSDATE, :p_by)
                 RETURNING ID INTO :p_new",
                $b,
                [':p_new']
            );
            $id = trim((string)$b[':p_new']);
            if ($id === '') {
                throw new RuntimeException("No ID for the new test.");
            }
        }
        $d = [':p_id' => $id];
        eppTaskExec("DELETE FROM {$t['data']} WHERE TEST_ID = :p_id", $d);
        foreach ($ins['params'] as $i => $p) {
            $d = [':p_id' => $id, ':p_seq' => (string)($i + 1), ':p_name' => $p, ':p_val' => $values[$i]];
            eppTaskExec(
                "INSERT INTO {$t['data']} (TEST_ID, DISP_SEQ, {$t['name']}, {$t['value']}) VALUES (:p_id, TO_NUMBER(:p_seq), :p_name, :p_val)",
                $d
            );
        }
        oci_commit($sql___func___con);
        eppItsDone($t, $site, "{$Word} test of {$ins['code']} on " . eppItsDateText($date) . " saved. Please send it for authorization.", $id);
    }

    if (!$old) {
        apiResponse(false, "Please select the {$t['word']} test.", null, 400);
    }

    if ($action === 'send') {
        if (!$old['instrument']['params'] || count($old['values']) !== count($old['instrument']['params'])
            || in_array('', array_column($old['values'], 'value'), true)) {
            apiResponse(false, "The {$t['word']} parameters of {$old['instrument']['code']} have changed. Please enter the values again and save.", null, 409);
        }
        $desc = "{$old['instrument']['code']} - {$old['instrument']['descr']} ON " . eppItsDateText($old['date']);
        $task = eppTaskRaise($t['group'], $id, $desc, $empCode);
        if ($task === null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "The task \"{$t['group']}\" isn't set up. Please contact IT.", null, 500);
        }
        $b = [':p_task' => $task, ':p_by' => $by, ':p_id' => $id];
        if (eppTaskExec(
            "UPDATE BCS_QC_INSTRU_TEST SET STATUS = 'T', TASK_ID = TO_NUMBER(:p_task), CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = :p_id AND STATUS = 'N'",
            $b
        ) !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This {$t['word']} test was just changed. Please reload.", null, 409);
        }
        oci_commit($sql___func___con);
        eppItsDone($t, $site, "{$Word} test of {$old['instrument']['code']} sent for authorization.", $id);
    }

    if ($action === 'delete') {
        $d = [':p_id' => $id];
        eppTaskExec("DELETE FROM {$t['data']} WHERE TEST_ID = :p_id", $d);
        $d = [':p_id' => $id];
        if (eppTaskExec("DELETE FROM BCS_QC_INSTRU_TEST WHERE ID = :p_id AND STATUS = 'N'", $d) !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This {$t['word']} test was just changed. Please reload.", null, 409);
        }
        oci_commit($sql___func___con);
        eppItsDone($t, $site, "{$Word} test of {$old['instrument']['code']} deleted.", null);
    }

    apiResponse(false, "Invalid action.", null, 400);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveInstrumentTest: " . $e->getMessage());
    apiResponse(false, "Unable to save the instrument test. Please try again.", null, 500);
}
