<?php
/*
 * Purchase Order lines of a New order.
 * Request:  POST { po, lines: [{ itemCode, quantity, rate, taxEnv, reqDate }] }     add items (Add Item)
 *           POST { po, lineId, taxChap, taxClass, taxEnv, quantity, rate, reqDate }  change one line
 * Response: the order, as getPurchaseOrder.php's { po, lines, terms }
 * Errors:   add: keyed "<row index>"; change: keyed by field
 *
 * Tax by utility_proc.get_tax('P-ORD') for each line (also writes BCS_TAX_TRAN); a new line gets the
 * item's unit and approved location at the site, its tax chapter and the supplier's tax class, and the
 * site item's printed specifications. The order's totals follow its lines.
 */

require_once __DIR__ . "/poCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** Checks one line's values: [values, error message or '']. */
function eppPoCheckLine(array $in, array $po): array
{
    $v = [
        'quantity' => eppPoNum($in['quantity'] ?? '', 3, true),
        'rate'     => eppPoNum($in['rate'] ?? '', 4),
        'taxEnv'   => mb_strtoupper(eppPoText($in['taxEnv'] ?? '')),
        'reqDate'  => eppPoDate($in['reqDate'] ?? ''),
    ];
    if ($v['quantity'] === '') {
        return [$v, ['quantity', "Please enter a quantity above 0 (up to 3 decimals)."]];
    }
    if ($v['rate'] === '') {
        return [$v, ['rate', "Please enter the rate (up to 4 decimals)."]];
    }
    if (trim((string)($in['reqDate'] ?? '')) !== '' && $v['reqDate'] === '') {
        return [$v, ['reqDate', "Please enter a valid expected date."]];
    }
    if ($v['reqDate'] !== '' && $v['reqDate'] < (string)$po['ORD_ISO']) {
        return [$v, ['reqDate', "The expected date can't be before the order date."]];
    }
    if ($v['taxEnv'] !== '' && !in_array($v['taxEnv'], array_column(eppPoTaxEnvs(), 'value'), true)) {
        return [$v, ['taxEnv', "Please select an active tax environment."]];
    }
    return [$v, null];
}

