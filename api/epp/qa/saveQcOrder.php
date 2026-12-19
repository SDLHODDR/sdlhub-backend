<?php
/*
 * QC Order: the changes (QC, holding the order's "qc_order" task).
 * Request:  POST { action: "save" | "send", no, relDate, lotNo, remarks, sampleQty, retQty, passedQty, results: { specCode: actual } }
 *                  "send" also saves, then closes "qc_order" and raises "qc_conf" (Send For Authorization)
 *           POST { action: "remark", no, remarks }      only the test remarks (the old Update Remark)
 *           POST { action: "deleteDoc", no, docId }     removes a document
 * Response: the order, as getQcOrder.php?no= ({ order, can, specs, docs, ... })
 * Errors:   relDate, lotNo, remarks, sampleQty, retQty, passedQty, results
 */

require_once __DIR__ . "/qcOrderCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

function eppQcoStop(array $errors): void
{
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
}

/** Checks and saves the test (header + results). */
function eppQcoSave(array $r, array $data, bool $sending, string $empCode): void
{
    $sizes = eppQcoSizes();
    $no = eppQcoT($r['QORDER_NO']);
    [, $fr, $to] = eppAdiYear();
    $errors = [];

    $pending = eppQcoPendingInterim($r);
    if ($pending > 0) {
        apiResponse(false, "{$pending} interim test(s) of work order " . eppQcoT($r['WORK_ORDER']) . " aren't authorized yet. "
            . "The test can be saved once they are.", null, 409);
    }

    $rel = eppAdiDate($data['relDate'] ?? '');
    if ($rel === '') {
        $errors['relDate'] = "Please enter the date.";
    } elseif ($fr !== '' && ($rel < $fr || $rel > $to)) {
        $errors['relDate'] = "The date must be in the chosen year.";
    } elseif ($rel < (string)$r['QDATE']) {
        $errors['relDate'] = "The date can't be before the order date.";
    } elseif ($rel > date('Y-m-d')) {
        $errors['relDate'] = "The date can't be after today.";
    }

    $lot = eppQcoT($r['LOT_NO']);
    if (eppQcoLotEditable($r)) {
        $lot = mb_strtoupper(eppAdiText($data['lotNo'] ?? ''));
        if ($lot === '') {
            $errors['lotNo'] = "Please enter the AR / lot number.";
        } elseif (mb_strlen($lot) > $sizes['lotNo']) {
            $errors['lotNo'] = "The AR / lot number can be at most {$sizes['lotNo']} characters.";
        }
    }

    $remarks = trim((string)($data['remarks'] ?? ''));
    if (mb_strlen($remarks) > $sizes['remarks']) {
        $errors['remarks'] = "The test remarks can be at most {$sizes['remarks']} characters.";
    }

    $q = [];
    foreach (['sampleQty' => 'QC sample quantity', 'retQty' => 'retention quantity', 'passedQty' => 'passed quantity'] as $k => $label) {
        $v = eppQcoQty($data[$k] ?? '');
        if ($v === '') {
            $errors[$k] = "Please enter a valid {$label} (up to 3 decimals).";
        }
        $q[$k] = $v;
    }
    if (trim((string)($data['passedQty'] ?? '')) === '') {
        $errors['passedQty'] = "Please enter the passed quantity.";
    }
    $qtyM = eppQcoMilli($r['QTY']);
    $rejM = 0;
    if (!isset($errors['sampleQty']) && !isset($errors['retQty']) && !isset($errors['passedQty'])) {
        $rejM = $qtyM - eppQcoMilli($q['sampleQty']) - eppQcoMilli($q['retQty']) - eppQcoMilli($q['passedQty']);
        if ($rejM < 0) {
            $errors['passedQty'] = "Sample, retention and passed quantity add up to more than the quantity (" . eppQcoFromMilli($qtyM) . ").";
        }
    }

    $specs = eppQcoSpecs($r, true);
    $results = is_array($data['results'] ?? null) ? $data['results'] : [];
    $values = [];
    foreach ($specs as $s) {
        $v = array_key_exists($s['specCode'], $results) ? trim(preg_replace('/\s+/u', ' ', (string)$results[$s['specCode']])) : $s['actual'];
        if (mb_strlen($v) > $sizes['result']) {
            $errors['results'] = "The observation of {$s['specCode']} can be at most {$sizes['result']} characters.";
        }
        $values[$s['specCode']] = $v;
    }
    if ($sending && !isset($errors['results'])) {
        $empty = array_values(array_filter($specs, fn($s) => $values[$s['specCode']] === ''));
        if (!$specs) {
            $errors['results'] = "This item has no specifications for " . eppQcoT($r['SITE_CODE']) . ". Please add them in QC Item Specs.";
        } elseif ($empty) {
            $errors['results'] = "Please enter the observation of " . implode(', ', array_column($empty, 'specCode')) . ".";
        }
    }
    eppQcoStop($errors);

    $num = fn($x) => eppItemNumSql($x);
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $b = [
        ':p_rel' => $rel, ':p_pass' => $q['passedQty'], ':p_rej' => eppQcoFromMilli($rejM), ':p_smpl' => $q['sampleQty'], ':p_ret' => $q['retQty'],
        ':p_rem' => $remarks === '' ? null : $remarks, ':p_lot' => $lot === '' ? null : $lot, ':p_by' => $by, ':p_no' => $no,
    ];
    eppTaskExec(
        "UPDATE BCS_QC_ORDER SET REL_DATE = TO_DATE(:p_rel, 'YYYY-MM-DD'), QTY_PASSED = {$num(':p_pass')}, QTY_REJECTED = {$num(':p_rej')},
                QTY_SAMPLE = {$num(':p_smpl')}, RET_SAMPLE = {$num(':p_ret')}, INTR_REMARKS = :p_rem, LOT_NO = :p_lot, CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE QORDER_NO = :p_no",
        $b
    );
    $d = [':p_no' => $no];
    eppTaskExec("DELETE FROM BCS_QC_ORDER_DETAILS WHERE QORDER_NO = :p_no", $d);
    foreach (array_values($specs) as $i => $s) {
        $ib = [
            ':p_no' => $no, ':p_spec' => $s['specCode'], ':p_seq' => (string)($i + 1), ':p_exp' => $s['expected'] === '' ? null : $s['expected'],
            ':p_act' => $values[$s['specCode']] === '' ? null : $values[$s['specCode']], ':p_item' => eppQcoT($r['ITEM_CODE']),
            ':p_sec' => (string)($i + 1), ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_QC_ORDER_DETAILS (QORDER_NO, SPEC_CODE, SPEC_SEQ, EXPECTED_RESULT, ACTUAL_RESULT, ITEM_CODE, CHG_ON, CHG_BY,
                                               ANALYSIS_DATE, SAMPLE_SEQ)
             VALUES (:p_no, :p_spec, TO_NUMBER(:p_seq), :p_exp, :p_act, :p_item, SYSDATE + TO_NUMBER(:p_sec) / 86400, :p_by, SYSDATE, 1)",
            $ib
        );
    }
}

