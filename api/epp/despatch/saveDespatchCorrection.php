<?php
/*
 * Despatch correction: saves the changed rates and posts the invoice again (old
 * despatch_correction_sv.php?saveData), all in one transaction:
 *  1. each changed line: scheme discount and tax worked out again (get_tax_inv_ins), the line's
 *     Rate, Clg Rate, Tax and Scheme Disc saved;
 *  2. the invoice's GL posting reversed (gentran_reverse) and its S-INV GL trace removed;
 *  3. invoice lines (each with its own net amount), despatch value and invoice totals updated
 *     from all lines (net amount rounded when acct_rnd is set, as before);
 *  4. posted again (getInv_Param_Val, gentran) - if that fails, nothing is saved;
 *  5. the receivable and, for inter-branch collections, the R-IBCA amounts updated, as before.
 * Request:  POST { despId, lines: [{ id, RATE, RATE_CLG }] }  (only the changed lines)
 * Response: the despatch reloaded; field errors as errors: { "lineId.RATE": message, ... }.
 */

require_once __DIR__ . "/despatchCorrectionCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** Runs one statement; returns the rows changed. */
function eppDspExec(string $sql, array $binds): int
{
    return eppItemExec($sql, $binds);
}

try {
    [$site, , , $year] = eppDspContext();
    $despId = eppItemText($data['despId'] ?? '');
    $desp = $despId === '' ? null : eppDspGet($despId, true);
    if (!$desp) {
        apiResponse(false, "This despatch can't be corrected any more. Please reload.", null, 404);
    }
    $byId = array_column($desp['lines'], null, 'id');

    // Changed lines, checked.
    $changes = [];
    $errors = [];
    foreach ((is_array($data['lines'] ?? null) ? $data['lines'] : []) as $in) {
        $id = trim((string)($in['id'] ?? ''));
        if (!isset($byId[$id])) {
            apiResponse(false, "A line is no longer on the despatch. Please reload.", null, 409);
        }
        $rate = trim((string)($in['RATE'] ?? ''));
        $rateClg = trim((string)($in['RATE_CLG'] ?? ''));
        if (($e = eppDspRateError($rate, 'rate')) !== '') {
            $errors["{$id}.RATE"] = $e;
        }
        if (($e = eppDspRateError($rateClg, 'clg rate')) !== '') {
            $errors["{$id}.RATE_CLG"] = $e;
        }
        $changes[$id] = [$rate, $rateClg];
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    if (!$changes) {
        apiResponse(false, "Please tick a line and change its rate first.", null, 400);
    }

    $so = multiRec(
        "SELECT ITEM_SER, ORDER_TYPE, CUST_CODE FROM BCS_SALES_ORDER WHERE SALE_ORDER = :p_so",
        [':p_so' => $desp['sordNo']]
    )[0] ?? null;
    $prd = trim((string)(multiRec(
        "SELECT CODE FROM BCS_PERIOD WHERE TO_DATE(:p_d, 'YYYY-MM-DD') BETWEEN FR_DATE AND TO_DATE AND ACCT_PRD = :p_y AND ROWNUM = 1",
        [':p_d' => $desp['dateIso'], ':p_y' => $year]
    )[0]['CODE'] ?? ''));
    [$fin, $curr] = eppDspFinEntity($site);
    if (!$so) {
        apiResponse(false, "The sale order {$desp['sordNo']} of this despatch wasn't found.", null, 400);
    }
    if ($prd === '') {
        apiResponse(false, "No accounting period of year {$year} covers the despatch date.", null, 400);
    }

    oci_rollback($sql___func___con);
    $num = fn($b) => eppItemNumSql($b);
    $fmt = fn($v) => number_format((float)$v, 2, '.', '');
    $user = mb_substr(mb_strtoupper($empCode), 0, 10);

    // Lock the despatch (two users correcting it at once wait for each other).
    eppDspExec("UPDATE BCS_SO_DESPATCH SET DESP_ID = DESP_ID WHERE DESP_ID = :p_id", [':p_id' => $despId]);

    // 1. Changed lines.
    foreach ($changes as $id => [$rate, $rateClg]) {
        try {
            $out = eppDspWorkOut($byId[$id], $despId, $desp['dateIso'], $fin, $rate, $rateClg, $empCode);
        } catch (RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'TAX:')) {
                oci_rollback($sql___func___con);
                apiResponse(false, "Unable to work out the tax of line {$byId[$id]['itemCode']}. Nothing was saved.", null, 400, ["{$id}.RATE" => "Unable to work out the tax."]);
            }
            throw $e;
        }
        $n = eppDspExec(
            "UPDATE BCS_DESPATCH_DETAILS
                SET RATE_STDUOM = {$num(':p_rate')}, RATE_CLG = {$num(':p_clg')},
                    TAX_AMT = {$num(':p_tax')}, SCHEME_DISC = {$num(':p_disc')}
              WHERE ID = TO_NUMBER(:p_line) AND DESP_ID = :p_id",
            [':p_rate' => $rate, ':p_clg' => $rateClg, ':p_tax' => $fmt($out['taxAmt']), ':p_disc' => $fmt($out['schemeDisc']),
             ':p_line' => $id, ':p_id' => $despId]
        );
        if ($n !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "A line was changed meanwhile. Nothing was saved; please reload.", null, 409);
        }
    }

    // 2. Reverse the invoice's GL posting.
    eppDspPlsql(
        "BEGIN bcs_gentran.gentran_reverse(:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), 'S-INV'); END;",
        [':p_id' => $despId, ':p_date' => $desp['dateIso']]
    );
    eppDspExec("DELETE FROM BCS_GL_TRACE WHERE REF_ID = :p_id AND REF_SER = 'S-INV'", [':p_id' => $despId]);

    // 3. Invoice lines, despatch value and invoice totals from all lines.
    $net = 0.0;
    $tax = 0.0;
    foreach (multiRec(
        "SELECT ID, QUANTITY, NVL(RATE_STDUOM, 0) AS RATE, NVL(RATE_CLG, 0) AS RATE_CLG, NVL(SCHEME_DISC, 0) AS DISC, NVL(TAX_AMT, 0) AS TAX
           FROM BCS_DESPATCH_DETAILS WHERE DESP_ID = :p_id",
        [':p_id' => $despId]
    ) ?: [] as $d) {
        $lineNet = round((float)$d['QUANTITY'] * (float)$d['RATE'] - (float)$d['DISC'] + (float)$d['TAX'], 2);
        $net += $lineNet;
        $tax += (float)$d['TAX'];
        eppDspExec(
            "UPDATE BCS_SO_INVOICE_DETAILS
                SET RATE = {$num(':p_rate')}, RATE_STDUOM = {$num(':p_rate')}, RATE_CLG = {$num(':p_clg')},
                    TAX_AMT = {$num(':p_tax')}, NET_AMT = {$num(':p_net')}
              WHERE LINE_NO = TO_NUMBER(:p_line) AND INVOICE_ID = :p_id",
            [':p_rate' => eppDspNum($d['RATE']) ?: '0', ':p_clg' => eppDspNum($d['RATE_CLG']) ?: '0',
             ':p_tax' => eppDspNum($d['TAX']) ?: '0', ':p_net' => $fmt($lineNet), ':p_line' => (string)$d['ID'], ':p_id' => $despId]
        );
    }
    $net = round($net, 2);
    $tax = round($tax, 2);
    $rnd = eppDspRounding() ? round(round($net) - $net, 2) : 0.0;
    $netRcp = round($net + $rnd, 2);
    $invAmt = round($net - $tax, 2);

    eppDspExec(
        "UPDATE BCS_SO_DESPATCH SET TOT_VALUE = {$num(':p_net')} WHERE DESP_ID = :p_id",
        [':p_net' => $fmt($net), ':p_id' => $despId]
    );
    eppDspExec(
        "UPDATE BCS_SO_INVOICE
            SET INV_AMT = {$num(':p_inv')}, TAX_AMT = {$num(':p_tax')}, NET_AMT = {$num(':p_netr')}, ROUND_ADJ = {$num(':p_rnd')}
          WHERE INVOICE_ID = :p_id",
        [':p_inv' => $fmt($invAmt), ':p_tax' => $fmt($tax), ':p_netr' => $fmt($netRcp), ':p_rnd' => $fmt($rnd), ':p_id' => $despId]
    );

    // 4. Post again. As the old page: p1 = net (rounded), p2 = invoice amount, p6..p18 from
    //    getInv_Param_Val, p19 / p20 = rounding down / up.
    $amounts = implode(', ', array_map(fn($i) => "v{$i}", range(6, 20)));
    $declare = implode(' ', array_map(fn($i) => "v{$i} NUMBER;", range(6, 20)));
    $passed = implode(', ', array_map(fn($i) => "ROUND(NVL(v{$i}, 0), 2)", range(6, 18)));
    $res = eppDspPlsql(
        "DECLARE {$declare} vparam NUMBER; vgen NUMBER;
         BEGIN
           bcs_gentran.getInv_Param_Val('S-INV', :p_id, :p_site, :p_ser, :p_type, {$amounts}, vparam);
           :o_param := TO_CHAR(vparam);
           IF vparam = -1 THEN
             RETURN;
           END IF;
           bcs_gentran.gentran('S-INV', :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_ser, :p_year, :p_prd,
                               :p_cust, NULL, :p_curr, :p_type, NULL, :p_user,
                               {$num(':p_p1')}, {$num(':p_p2')}, NULL, NULL, NULL,
                               {$passed}, {$num(':p_p19')}, {$num(':p_p20')}, vgen);
           :o_gen := TO_CHAR(vgen);
         END;",
        [
            ':p_id' => $despId, ':p_site' => $site, ':p_ser' => trim((string)$so['ITEM_SER']), ':p_type' => trim((string)$so['ORDER_TYPE']),
            ':p_date' => $desp['dateIso'], ':p_year' => $year, ':p_prd' => $prd, ':p_cust' => trim((string)$so['CUST_CODE']),
            ':p_curr' => $curr, ':p_user' => $user, ':p_p1' => $fmt($netRcp), ':p_p2' => $fmt($invAmt),
            ':p_p19' => $fmt($rnd < 0 ? abs($rnd) : 0), ':p_p20' => $fmt($rnd > 0 ? $rnd : 0),
        ],
        [':o_param', ':o_gen']
    );
    if ((string)$res[':o_param'] === '-1') {
        oci_rollback($sql___func___con);
        apiResponse(false, "Unable to read the GL posting values for this invoice. Nothing was saved.", null, 400);
    }
    if ((string)$res[':o_gen'] !== '1') {
        oci_rollback($sql___func___con);
        apiResponse(false, "GL posting failed: debit and credit don't tally, or the period doesn't match the year. Nothing was saved.", null, 400);
    }

    // 5. Receivable, and the inter-branch collection when the invoice was collected elsewhere.
    $rb = [':p_amt' => $fmt($netRcp), ':p_id' => $despId, ':p_site' => $site];
    eppDspExec(
        "UPDATE BCS_RECEIVABLES SET TOT_AMT = {$num(':p_amt')} WHERE REF_NO = :p_id AND SITE_CODE = :p_site AND TRAN_SER = 'S-INV'",
        $rb
    );
    $open = (int)(multiRec(
        "SELECT COUNT(1) AS CNT FROM BCS_RECEIVABLES WHERE REF_NO = :p_id AND NVL(ADJ_AMT, 0) = 0",
        [':p_id' => $despId]
    )[0]['CNT'] ?? 0);
    if ($open > 0) {
        $ib = [':p_amt' => $fmt($netRcp), ':p_id' => $despId];
        eppDspExec("UPDATE BCS_RECEIVABLES SET TOT_AMT = {$num(':p_amt')} WHERE REF_NO = :p_id AND TRAN_SER = 'R-IBCA'", $ib);
        $ibca = multiRec(
            "SELECT TRAN_ID FROM BCS_RCP_IBCA_DET WHERE REF_NO = :p_id AND REF_SER = 'S-INV' AND ROWNUM = 1",
            [':p_id' => $despId]
        );
        if (!empty($ibca)) {
            eppDspExec(
                "UPDATE BCS_RECEIVABLES SET ADJ_AMT = {$num(':p_amt')} WHERE REF_NO = :p_id AND TRAN_SER = 'S-INV' AND SITE_CODE = :p_site",
                $rb
            );
            eppDspExec(
                "UPDATE BCS_RECEIVABLES_ADJ SET TOT_AMT = {$num(':p_amt')}, ADJ_AMT = {$num(':p_amt')}
                  WHERE REF_NO IN (SELECT TRAN_ID FROM BCS_RECEIVABLES WHERE REF_NO = :p_id AND SITE_CODE = :p_site AND TRAN_SER = 'S-INV')",
                $rb
            );
            eppDspExec(
                "UPDATE BCS_RCP_IBCA SET AMOUNT = {$num(':p_amt')}, AMOUNT_BC = {$num(':p_amt')}
                  WHERE TRAN_ID IN (SELECT TRAN_ID FROM BCS_RCP_IBCA_DET WHERE REF_NO = :p_id AND REF_SER = 'S-INV')",
                $ib
            );
            eppDspExec("UPDATE BCS_RCP_IBCA_DET SET TOT_AMT = {$num(':p_amt')} WHERE REF_NO = :p_id AND REF_SER = 'S-INV'", $ib);
            eppDspExec(
                "UPDATE BCS_GL_TRACE SET CR_AMT = {$num(':p_amt')}
                  WHERE REF_ID IN (SELECT TRAN_ID FROM BCS_RCP_IBCA_DET WHERE REF_NO = :p_id AND REF_SER = 'S-INV')
                    AND REF_SER = 'R-IBCA' AND CR_AMT > 0",
                $ib
            );
            eppDspExec(
                "UPDATE BCS_GL_TRACE SET DR_AMT = {$num(':p_amt')}
                  WHERE REF_ID IN (SELECT TRAN_ID FROM BCS_RCP_IBCA_DET WHERE REF_NO = :p_id AND REF_SER = 'S-INV')
                    AND REF_SER = 'R-IBCA' AND DR_AMT > 0",
                $ib
            );
        }
    }

    oci_commit($sql___func___con);

    $after = eppDspGet($despId);
    apiResponse(true, "Saved: invoice posted again (net " . $fmt($netRcp) . ").", $after ?: ['despId' => $despId, 'closed' => true]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveDespatchCorrection: " . $e->getMessage());
    apiResponse(false, "Unable to save. Nothing was changed.", null, 500);
}
