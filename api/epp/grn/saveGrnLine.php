<?php
/*
 * GRN correction: saves a line's quantity, rate and tax environment at once (old
 * po_receipt_sv.php?reCalTax): the line's tax is worked out again (utility_proc.get_tax), the
 * line and the GRN totals are updated. The GL is posted again only by "Process Transaction".
 * Request:  POST { tranId, lineId, QUANTITY, RATE, TAX_ENV }
 * Response: the GRN reloaded; field errors as errors: { QUANTITY | RATE | TAX_ENV: message }.
 */

require_once __DIR__ . "/grnCorrectionCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $tranId = eppItemText($data['tranId'] ?? '');
    $lineId = trim((string)($data['lineId'] ?? ''));
    $grn = $tranId === '' ? null : eppGrnGet($tranId);
    if (!$grn) {
        apiResponse(false, "This GRN can't be corrected any more. Please reload.", null, 404);
    }
    $line = null;
    foreach ($grn['lines'] as $l) {
        if ($l['id'] === $lineId) {
            $line = $l;
        }
    }
    if (!$line) {
        apiResponse(false, "This line is no longer on the GRN. Please reload.", null, 404);
    }

    $qty = trim((string)($data['QUANTITY'] ?? ''));
    $rate = trim((string)($data['RATE'] ?? ''));
    $env = eppItemText($data['TAX_ENV'] ?? '');
    $sizes = ['QUANTITY' => [14, 3], 'RATE' => [15, 4]];

    $errors = [];
    if ($qty === '') {
        $errors['QUANTITY'] = "Please enter the quantity.";
    } elseif (($e = eppItemNumError($qty, $sizes['QUANTITY'], 'quantity')) !== '') {
        $errors['QUANTITY'] = $e;
    } elseif ((float)$qty <= 0) {
        $errors['QUANTITY'] = "Quantity must be more than 0.";
    }
    if ($rate === '') {
        $errors['RATE'] = "Please enter the rate.";
    } elseif (($e = eppItemNumError($rate, $sizes['RATE'], 'rate')) !== '') {
        $errors['RATE'] = $e;
    }
    if ($env === '') {
        $errors['TAX_ENV'] = "Please select the tax environment.";
    } elseif ($env !== $line['taxEnv'] && !in_array($env, array_column(eppGrnTaxEnvs(), 'value'), true)) {
        $errors['TAX_ENV'] = "Please select a valid tax environment.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    eppGrnLock($tranId);
    $det = multiRec(
        "SELECT D.ITEM_CODE, D.TAX_CHAP, D.TAX_CLASS, TO_CHAR(R.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_ISO
           FROM BCS_PO_RECEIPT_DETAILS D JOIN BCS_PO_RECEIPT R ON R.TRAN_ID = D.TRAN_ID
          WHERE D.ID = TO_NUMBER(:p_line) AND D.TRAN_ID = :p_id",
        [':p_line' => $lineId, ':p_id' => $tranId]
    )[0] ?? null;
    if (!$det) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This line is no longer on the GRN. Please reload.", null, 404);
    }

    $num = fn($b) => eppItemNumSql($b);
    $res = eppGrnPlsql(
        "DECLARE vtax NUMBER; vamt NUMBER; vedit VARCHAR2(10); vret NUMBER;
         BEGIN
           utility_proc.get_tax(:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, 'P-RCP', :p_chap, :p_class, :p_env,
                                {$num(':p_qty')}, {$num(':p_rate')}, {$num(':p_rate')}, :p_user, :p_line,
                                vtax, vamt, vedit, vret);
           :o_ret := TO_CHAR(vret);
           :o_tax := TO_CHAR(NVL(vtax, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''');
         END;",
        [
            ':p_id' => $tranId, ':p_date' => $det['TRAN_ISO'], ':p_item' => $det['ITEM_CODE'],
            ':p_chap' => $det['TAX_CHAP'], ':p_class' => $det['TAX_CLASS'], ':p_env' => $env,
            ':p_qty' => $qty, ':p_rate' => $rate, ':p_user' => eppItemBy($empCode, 'BCS_ITEM', 'CHG_USER'),
            ':p_line' => $lineId,
        ],
        [':o_ret', ':o_tax']
    );
    if ((string)$res[':o_ret'] === '-1') {
        oci_rollback($sql___func___con);
        apiResponse(false, "Unable to work out the tax for this line with tax environment {$env}.", null, 400, ['TAX_ENV' => "Unable to work out the tax with this tax environment."]);
    }

    $ub = [':p_env' => $env, ':p_qty' => $qty, ':p_rate' => $rate, ':p_tax' => (string)$res[':o_tax'], ':p_line' => $lineId, ':p_id' => $tranId];
    eppItemExec(
        "UPDATE BCS_PO_RECEIPT_DETAILS
            SET TAX_ENV = :p_env, QUANTITY = {$num(':p_qty')}, RATE = {$num(':p_rate')},
                AMOUNT = {$num(':p_qty')} * {$num(':p_rate')},
                TAX_AMT = {$num(':p_tax')},
                NET_AMT = {$num(':p_qty')} * {$num(':p_rate')} + {$num(':p_tax')}
          WHERE ID = TO_NUMBER(:p_line) AND TRAN_ID = :p_id",
        $ub
    );
    eppGrnUpdateTotals($tranId);
    oci_commit($sql___func___con);

    apiResponse(true, "Line saved. Process the transaction to post the GL again.", eppGrnGet($tranId));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveGrnLine: " . $e->getMessage());
    apiResponse(false, "Unable to save the line. Please try again.", null, 500);
}
