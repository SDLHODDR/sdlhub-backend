<?php
/*
 * Interim Test Master: the changes, and Send For Authorization.
 * Request:  POST { action: "save", id?, label, stage, dest, containerQty, sampleQty, unit, remarks, days, expected: { detId: text } }
 *           POST { action: "addQcTable", id, qcTable }   the QC table's specifications not on it yet
 *           POST { action: "addSpec", id, specCode }     one specification
 *           POST { action: "deleteSpec", id, detId }
 *           POST { action: "send", id }                  the "intrm_test_mst" task
 * Response: { id, list, test, specs, specOpts }
 * Errors:   label, stage, dest, containerQty, sampleQty, unit, remarks, days, expected, qcTable, specCode, send
 */

require_once __DIR__ . "/itMasterCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

function eppImtStop(array $errors): void
{
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
}

/** The template, or stops; locked for this change. */
function eppImtRow(string $id): array
{
    if (!ctype_digit($id)) {
        apiResponse(false, "This interim test wasn't found.", null, 404);
    }
    $r = multiRec("SELECT TO_CHAR(ID) AS ID, REQUEST_LABEL, STATUS FROM BCS_INTRM_TEST WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $id]);
    if (!$r) {
        apiResponse(false, "This interim test wasn't found.", null, 404);
    }
    $b = [':p_id' => $id];
    eppTaskExec("SELECT ID FROM BCS_INTRM_TEST WHERE ID = TO_NUMBER(:p_id) FOR UPDATE", $b);
    return $r[0];
}

try {
    eppImtAccess($empCode, true);
    $action = (string)($data['action'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    $by = eppItemBy($empCode, 'BCS_INTRM_TEST', 'CHG_BY');
    $sizes = eppImtSizes();
    $message = '';

    if ($action === 'save') {
        $row = $id !== '' ? eppImtRow($id) : null;
        $opts = eppImtOptions();
        $in = fn($k) => eppAdiText($data[$k] ?? '');
        $f = [
            'label' => mb_strtoupper($in('label')), 'stage' => $in('stage'), 'dest' => $in('dest'), 'containerQty' => $in('containerQty'),
            'sampleQty' => $in('sampleQty'), 'unit' => $in('unit'), 'remarks' => $in('remarks'), 'days' => $in('days'),
        ];
        $has = fn($list, $v) => in_array($v, array_column($list, 'value'), true);
        $e = [];
        if ($f['label'] === '') {
            $e['label'] = "Please enter Request For.";
        } elseif (mb_strlen($f['label']) > $sizes['label']) {
            $e['label'] = "Request For can be at most {$sizes['label']} characters.";
        } elseif (multiRec(
            "SELECT 1 AS OK FROM BCS_INTRM_TEST WHERE UPPER(TRIM(REQUEST_LABEL)) = :p_l AND ID <> NVL(TO_NUMBER(:p_id), -1) AND ROWNUM = 1",
            [':p_l' => $f['label'], ':p_id' => $id !== '' ? $id : null]
        )) {
            $e['label'] = "An interim test with this Request For already exists.";
        }
        if (!$has($opts['stages'], $f['stage'])) {
            $e['stage'] = "Please select the stage.";
        }
        if (!isset(EPP_IMT_DEST[$f['dest']])) {
            $e['dest'] = "Please select Domestic or Export.";
        }
        if (!preg_match('/^\d{1,11}(\.\d{1,3})?$/', $f['containerQty']) || mb_strlen($f['containerQty']) > $sizes['containerQty']) {
            $e['containerQty'] = "Please enter the container quantity (a number, up to 3 decimals).";
        }
        if (!preg_match('/^\d{1,7}(\.\d{1,3})?$/', $f['sampleQty']) || (float)$f['sampleQty'] <= 0) {
            $e['sampleQty'] = "Please enter the sample quantity (above 0, up to 3 decimals).";
        }
        if (!$has($opts['units'], $f['unit'])) {
            $e['unit'] = "Please select the sample unit.";
        }
        if (mb_strlen($f['remarks']) > $sizes['remarks']) {
            $e['remarks'] = "Remarks can be at most {$sizes['remarks']} characters.";
        }
        if ($f['days'] !== '' && !preg_match('/^\d{1,4}$/', $f['days'])) {
            $e['days'] = "Please enter the days as a whole number.";
        }
        $expected = [];
        if ($row) {
            $mine = array_column(eppImtSpecs($id), null, 'id');
            foreach ((is_array($data['expected'] ?? null) ? $data['expected'] : []) as $detId => $text) {
                $detId = (string)$detId;
                if (!isset($mine[$detId])) {
                    continue;
                }
                $text = eppAdiText($text);
                if (mb_strlen($text) > $sizes['expected']) {
                    $e['expected'] = "The expected result of {$mine[$detId]['specCode']} can be at most {$sizes['expected']} characters.";
                } elseif ($text !== $mine[$detId]['expected']) {
                    $expected[$detId] = $text;
                }
            }
        }
        eppImtStop($e);

        $b = [
            ':p_l' => $f['label'], ':p_d' => $f['dest'], ':p_s' => $f['stage'], ':p_c' => $f['containerQty'], ':p_q' => $f['sampleQty'],
            ':p_u' => $f['unit'], ':p_r' => $f['remarks'], ':p_days' => $f['days'], ':p_by' => $by,
        ];
        if ($row) {
            $b[':p_id'] = $id;
            eppTaskExec(
                "UPDATE BCS_INTRM_TEST SET REQUEST_LABEL = :p_l, DMSTC_EXPRT = :p_d, STAGE = :p_s, CNTNR_QTY = :p_c, SMPL_QTY = " . eppItemNumSql(':p_q') . ",
                        UNIT = :p_u, REMARKS = :p_r, NO_OF_DAYS = " . eppItemNumSql(':p_days') . ", CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE ID = TO_NUMBER(:p_id)",
                $b
            );
            foreach ($expected as $detId => $text) {
                $b = [':p_t' => $text, ':p_by' => $by, ':p_d' => $detId, ':p_id' => $id];
                eppTaskExec("UPDATE BCS_INTRM_TEST_DET SET EXPECTED_RESULT = :p_t, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_d) AND INTRM_ID = TO_NUMBER(:p_id)", $b);
            }
            eppImtChanged($id, $empCode);
            $message = "Interim test updated.";
        } else {
            $b[':o_id'] = '';
            eppTaskExec(
                "INSERT INTO BCS_INTRM_TEST (REQUEST_LABEL, DMSTC_EXPRT, STAGE, CNTNR_QTY, SMPL_QTY, UNIT, REMARKS, NO_OF_DAYS, STATUS, CHG_ON, CHG_BY)
                 VALUES (:p_l, :p_d, :p_s, :p_c, " . eppItemNumSql(':p_q') . ", :p_u, :p_r, " . eppItemNumSql(':p_days') . ", 'N', SYSDATE, :p_by)
                 RETURNING ID INTO :o_id",
                $b,
                [':o_id']
            );
            $id = trim((string)$b[':o_id']);
            $message = "Interim test saved. Please add its specifications.";
        }
    } elseif ($action === 'addQcTable' || $action === 'addSpec') {
        eppImtRow($id);
        if ($action === 'addQcTable') {
            $table = trim((string)($data['qcTable'] ?? ''));
            if (!in_array($table, array_column(eppImtOptions()['qcTables'], 'value'), true)) {
                eppImtStop(['qcTable' => "Please select the QC table."]);
            }
            $codes = array_map(fn($r) => eppWoTrim($r['SPEC_CODE']), multiRec(
                "SELECT D.SPEC_CODE FROM BCS_QC_TABLE_DETAILS D JOIN BCS_QUALITY_SPECS S ON S.SPEC_CODE = D.SPEC_CODE
                  WHERE D.QC_TABLE = :p_t ORDER BY D.SPEC_CODE",
                [':p_t' => $table]
            ) ?: []);
            if (!$codes) {
                eppImtStop(['qcTable' => "This QC table has no specifications."]);
            }
            $b = [':p_t' => $table, ':p_id' => $id];
            eppTaskExec("UPDATE BCS_INTRM_TEST SET QC_TABLE = :p_t WHERE ID = TO_NUMBER(:p_id)", $b);
        } else {
            $spec = trim((string)($data['specCode'] ?? ''));
            if (!in_array($spec, array_column(eppImtSpecOptions($id), 'value'), true)) {
                eppImtStop(['specCode' => $spec === '' ? "Please select the specification." : "This specification is already on the test (or isn't active)."]);
            }
            $codes = [$spec];
        }
        $have = array_column(eppImtSpecs($id), 'specCode');
        $added = 0;
        foreach (array_unique($codes) as $code) {
            if (in_array($code, $have, true)) {
                continue;
            }
            $b = [':p_id' => $id, ':p_spec' => $code, ':p_by' => $by];
            $added += eppTaskExec(
                "INSERT INTO BCS_INTRM_TEST_DET (INTRM_ID, SPEC_CODE, EXPECTED_RESULT, CHG_ON, CHG_BY)
                 SELECT TO_NUMBER(:p_id), S.SPEC_CODE, S.EXPECTED_RESULT, SYSDATE, :p_by FROM BCS_QUALITY_SPECS S WHERE S.SPEC_CODE = :p_spec",
                $b
            );
        }
        if (!$added) {
            eppImtStop([$action === 'addQcTable' ? 'qcTable' : 'specCode' => "All its specifications are already on the test."]);
        }
        eppImtChanged($id, $empCode);
        $message = $added === 1 ? "Specification added." : "{$added} specifications added.";
    } elseif ($action === 'deleteSpec') {
        eppImtRow($id);
        $b = [':p_d' => trim((string)($data['detId'] ?? '')), ':p_id' => $id];
        if (!ctype_digit($b[':p_d']) || eppTaskExec("DELETE FROM BCS_INTRM_TEST_DET WHERE ID = TO_NUMBER(:p_d) AND INTRM_ID = TO_NUMBER(:p_id)", $b) !== 1) {
            apiResponse(false, "This specification wasn't found. Please reload.", null, 404);
        }
        eppImtChanged($id, $empCode);
        $message = "Specification removed.";
    } elseif ($action === 'send') {
        $row = eppImtRow($id);
        $status = eppImtStatus($row['STATUS']);
        if ($status === 'A') {
            eppImtStop(['send' => "This interim test has no changes to authorize."]);
        }
        if ($status === 'T' && eppVndOpenTask(EPP_IMT_TASK, $id) !== '') {
            eppImtStop(['send' => "This interim test is already sent for authorization."]);
        }
        if (!eppImtSpecs($id)) {
            eppImtStop(['send' => "Please add the specifications before sending it."]);
        }
        $b = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_INTRM_TEST SET STATUS = 'T' WHERE ID = TO_NUMBER(:p_id)", $b);
        if (eppTaskRaise(EPP_IMT_TASK, $id, 'INTERIM TEST - ' . trim((string)$row['REQUEST_LABEL']), $empCode) === null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "The interim test authorization task isn't set up. Please contact IT.", null, 500);
        }
        $message = "Sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }

    oci_commit($sql___func___con);
    apiResponse(true, $message, ['id' => $id, 'list' => eppImtList()] + (eppImtLoad($id) ?? []));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveItMaster: " . $e->getMessage());
    apiResponse(false, "Unable to save the interim test. Please try again.", null, 500);
}
