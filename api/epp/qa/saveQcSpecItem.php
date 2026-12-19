<?php
/*
 * QC Item Specs: the changes (saved straight away, no task).
 * Request:  POST { action: "save", item, rows: [{ specCode, seq, expected }] }   the sequence and expected result of each test
 *           POST { action: "addTables", item, tables: [code] }    the tests of Authorized QC tables the item doesn't have
 *           POST { action: "addSpec", item, specCode, expected }   one Authorized specification
 *           POST { action: "deleteSpec", item, specCode }
 * Response: { item, specs, specOpts, tableOpts, list } (the item, as getQcSpecItem.php?item=, and the picker's list)
 * Errors:   rows (save: { "seq.<code>" | "expected.<code>": message }), tables, specCode, expected
 */

require_once __DIR__ . "/qcSpecItemCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** Undoes the header change and stops with the message. */
function eppQsiStop(string $message, int $code = 400, ?array $errors = null): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message, null, $code, $errors);
}

try {
    eppQsiAccess($empCode, true);
    $site = eppQsiSite();
    $action = (string)($data['action'] ?? '');
    $item = eppQsiItem($site, mb_strtoupper(trim((string)($data['item'] ?? ''))));
    if (!$item) {
        apiResponse(false, "Please select an item of {$site}.", null, 400, ['item' => "Please select the item."]);
    }
    $code = $item['code'];
    $max = eppQsiSizes()['expected'];
    // The header row first (made when missing): it also holds the item while it changes.
    eppQsiTouch($site, $code, $empCode);
    $specs = eppQsiSpecs($site, $code);
    $have = array_column($specs, null, 'specCode');
    $msg = '';

    if ($action === 'save') {
        $rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];
        $byCode = [];
        foreach ($rows as $r) {
            if (is_array($r) && isset($have[(string)($r['specCode'] ?? '')])) {
                $byCode[(string)$r['specCode']] = $r;
            }
        }
        $errors = [];
        $out = [];
        foreach ($specs as $s) {
            $c = $s['specCode'];
            $r = $byCode[$c] ?? ['seq' => $s['seq'], 'expected' => $s['expected']];
            $seq = eppQsiSeq($r['seq'] ?? '');
            $exp = trim((string)($r['expected'] ?? ''));
            if ($seq === '') {
                $errors["seq.{$c}"] = "Please enter the sequence of {$c} (up to 3 digits and 2 decimals).";
            }
            if ($exp === '') {
                $errors["expected.{$c}"] = "Please enter the expected result of {$c}.";
            } elseif (mb_strlen($exp) > $max) {
                $errors["expected.{$c}"] = "The expected result of {$c} can be at most {$max} characters.";
            }
            $out[] = ['spec' => $c, 'ref' => $s['ref'], 'seq' => $seq, 'exp' => $exp];
        }
        if (!$specs) {
            $errors['rows'] = "Please add the tests first.";
        }
        if ($errors) {
            eppQsiStop(reset($errors), 400, $errors);
        }
        $d = [':p_item' => $code, ':p_site' => $site];
        eppTaskExec("DELETE FROM BCS_QC_SPEC_ITEM_DETAILS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site", $d);
        foreach ($out as $o) {
            eppQsiInsert($site, $code, $o['ref'], $o['spec'], $o['exp'], $o['seq']);
        }
        $msg = "Tests of {$code} saved.";
    } elseif ($action === 'addTables') {
        $tables = array_values(array_unique(array_filter(array_map(fn($t) => mb_strtoupper(trim((string)$t)), is_array($data['tables'] ?? null) ? $data['tables'] : []))));
        if (!$tables) {
            eppQsiStop("Please select the QC tables.", 400, ['tables' => "Please select the QC tables."]);
        }
        $binds = [];
        foreach ($tables as $i => $t) {
            $binds[":p_t{$i}"] = $t;
        }
        $rows = multiRec(
            "SELECT TRIM(D.SPEC_CODE) AS SPEC_CODE, D.EXPECTED_RESULT, TRIM(D.QC_TABLE) AS QC_TABLE
               FROM BCS_QC_TABLE_DETAILS D JOIN BCS_QC_TABLES T ON TRIM(T.QC_TABLE) = TRIM(D.QC_TABLE) AND T.STATUS = 'A'
              WHERE TRIM(D.QC_TABLE) IN (" . implode(', ', array_keys($binds)) . ") AND D.STATUS = 'A'
              ORDER BY TRIM(D.QC_TABLE), D.SPEC_CODE",
            $binds
        ) ?: [];
        $found = array_unique(array_column($rows, 'QC_TABLE'));
        $missing = array_diff($tables, $found);
        if ($missing) {
            eppQsiStop("QC table " . implode(', ', $missing) . " isn't Authorized or has no tests.", 400, ['tables' => "Please select Authorized QC tables."]);
        }
        $seq = eppQsiNextSeq($specs);
        $added = 0;
        foreach ($rows as $r) {
            $c = (string)$r['SPEC_CODE'];
            if ($c === '' || isset($have[$c])) {
                continue;
            }
            eppQsiInsert($site, $code, $code, $c, mb_substr((string)($r['EXPECTED_RESULT'] ?? ''), 0, $max), eppQsiSeqText(min($seq, 999)));
            $have[$c] = true;
            $seq++;
            $added++;
        }
        $msg = $added ? "{$added} test(s) added to {$code}." : "{$code} already has every test of the QC table(s).";
    } elseif ($action === 'addSpec') {
        $spec = mb_strtoupper(trim((string)($data['specCode'] ?? '')));
        $exp = trim((string)($data['expected'] ?? ''));
        $errors = [];
        $ok = $spec !== '' && multiRec(
            "SELECT 1 AS OK FROM BCS_QUALITY_SPECS WHERE TRIM(SPEC_CODE) = :p_s AND STATUS = 'A' AND ROWNUM = 1",
            [':p_s' => $spec]
        );
        if (!$ok) {
            $errors['specCode'] = "Please select an Authorized specification.";
        } elseif (isset($have[$spec])) {
            $errors['specCode'] = "{$code} already has {$spec}.";
        }
        if ($exp === '') {
            $errors['expected'] = "Please enter the expected result.";
        } elseif (mb_strlen($exp) > $max) {
            $errors['expected'] = "The expected result can be at most {$max} characters.";
        }
        if ($errors) {
            eppQsiStop(reset($errors), 400, $errors);
        }
        eppQsiInsert($site, $code, $code, $spec, $exp, eppQsiSeqText(min(eppQsiNextSeq($specs), 999)));
        $msg = "{$spec} added to {$code}.";
    } elseif ($action === 'deleteSpec') {
        $spec = mb_strtoupper(trim((string)($data['specCode'] ?? '')));
        if (!isset($have[$spec])) {
            eppQsiStop("{$code} doesn't have {$spec}.", 404);
        }
        $d = [':p_item' => $code, ':p_site' => $site, ':p_spec' => $spec];
        eppTaskExec("DELETE FROM BCS_QC_SPEC_ITEM_DETAILS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site AND TRIM(SPEC_CODE) = :p_spec", $d);
        $msg = "{$spec} removed from {$code}.";
    } else {
        eppQsiStop("Invalid action.");
    }

    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppQsiLoad($site, $item, true) + ['list' => eppQsiList($site)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveQcSpecItem: " . $e->getMessage());
    apiResponse(false, "Unable to save the QC item specifications. Please try again.", null, 500);
}
