<?php
/*
 * QC Specification: the changes, and Send For Authorization.
 * Request:  POST { action: "save", code, isNew, type, descr, expected }
 *           POST { action: "saveTech", code, id?, seq, label, alias, unit }   adds / changes a technical row
 *           POST { action: "deleteTech", code, id }
 *           POST { action: "send", code }                                     the "quality_spec" task
 * Response: { code, list, spec, tech }
 * Errors:   code, type, descr, expected; seq, label, alias, unit; send
 */

require_once __DIR__ . "/qualitySpecCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

function eppQspStop(array $errors): void
{
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
}

/** The spec's row (locked for this change), or stops. */
function eppQspRow(string $code): array
{
    $r = $code === '' ? [] : multiRec("SELECT SPEC_CODE, SPEC_DESCR, STATUS FROM BCS_QUALITY_SPECS WHERE TRIM(SPEC_CODE) = :p_code", [':p_code' => $code]);
    if (!$r) {
        apiResponse(false, "This specification wasn't found.", null, 404);
    }
    $b = [':p_code' => $code];
    eppTaskExec("SELECT SPEC_CODE FROM BCS_QUALITY_SPECS WHERE TRIM(SPEC_CODE) = :p_code FOR UPDATE", $b);
    return $r[0];
}

try {
    eppQspAccess($empCode, true);
    $action = (string)($data['action'] ?? '');
    $code = eppQspT($data['code'] ?? '');
    $sizes = eppQspSizes();
    $by = eppItemBy($empCode, 'BCS_QUALITY_SPECS', 'CHG_BY');
    $message = '';

    if ($action === 'save') {
        $isNew = !empty($data['isNew']);
        if ($isNew) {
            $code = strtoupper($code);
        }
        $f = ['type' => eppQspT($data['type'] ?? ''), 'descr' => eppQspT($data['descr'] ?? ''), 'expected' => eppQspT($data['expected'] ?? '')];
        $e = [];
        if ($isNew) {
            if ($code === '') {
                $e['code'] = "Please enter the specification code.";
            } elseif (mb_strlen($code) > $sizes['code'] || !preg_match('/^[A-Z0-9]+$/', $code)) {
                $e['code'] = "The code can be at most {$sizes['code']} letters / digits.";
            } elseif (multiRec("SELECT 1 AS OK FROM BCS_QUALITY_SPECS WHERE TRIM(SPEC_CODE) = :p_code", [':p_code' => $code])) {
                $e['code'] = "This specification code already exists.";
            }
        } else {
            eppQspRow($code);
        }
        if (!in_array($f['type'], array_column(eppQspOptions()['types'], 'value'), true)) {
            $e['type'] = "Please select the specification type.";
        } elseif (mb_strlen($f['type']) > $sizes['type']) {
            $e['type'] = "This specification type's code is too long for the specification.";
        }
        if ($f['descr'] === '') {
            $e['descr'] = "Please enter the description.";
        } elseif (mb_strlen($f['descr']) > $sizes['descr']) {
            $e['descr'] = "The description can be at most {$sizes['descr']} characters.";
        }
        if ($f['expected'] === '') {
            $e['expected'] = "Please enter the expected result.";
        } elseif (mb_strlen($f['expected']) > $sizes['expected']) {
            $e['expected'] = "The expected result can be at most {$sizes['expected']} characters.";
        }
        eppQspStop($e);

        $b = [':p_code' => $code, ':p_t' => $f['type'], ':p_d' => $f['descr'], ':p_e' => $f['expected'], ':p_by' => $by];
        if ($isNew) {
            eppTaskExec(
                "INSERT INTO BCS_QUALITY_SPECS (SPEC_CODE, SPEC_TYPE, SPEC_DESCR, EXPECTED_RESULT, STATUS, CHG_ON, CHG_BY)
                 VALUES (:p_code, :p_t, :p_d, :p_e, 'N', SYSDATE, :p_by)",
                $b
            );
            $message = "Specification saved. Send it for authorization when it's ready.";
        } else {
            eppTaskExec(
                "UPDATE BCS_QUALITY_SPECS SET SPEC_TYPE = :p_t, SPEC_DESCR = :p_d, EXPECTED_RESULT = :p_e, CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE TRIM(SPEC_CODE) = :p_code",
                $b
            );
            eppQspChanged($code, $empCode);
            $message = "Specification updated.";
        }
    } elseif ($action === 'saveTech') {
        $spec = eppQspRow($code);
        $id = trim((string)($data['id'] ?? ''));
        $f = [
            'seq'   => trim((string)($data['seq'] ?? '')),
            'label' => eppQspT($data['label'] ?? ''),
            'alias' => strtoupper(eppQspT($data['alias'] ?? '')),
            'unit'  => eppQspT($data['unit'] ?? ''),
        ];
        $rows = eppQspTech($code);
        if ($id !== '' && !in_array($id, array_column($rows, 'id'), true)) {
            apiResponse(false, "This technical specification row wasn't found. Please reload.", null, 404);
        }
        $others = array_filter($rows, fn($r) => $r['id'] !== $id);
        $e = [];
        if (!preg_match('/^\d{1,2}$/', $f['seq'])) {
            $e['seq'] = "Please enter the sequence (1 to 2 digits).";
        }
        if ($f['label'] === '') {
            $e['label'] = "Please enter the label.";
        } elseif (mb_strlen($f['label']) > $sizes['label']) {
            $e['label'] = "The label can be at most {$sizes['label']} characters.";
        }
        if (!preg_match('/^[A-Z0-9]$/', $f['alias'])) {
            $e['alias'] = "Please enter the label alias (one letter or digit).";
        } elseif (in_array($f['alias'], array_map('strtoupper', array_column($others, 'alias')), true)) {
            $e['alias'] = "This alias is already used in this specification.";
        }
        if ($f['unit'] !== '' && !in_array($f['unit'], array_column(eppQspOptions()['units'], 'value'), true)) {
            $e['unit'] = "Please select a valid unit.";
        }
        eppQspStop($e);
        $b = [':p_code' => $code, ':p_seq' => $f['seq'], ':p_l' => $f['label'], ':p_a' => $f['alias'], ':p_u' => $f['unit'], ':p_by' => $by];
        if ($id !== '') {
            $b[':p_id'] = $id;
            eppTaskExec(
                "UPDATE BCS_QC_SPECS_TECH SET UDF_SEQ = TO_NUMBER(:p_seq), UDF_LBL = :p_l, UDF_ALIAS = :p_a, UNIT = :p_u, STATUS = 'A',
                        CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE ID = TO_NUMBER(:p_id) AND TRIM(SPEC_CODE) = :p_code",
                $b
            );
            $message = "Technical specification updated.";
        } else {
            $b[':p_spec'] = trim((string)$spec['SPEC_CODE']);
            eppTaskExec(
                "INSERT INTO BCS_QC_SPECS_TECH (SPEC_CODE, UDF_SEQ, UDF_LBL, UDF_ALIAS, UNIT, STATUS, CHG_ON, CHG_BY)
                 VALUES (:p_spec, TO_NUMBER(:p_seq), :p_l, :p_a, :p_u, 'A', SYSDATE, :p_by)",
                $b
            );
            $message = "Technical specification added.";
        }
        eppQspChanged($code, $empCode);
    } elseif ($action === 'deleteTech') {
        eppQspRow($code);
        $b = [':p_id' => trim((string)($data['id'] ?? '')), ':p_code' => $code];
        if (!ctype_digit($b[':p_id']) || eppTaskExec("DELETE FROM BCS_QC_SPECS_TECH WHERE ID = TO_NUMBER(:p_id) AND TRIM(SPEC_CODE) = :p_code", $b) !== 1) {
            apiResponse(false, "This technical specification row wasn't found. Please reload.", null, 404);
        }
        eppQspChanged($code, $empCode);
        $message = "Technical specification removed.";
    } elseif ($action === 'send') {
        $row = eppQspRow($code);
        $status = eppQspStatus($row['STATUS']);
        if ($status === 'A') {
            eppQspStop(['send' => "This specification has no changes to authorize."]);
        }
        if ($status === 'T' && eppVndOpenTask(EPP_QSP_TASK, $code) !== '') {
            eppQspStop(['send' => "This specification is already sent for authorization."]);
        }
        $b = [':p_code' => $code];
        eppTaskExec("UPDATE BCS_QUALITY_SPECS SET STATUS = 'T' WHERE TRIM(SPEC_CODE) = :p_code", $b);
        if (eppTaskRaise(EPP_QSP_TASK, $code, 'QC SPECIFICATION - ' . $code . ' - ' . trim((string)$row['SPEC_DESCR']), $empCode) === null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "The specification authorization task isn't set up. Please contact IT.", null, 500);
        }
        $message = "Sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }

    oci_commit($sql___func___con);
    apiResponse(true, $message, ['code' => $code, 'list' => eppQspList()] + (eppQspLoad($code) ?? []));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveQualitySpec: " . $e->getMessage());
    apiResponse(false, "Unable to save the specification. Please try again.", null, 500);
}
