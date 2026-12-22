<?php
/*
 * Voucher > Expense Voucher (old exp_voucher_sv.php saveColumnDet, see expenseCommon.php): adds or
 * changes a detail row: a value for each of the kind's columns (BCS_EXP_SETUP_COL), kept in
 * BCS_EXP_TRAN_COL (one row per column, upper case as before). Numbers: at most the column's
 * length in characters; dates: kept as DD-MM-YYYY.
 * Request:  POST { tranId (the voucher's ID), line ("" = new), values: { <column ID>: text } }
 * Response: the page (getExpense.php ?id=). Field errors are keyed "col_<column ID>".
 */

require_once __DIR__ . "/expenseCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppExAccess($empCode, true);
    $ctx = eppVchContext();
    $ex = eppExMustEdit(eppExRow(trim((string)($data['tranId'] ?? '')), $ctx['site']), $ctx);
    $cols = eppExColumns($ex['SETUP_ID']);
    if (!$cols) {
        apiResponse(false, "No detail columns are set up for this expense description.", null, 400);
    }
    $line = trim((string)($data['line'] ?? ''));
    if ($line !== '') {
        $found = preg_match('/^\d{1,9}$/', $line) && (int)(multiRec(
            "SELECT COUNT(*) AS N FROM BCS_EXP_TRAN_COL WHERE EXP_TRAN_ID = TO_NUMBER(:p_id) AND LINE_NO = TO_NUMBER(:p_line)",
            [':p_id' => $ex['ID'], ':p_line' => $line]
        )[0]['N'] ?? 0) > 0;
        if (!$found) {
            apiResponse(false, "This row isn't there any more. Please reload the page.", null, 404);
        }
    }

    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $errors = [];
    $values = [];
    foreach ($cols as $c) {
        $field = "col_{$c['id']}";
        $text = trim((string)($in[$c['id']] ?? ''));
        if ($text === '') {
            if ($c['required']) {
                $errors[$field] = "Please enter the " . strtolower($c['label']) . ".";
            }
            continue;
        }
        if ($c['type'] === 'number') {
            $plain = str_replace(',', '', $text);
            if (!preg_match('/^-?(\d+(\.\d*)?|\.\d+)$/', $plain)) {
                $errors[$field] = "Please enter the " . strtolower($c['label']) . " as a number.";
            } elseif (strlen($plain) > $c['len']) {
                $errors[$field] = ucfirst(strtolower($c['label'])) . " can have at most {$c['len']} characters.";
            }
            $text = $plain;
        } elseif ($c['type'] === 'date') {
            $d = eppTsDate($text);
            if ($d === false || $d === '') {
                $errors[$field] = "Please enter a valid " . strtolower($c['label']) . ".";
            } else {
                $text = date('d-m-Y', strtotime($d));
            }
        } else {
            $text = mb_strtoupper($text);
            if (mb_strlen($text) > $c['len']) {
                $errors[$field] = ucfirst(strtolower($c['label'])) . " can have at most {$c['len']} characters.";
            }
        }
        $values[] = ['seq' => $c['seq'], 'label' => mb_substr($c['label'], 0, 20), 'text' => $text];
    }
    if (!$values && !$errors) {
        $errors["col_{$cols[0]['id']}"] = "Please enter the row's values.";
    }
    eppTsErrors($errors);

    eppExLock($ex);
    if ($line === '') {
        $line = (string)((int)(multiRec(
            "SELECT NVL(MAX(LINE_NO), 0) AS N FROM BCS_EXP_TRAN_COL WHERE EXP_TRAN_ID = TO_NUMBER(:p_id)",
            [':p_id' => $ex['ID']]
        )[0]['N'] ?? 0) + 1);
    } else {
        $db = [':p_id' => $ex['ID'], ':p_line' => $line];
        eppTaskExec("DELETE FROM BCS_EXP_TRAN_COL WHERE EXP_TRAN_ID = TO_NUMBER(:p_id) AND LINE_NO = TO_NUMBER(:p_line)", $db);
    }
    $by = eppAcBy($empCode);
    foreach ($values as $v) {
        $b = [':p_id' => $ex['ID'], ':p_line' => $line, ':p_seq' => (string)$v['seq'], ':p_lbl' => $v['label'], ':p_text' => $v['text'], ':p_by' => $by];
        eppTaskExec(
            "INSERT INTO BCS_EXP_TRAN_COL (EXP_TRAN_ID, LINE_NO, COL_SEQ, COL_LBL, DESCR, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_id), TO_NUMBER(:p_line), TO_NUMBER(:p_seq), :p_lbl, :p_text, SYSDATE, :p_by)",
            $b
        );
    }
    eppTsCommit();

    apiResponse(true, ($data['line'] ?? '') !== '' ? "Row changed." : "Row added.", eppExPage($ctx, 'edit', $ex['ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveExpenseRow", "Unable to save the row.");
}
