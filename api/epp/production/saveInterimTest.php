<?php
/*
 * Interim Test: the changes.
 * Request:  POST { action: "save" | "send", id?, workOrder, requestFor, date, stage, dest, containerQty, sampleQty, unit, sampleDate }
 *                  the request (Production, while New); "send" also saves it, then closes "intrm_test_release" and raises
 *                  "intrm_test" (QC)
 *           POST { action: "saveResults" | "sendResults", id, arNo, results: { detId: actual result } }
 *                  QC's results (while with QC); "sendResults" also saves them, then closes "intrm_test" and raises "intrm_test_conf"
 *           POST { action: "addQcTable", id, qcTable }   adds the QC table's specifications not on the test yet
 *           POST { action: "addSpec", id, specCode }     adds one specification
 *           POST { action: "deleteSpec", id, detId }     removes one
 * Response: the test, as getInterimTest.php?id= ({ test, can, specs, specOpts })
 * Errors:   workOrder, requestFor, date, stage, dest, containerQty, sampleQty, unit, sampleDate; arNo, results, qcTable, specCode
 */

require_once __DIR__ . "/interimTestCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** Stops with the first error when there are any. */
function eppItStop(array $errors): void
{
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
}

/** Saves QC's AR number and results (only the test's own specifications). */
function eppItSaveResults(string $id, array $data, bool $sending, string $by): void
{
    $sizes = eppItSizes();
    $ar = mb_strtoupper(eppAdiText($data['arNo'] ?? ''));
    $results = is_array($data['results'] ?? null) ? $data['results'] : [];
    $specs = eppItSpecs($id);
    $errors = [];
    if ($ar === '' && $sending) {
        $errors['arNo'] = "Please enter the AR number.";
    } elseif ($sizes['arNo'] > 0 && mb_strlen($ar) > $sizes['arNo']) {
        $errors['arNo'] = "The AR number can be at most {$sizes['arNo']} characters.";
    }
    $values = [];
    foreach ($specs as $s) {
        $v = array_key_exists($s['id'], $results) ? eppAdiText($results[$s['id']]) : $s['actual'];
        if ($sizes['result'] > 0 && mb_strlen($v) > $sizes['result']) {
            $errors['results'] = "The actual result of {$s['specCode']} can be at most {$sizes['result']} characters.";
        }
        $values[$s['id']] = $v;
    }
    if ($sending && !isset($errors['results'])) {
        $empty = array_values(array_filter($specs, fn($s) => $values[$s['id']] === ''));
        if (!$specs) {
            $errors['results'] = "Please add the specifications to test.";
        } elseif ($empty) {
            $errors['results'] = "Please enter the actual result of " . implode(', ', array_column($empty, 'specCode')) . ".";
        }
    }
    eppItStop($errors);

    $b = [':p_ar' => $ar === '' ? null : $ar, ':p_id' => $id];
    eppTaskExec("UPDATE BCS_WO_INTRM_TEST SET AR_NO = :p_ar WHERE ID = TO_NUMBER(:p_id)", $b);
    foreach ($specs as $s) {
        if ($values[$s['id']] === $s['actual']) {
            continue;
        }
        $b = [':p_res' => $values[$s['id']] === '' ? null : $values[$s['id']], ':p_by' => $by, ':p_did' => $s['id'], ':p_id' => $id];
        eppTaskExec(
            "UPDATE BCS_WO_INTRM_TEST_DET SET ACTUAL_RESULT = :p_res, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_did) AND INTRM_ID = TO_NUMBER(:p_id)",
            $b
        );
    }
}

