<?php
/*
 * QC Table: the changes, and Send For Authorization.
 * Request:  POST { action: "save", code, isNew, descr, expiry (YYYY-MM-DD), expected?: { specCode: text } }
 *           POST { action: "addSpec", code, specCode, expected }
 *           POST { action: "deleteSpec", code, specCode }
 *           POST { action: "send", code }                       the "qc_table" task
 * Response: { code, list, table, specs, specOpts }
 * Errors:   code, descr, expiry, expected; specCode, specExpected; send
 */

require_once __DIR__ . "/qcTableCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

function eppQctStop(array $errors): void
{
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
}

/** The table's row (locked for this change), or stops. */
function eppQctRow(string $code): array
{
    $r = $code === '' ? [] : multiRec("SELECT QC_TABLE, TABLE_DESCR, STATUS FROM BCS_QC_TABLES WHERE TRIM(QC_TABLE) = :p_code", [':p_code' => $code]);
    if (!$r) {
        apiResponse(false, "This QC table wasn't found.", null, 404);
    }
    $b = [':p_code' => $code];
    eppTaskExec("SELECT QC_TABLE FROM BCS_QC_TABLES WHERE TRIM(QC_TABLE) = :p_code FOR UPDATE", $b);
    return $r[0];
}

try {
    eppQctAccess($empCode, true);
    $action = (string)($data['action'] ?? '');
    $code = eppQctT($data['code'] ?? '');
    $sizes = eppQctSizes();
    $by = eppItemBy($empCode, 'BCS_QC_TABLES', 'CHG_BY');
    $message = '';

    if ($action === 'save') {
        $isNew = !empty($data['isNew']);
        $row = null;
        $e = [];
        if ($isNew) {
            $code = strtoupper($code);
            if ($code === '') {
                $e['code'] = "Please enter the QC code.";
            } elseif (mb_strlen($code) > $sizes['code'] || !preg_match('/^[A-Z0-9]+$/', $code)) {
                $e['code'] = "The QC code can be at most {$sizes['code']} letters / digits.";
            } elseif (multiRec("SELECT 1 AS OK FROM BCS_QC_TABLES WHERE TRIM(QC_TABLE) = :p_code", [':p_code' => $code])) {
                $e['code'] = "This QC code already exists.";
            }
        } else {
            $row = eppQctRow($code);
        }
        $descr = eppQctT($data['descr'] ?? '');
        $expiry = eppQctDate($data['expiry'] ?? '');
        if ($descr === '') {
            $e['descr'] = "Please enter the table description.";
        } elseif (mb_strlen($descr) > $sizes['descr']) {
            $e['descr'] = "The description can be at most {$sizes['descr']} characters.";
        }
        if ($expiry === '') {
            $e['expiry'] = "Please select the expiry date.";
        }
        $expected = [];
        if ($row) {
            $mine = array_column(eppQctSpecs($code), null, 'specCode');
            foreach ((is_array($data['expected'] ?? null) ? $data['expected'] : []) as $spec => $text) {
                $spec = (string)$spec;
                if (!isset($mine[$spec])) {
                    continue;
                }
                $text = eppQctT($text);
                if ($text === '') {
                    $e['expected'] = "Please enter the expected result of {$spec}.";
                } elseif (mb_strlen($text) > $sizes['expected']) {
                    $e['expected'] = "The expected result of {$spec} can be at most {$sizes['expected']} characters.";
                } elseif ($text !== $mine[$spec]['expected']) {
                    $expected[$spec] = $text;
                }
            }
        }
        eppQctStop($e);

        $b = [':p_code' => $code, ':p_d' => $descr, ':p_x' => $expiry, ':p_by' => $by];
        if ($isNew) {
            eppTaskExec(
                "INSERT INTO BCS_QC_TABLES (QC_TABLE, TABLE_DESCR, EXPIRY_DATE, STATUS, CHG_ON, CHG_BY)
                 VALUES (:p_code, :p_d, TO_DATE(:p_x, 'YYYY-MM-DD'), 'N', SYSDATE, :p_by)",
                $b
            );
            $message = "QC table saved. Please add its specifications.";
        } else {
            eppTaskExec(
                "UPDATE BCS_QC_TABLES SET TABLE_DESCR = :p_d, EXPIRY_DATE = TO_DATE(:p_x, 'YYYY-MM-DD'), CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE TRIM(QC_TABLE) = :p_code",
                $b
            );
            foreach ($expected as $spec => $text) {
                $b = [':p_t' => $text, ':p_code' => $code, ':p_s' => $spec];
                eppTaskExec("UPDATE BCS_QC_TABLE_DETAILS SET EXPECTED_RESULT = :p_t WHERE TRIM(QC_TABLE) = :p_code AND SPEC_CODE = :p_s", $b);
            }
            eppQctChanged($code, $empCode);
            $message = "QC table updated.";
        }
    } elseif ($action === 'addSpec') {
        $row = eppQctRow($code);
        $spec = eppQctT($data['specCode'] ?? '');
        $text = eppQctT($data['expected'] ?? '');
        $e = [];
        if (!in_array($spec, array_column(eppQctSpecOptions($code), 'value'), true)) {
            $e['specCode'] = $spec === '' ? "Please select the specification." : "This specification is already on the table (or isn't authorized).";
        }
        if ($text === '') {
            $e['specExpected'] = "Please enter the expected result.";
        } elseif (mb_strlen($text) > $sizes['expected']) {
            $e['specExpected'] = "The expected result can be at most {$sizes['expected']} characters.";
        }
        eppQctStop($e);
        $b = [':p_t' => trim((string)$row['QC_TABLE']), ':p_s' => $spec, ':p_e' => $text];
        eppTaskExec("INSERT INTO BCS_QC_TABLE_DETAILS (QC_TABLE, SPEC_CODE, EXPECTED_RESULT, STATUS) VALUES (:p_t, :p_s, :p_e, 'A')", $b);
        eppQctChanged($code, $empCode);
        $message = "Specification added.";
    } elseif ($action === 'deleteSpec') {
        eppQctRow($code);
        $b = [':p_code' => $code, ':p_s' => eppQctT($data['specCode'] ?? '')];
        if ($b[':p_s'] === '' || eppTaskExec("DELETE FROM BCS_QC_TABLE_DETAILS WHERE TRIM(QC_TABLE) = :p_code AND SPEC_CODE = :p_s", $b) < 1) {
            apiResponse(false, "This specification isn't on the table. Please reload.", null, 404);
        }
        eppQctChanged($code, $empCode);
        $message = "Specification removed.";
    } elseif ($action === 'send') {
        $row = eppQctRow($code);
        $status = eppQctStatus($row['STATUS']);
        if ($status === 'A') {
            eppQctStop(['send' => "This QC table has no changes to authorize."]);
        }
        if ($status === 'T' && eppVndOpenTask(EPP_QCT_TASK, $code) !== '') {
            eppQctStop(['send' => "This QC table is already sent for authorization."]);
        }
        if (!eppQctSpecs($code)) {
            eppQctStop(['send' => "Please add the specifications before sending it."]);
        }
        $b = [':p_code' => $code];
        eppTaskExec("UPDATE BCS_QC_TABLES SET STATUS = 'T' WHERE TRIM(QC_TABLE) = :p_code", $b);
        if (eppTaskRaise(EPP_QCT_TASK, $code, 'QC TABLE - ' . $code . ' - ' . trim((string)$row['TABLE_DESCR']), $empCode) === null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "The QC table authorization task isn't set up. Please contact IT.", null, 500);
        }
        $message = "Sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }

    oci_commit($sql___func___con);
    apiResponse(true, $message, ['code' => $code, 'list' => eppQctList()] + (eppQctLoad($code) ?? []));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveQcTable: " . $e->getMessage());
    apiResponse(false, "Unable to save the QC table. Please try again.", null, 500);
}