try {
    eppPoAccess($empCode, true);
    $site = eppPoSite();
    $poNo = mb_strtoupper(trim((string)($data['po'] ?? '')));
    $po = eppPoEditable($poNo, $site);
    $num = fn($b) => eppItemNumSql($b);
    $lineId = trim((string)($data['lineId'] ?? ''));

    if ($lineId !== '') {
        // ---- change one line
        $det = ctype_digit($lineId) ? (multiRec(
            "SELECT ITEM_CODE FROM BCS_PO_DETAILS WHERE ID = TO_NUMBER(:p_id) AND PURC_ORDER = :p_po",
            [':p_id' => $lineId, ':p_po' => $poNo]
        )[0] ?? null) : null;
        if (!$det) {
            apiResponse(false, "This line is no longer on the order. Please reload.", null, 404);
        }
        [$v, $err] = eppPoCheckLine($data, $po);
        $chap = mb_strtoupper(eppPoText($data['taxChap'] ?? ''));
        $class = mb_strtoupper(eppPoText($data['taxClass'] ?? ''));
        if (!$err && $chap !== '' && !in_array($chap, array_column(eppPoTaxChaps(), 'value'), true)) {
            $err = ['taxChap', "Please select an active tax chapter."];
        }
        if (!$err && $class !== '' && !in_array($class, array_column(eppPoTaxClasses(), 'value'), true)) {
            $err = ['taxClass', "Please select an active tax class."];
        }
        if ($err) {
            apiResponse(false, $err[1], null, 400, [$err[0] => $err[1]]);
        }
        $item = trim((string)$det['ITEM_CODE']);
        eppPoLock($poNo);
        $b = [
            ':p_qty' => $v['quantity'], ':p_rate' => $v['rate'], ':p_req' => $v['reqDate'] === '' ? null : $v['reqDate'],
            ':p_chap' => $chap === '' ? null : $chap, ':p_class' => $class === '' ? null : $class,
            ':p_env' => $v['taxEnv'] === '' ? null : $v['taxEnv'], ':p_id' => $lineId,
        ];
        eppTaskExec(
            "UPDATE BCS_PO_DETAILS
                SET QUANTITY = {$num(':p_qty')}, RATE = {$num(':p_rate')}, RATE_STDUOM = {$num(':p_rate')}, STD_RATE = {$num(':p_rate')},
                    REQ_DATE = TO_DATE(:p_req, 'YYYY-MM-DD'), TAX_CHAP = :p_chap, TAX_CLASS = :p_class, TAX_ENV = :p_env,
                    STATUS_DATE = SYSDATE
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
        $tb = [':p_po' => $poNo, ':p_item' => $item];
        eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_po AND ITEM_CODE = :p_item", $tb);
        $tax = eppPoTax($po, $item, $chap, $class, $v['taxEnv'], $v['quantity'], $v['rate'], $lineId, $empCode);
        if (!$tax) {
            oci_rollback($sql___func___con);
            apiResponse(false, "Unable to work out the tax for {$item} with these tax details.", null, 400, ['taxEnv' => "Unable to work out the tax with this tax environment."]);
        }
        $ub = [':p_tax' => $tax['tax'], ':p_tot' => $tax['total'], ':p_id' => $lineId];
        eppTaskExec("UPDATE BCS_PO_DETAILS SET TAX_AMT = {$num(':p_tax')}, TOT_AMT = {$num(':p_tot')} WHERE ID = TO_NUMBER(:p_id)", $ub);
        eppPoUpdateTotals($poNo);
        oci_commit($sql___func___con);
        apiResponse(true, "Item {$item} updated.", eppPoLoad($poNo));
    }

    // ---- add items
    $rows = is_array($data['lines'] ?? null) ? array_values($data['lines']) : [];
    if (!$rows) {
        apiResponse(false, "Please select the items to add.", null, 400);
    }
    $allowed = array_column(eppPoItemOptions($po), 'value');
    $errors = [];
    $seen = [];
    $clean = [];
    foreach ($rows as $i => $r) {
        $item = mb_strtoupper(trim((string)($r['itemCode'] ?? '')));
        if ($item === '') {
            $errors[(string)$i] = "Please select the item.";
            continue;
        }
        if (!in_array($item, $allowed, true)) {
            $errors[(string)$i] = "Item {$item} can't be added (already on the order, or not an item of this series).";
            continue;
        }
        if (isset($seen[$item])) {
            $errors[(string)$i] = "Item {$item} is given twice.";
            continue;
        }
        $seen[$item] = true;
        [$v, $err] = eppPoCheckLine($r, $po);
        if ($err) {
            $errors[(string)$i] = "{$item}: {$err[1]}";
            continue;
        }
        $clean[] = [$item, $v];
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    eppPoLock($poNo);
    foreach ($clean as [$item, $v]) {
        $d = eppPoItemDefaults($po, $item);
        $b = [
            ':p_po' => $poNo, ':p_site' => $site, ':p_item' => $item, ':p_qty' => $v['quantity'], ':p_unit' => $d['unit'],
            ':p_rate' => $v['rate'], ':p_req' => $v['reqDate'] === '' ? null : $v['reqDate'],
            ':p_chap' => $d['taxChap'] === '' ? null : $d['taxChap'], ':p_class' => $d['taxClass'] === '' ? null : $d['taxClass'],
            ':p_env' => $v['taxEnv'] === '' ? null : $v['taxEnv'], ':o_id' => '',
        ];
        eppTaskExec(
            "INSERT INTO BCS_PO_DETAILS (PURC_ORDER, SITE_CODE, ITEM_CODE, QUANTITY, UNIT, RATE, TAX_AMT, TOT_AMT, LOC_CODE, REQ_DATE,
                                         DLV_QTY, STATUS, STATUS_DATE, TAX_CLASS, TAX_CHAP, TAX_ENV, UNIT_RATE, UNIT_STD, RATE_STDUOM,
                                         RATE_CLG, STD_RATE)
             VALUES (:p_po, :p_site, :p_item, {$num(':p_qty')}, :p_unit, {$num(':p_rate')}, 0, 0,
                     (SELECT MAX(L.LOC_CODE_APRV) FROM BCS_SITE_ITEMS L WHERE L.ITEM_CODE = :p_item AND L.SITE_CODE = :p_site),
                     TO_DATE(:p_req, 'YYYY-MM-DD'), 0, 'O', SYSDATE, :p_class, :p_chap, :p_env, :p_unit, :p_unit, {$num(':p_rate')},
                     NULL, {$num(':p_rate')})
             RETURNING TO_CHAR(ID) INTO :o_id",
            $b,
            [':o_id']
        );
        $newId = (string)$b[':o_id'];
        $tax = eppPoTax($po, $item, $d['taxChap'], $d['taxClass'], $v['taxEnv'], $v['quantity'], $v['rate'], $newId, $empCode);
        if (!$tax) {
            oci_rollback($sql___func___con);
            $i = array_search($item, array_column($rows, 'itemCode'), true);
            $msg = "Unable to work out the tax for {$item} with tax environment " . ($v['taxEnv'] ?: '(none)') . ".";
            apiResponse(false, $msg, null, 400, [(string)($i === false ? 0 : $i) => $msg]);
        }
        $ub = [':p_tax' => $tax['tax'], ':p_tot' => $tax['total'], ':p_id' => $newId];
        eppTaskExec("UPDATE BCS_PO_DETAILS SET TAX_AMT = {$num(':p_tax')}, TOT_AMT = {$num(':p_tot')} WHERE ID = TO_NUMBER(:p_id)", $ub);
        eppPoAddDefaultSpecs($poNo, $item, $newId, $site);
    }
    eppPoUpdateTotals($poNo);
    oci_commit($sql___func___con);

    $n = count($clean);
    apiResponse(true, $n === 1 ? "Item added." : "{$n} items added.", eppPoLoad($poNo));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("savePoLines: " . $e->getMessage());
    apiResponse(false, "Unable to save the items. Please try again.", null, 500);
}