try {
    $access = eppItAccess($empCode);
    $site = eppAdiSite();
    $action = (string)($data['action'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $num = fn($b) => eppItemNumSql($b);
    $message = '';

    if ($action === 'save' || $action === 'send') {
        if ($action === 'send' && $id === '') {
            apiResponse(false, "Please save the interim test first.", null, 400);
        }
        $row = $id !== '' ? eppItLock($id, $empCode, $access, 'request') : null;
        if (!$row && $access !== 'edit') {
            apiResponse(false, "You can't add an interim test.", null, 403);
        }
        $wo = trim((string)($data['workOrder'] ?? ''));
        $label = eppAdiText($data['requestFor'] ?? '');
        $date = eppAdiDate($data['date'] ?? '');
        $stage = trim((string)($data['stage'] ?? ''));
        $dest = trim((string)($data['dest'] ?? ''));
        $cntr = eppAdiQty($data['containerQty'] ?? '');
        $smpl = eppAdiQty($data['sampleQty'] ?? '');
        $unit = trim((string)($data['unit'] ?? ''));
        $smplDate = eppAdiDate($data['sampleDate'] ?? '');
        [, $fr, $to] = eppAdiYear();
        $inYear = fn($d) => ($fr === '' || $d >= $fr) && ($to === '' || $d <= $to);
        $opts = eppItOptions();
        $sizes = eppItSizes();

        $errors = [];
        if ($wo === '') {
            $errors['workOrder'] = "Please select the work order.";
        } elseif (!in_array($wo, array_column(eppItOrders($site, eppWoTrim($row['WORK_ORDER'] ?? '')), 'value'), true)) {
            $errors['workOrder'] = "Please select a released work order of this company (with materials issued).";
        }
        if ($label === '') {
            $errors['requestFor'] = "Please enter what the test is requested for.";
        } elseif ($sizes['requestFor'] > 0 && mb_strlen($label) > $sizes['requestFor']) {
            $errors['requestFor'] = "Request For can be at most {$sizes['requestFor']} characters.";
        }
        if ($date === '') {
            $errors['date'] = "Please enter the date.";
        } elseif (!$inYear($date)) {
            $errors['date'] = "The date must be in the chosen year.";
        }
        if ($stage === '' || !in_array($stage, array_column($opts['stages'], 'value'), true)) {
            $errors['stage'] = "Please select the stage.";
        }
        if (!isset(EPP_IT_DEST[$dest])) {
            $errors['dest'] = "Please select Domestic or Export.";
        }
        if ($cntr === '') {
            $errors['containerQty'] = "Please enter a container quantity above 0 (up to 3 decimals).";
        }
        if ($smpl === '') {
            $errors['sampleQty'] = "Please enter a sample quantity above 0 (up to 3 decimals).";
        }
        if ($unit === '' || !in_array($unit, array_column($opts['units'], 'value'), true)) {
            $errors['unit'] = "Please select the sample unit.";
        }
        if ($smplDate === '') {
            $errors['sampleDate'] = "Please enter the sample date.";
        } elseif (!$inYear($smplDate)) {
            $errors['sampleDate'] = "The sample date must be in the chosen year.";
        }
        eppItStop($errors);

        $b = [
            ':p_label' => $label, ':p_date' => $date, ':p_wo' => $wo, ':p_dest' => $dest, ':p_stage' => $stage, ':p_cntr' => $cntr,
            ':p_smpl' => $smpl, ':p_unit' => $unit, ':p_sdate' => $smplDate, ':p_by' => $by,
        ];
        if (!$row) {
            $b[':p_new'] = '';
            eppTaskExec(
                "INSERT INTO BCS_WO_INTRM_TEST (REQUEST_LABEL, REQUEST_DATE, WORK_ORDER, DMSTC_EXPRT, STAGE, CNTNR_QTY, SMPL_QTY, UNIT, SMPL_DATE,
                                                STATUS, CHG_ON, CHG_BY)
                 VALUES (:p_label, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_wo, :p_dest, :p_stage, {$num(':p_cntr')}, {$num(':p_smpl')}, :p_unit,
                         TO_DATE(:p_sdate, 'YYYY-MM-DD'), 'N', SYSDATE, :p_by)
                 RETURNING TO_CHAR(ID) INTO :p_new",
                $b,
                [':p_new']
            );
            $id = trim((string)$b[':p_new']);
            if ($id === '') {
                throw new RuntimeException("BCS_WO_INTRM_TEST gave no ID (its ID trigger is missing?)");
            }
        } else {
            $b[':p_id'] = $id;
            eppTaskExec(
                "UPDATE BCS_WO_INTRM_TEST SET REQUEST_LABEL = :p_label, REQUEST_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), WORK_ORDER = :p_wo,
                        DMSTC_EXPRT = :p_dest, STAGE = :p_stage, CNTNR_QTY = {$num(':p_cntr')}, SMPL_QTY = {$num(':p_smpl')}, UNIT = :p_unit,
                        SMPL_DATE = TO_DATE(:p_sdate, 'YYYY-MM-DD'), CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE ID = TO_NUMBER(:p_id)",
                $b
            );
        }
        $message = "Saved.";
        if ($action === 'send') {
            $ref = eppItCloseTask(EPP_IT_RELEASE, $id, $site, $empCode);
            eppItRaise(EPP_IT_QC, eppItRow($id), 'I', $ref, $empCode);
            $message = "Sent to QC.";
        }
    } elseif ($action === 'saveResults' || $action === 'sendResults') {
        eppItLock($id, $empCode, $access, 'results');
        $sending = $action === 'sendResults';
        eppItSaveResults($id, $data, $sending, $by);
        $message = "Saved.";
        if ($sending) {
            $ref = eppItCloseTask(EPP_IT_QC, $id, $site, $empCode);
            eppItRaise(EPP_IT_CONF, eppItRow($id), 'T', $ref, $empCode);
            $message = "Sent for authorization.";
        }
    } elseif ($action === 'addQcTable' || $action === 'addSpec') {
        eppItLock($id, $empCode, $access, 'results');
        $codes = [];
        if ($action === 'addQcTable') {
            $table = trim((string)($data['qcTable'] ?? ''));
            if ($table === '' || !in_array($table, array_column(eppItOptions()['qcTables'], 'value'), true)) {
                eppItStop(['qcTable' => "Please select the QC table."]);
            }
            $codes = array_map(fn($r) => eppWoTrim($r['SPEC_CODE']), multiRec(
                "SELECT D.SPEC_CODE FROM BCS_QC_TABLE_DETAILS D JOIN BCS_QUALITY_SPECS S ON S.SPEC_CODE = D.SPEC_CODE
                  WHERE D.QC_TABLE = :p_t ORDER BY D.SPEC_CODE",
                [':p_t' => $table]
            ) ?: []);
            if (!$codes) {
                eppItStop(['qcTable' => "This QC table has no specifications."]);
            }
            $b = [':p_t' => $table, ':p_id' => $id];
            eppTaskExec("UPDATE BCS_WO_INTRM_TEST SET QC_TABLE = :p_t WHERE ID = TO_NUMBER(:p_id)", $b);
        } else {
            $spec = trim((string)($data['specCode'] ?? ''));
            if ($spec === '' || !in_array($spec, array_column(eppItSpecOptions($id), 'value'), true)) {
                eppItStop(['specCode' => $spec === '' ? "Please select the specification." : "This specification is already on the test (or isn't active)."]);
            }
            $codes = [$spec];
        }
        $have = array_column(eppItSpecs($id), 'specCode');
        $added = 0;
        foreach (array_unique($codes) as $code) {
            if (in_array($code, $have, true)) {
                continue;
            }
            $b = [':p_id' => $id, ':p_spec' => $code, ':p_by' => $by];
            $added += eppTaskExec(
                "INSERT INTO BCS_WO_INTRM_TEST_DET (INTRM_ID, SPEC_CODE, EXPECTED_RESULT, TEST_DATE, CHG_ON, CHG_BY)
                 SELECT TO_NUMBER(:p_id), S.SPEC_CODE, S.EXPECTED_RESULT, SYSDATE, SYSDATE, :p_by FROM BCS_QUALITY_SPECS S WHERE S.SPEC_CODE = :p_spec",
                $b
            );
        }
        $message = $added ? ($added === 1 ? "Specification added." : "{$added} specifications added.") : "Its specifications are already on the test.";
    } elseif ($action === 'deleteSpec') {
        eppItLock($id, $empCode, $access, 'results');
        $b = [':p_did' => trim((string)($data['detId'] ?? '')), ':p_id' => $id];
        if (!ctype_digit($b[':p_did']) || !eppTaskExec("DELETE FROM BCS_WO_INTRM_TEST_DET WHERE ID = TO_NUMBER(:p_did) AND INTRM_ID = TO_NUMBER(:p_id)", $b)) {
            apiResponse(false, "This specification was already removed. Please reload.", null, 404);
        }
        $message = "Specification removed.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }

    oci_commit($sql___func___con);
    apiResponse(true, $message, eppItLoad($id, $empCode, $access));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveInterimTest: " . $e->getMessage());
    apiResponse(false, "Unable to save the interim test. Please try again.", null, 500);
}