try {
    eppQcoAccess($empCode);
    $action = (string)($data['action'] ?? '');
    $no = mb_strtoupper(trim((string)($data['no'] ?? '')));
    $msg = '';

    if ($action === 'deleteDoc') {
        $loaded = eppQcoLoad($no, $empCode, eppQcoAccess($empCode));
        if (!$loaded || $loaded['order']['site'] !== eppTaskSite()) {
            apiResponse(false, "QC order {$no} wasn't found for the chosen company.", null, 404);
        }
        if (!$loaded['canDocs']) {
            apiResponse(false, "You can't change this QC order's documents.", null, 403);
        }
        $docId = trim((string)($data['docId'] ?? ''));
        $doc = ctype_digit($docId) ? (multiRec(
            "SELECT DOC_PATH FROM BCS_QC_ORDER_DOC WHERE ID = TO_NUMBER(:p_id) AND QORDER_NO = :p_no",
            [':p_id' => $docId, ':p_no' => $no]
        )[0] ?? null) : null;
        if (!$doc) {
            apiResponse(false, "This document no longer exists.", null, 404);
        }
        $b = [':p_id' => $docId];
        eppTaskExec("DELETE FROM BCS_QC_ORDER_DOC WHERE ID = TO_NUMBER(:p_id)", $b);
        oci_commit($sql___func___con);
        $path = trim((string)$doc['DOC_PATH']);
        if (strpos($path, EPP_QCO_DOC_DIR . '/') === 0 && strpos($path, '..') === false && is_file(documentRootPath($path))) {
            @unlink(documentRootPath($path));
        }
        apiResponse(true, "Document removed.", eppQcoLoad($no, $empCode, eppQcoAccess($empCode)));
    }

    if (!in_array($action, ['save', 'send', 'remark'], true)) {
        apiResponse(false, "Invalid action.", null, 400);
    }
    $r = eppQcoLock($no, $empCode);

    if ($action === 'remark') {
        $sizes = eppQcoSizes();
        $remarks = trim((string)($data['remarks'] ?? ''));
        if (mb_strlen($remarks) > $sizes['remarks']) {
            eppQcoStop(['remarks' => "The test remarks can be at most {$sizes['remarks']} characters."]);
        }
        $b = [':p_rem' => $remarks === '' ? null : $remarks, ':p_no' => $no];
        eppTaskExec("UPDATE BCS_QC_ORDER SET INTR_REMARKS = :p_rem WHERE QORDER_NO = :p_no", $b);
        $msg = "Test remarks of {$no} updated.";
    } else {
        eppQcoSave($r, $data, $action === 'send', $empCode);
        $msg = "QC order {$no} saved.";
        if ($action === 'send') {
            $site = eppQcoT($r['SITE_CODE']);
            $ref = eppQcoCloseTask($no, $site, $empCode);
            eppQcoRaise(EPP_QCO_CONF, $no, eppQcoConfDesc($r), eppQcoT($r['ITEM_SER']), $ref, $empCode);
            $b = [':p_no' => $no];
            eppTaskExec("UPDATE BCS_QC_ORDER SET STATUS = 'T', STATUS_DATE = SYSDATE WHERE QORDER_NO = :p_no", $b);
            $msg = "QC order {$no} sent for authorization.";
        }
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppQcoLoad($no, $empCode, eppQcoAccess($empCode)));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveQcOrder: " . $e->getMessage());
    apiResponse(false, "Unable to save the QC order. Please try again.", null, 500);
}
