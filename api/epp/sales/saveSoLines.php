<?php
/*
 * Sales Order lines of a New order.
 * Request:  POST { so, lineId?, itemCode, quantity, scheme, taxEnv }           add a line / change one (its item stays)
 *           POST { so, update: [{ lineId, quantity, scheme, taxEnv }] }         Update Item: every line at once
 *           POST { so, upload: [{ itemCode, quantity, free, offer }] }          Upload Item (CSV rows, read by the page)
 * Response: the order, as getSalesOrder.php's { so, lines }
 * Errors:   one line: keyed by field; update: keyed "<lineId>"; upload: keyed "<row index>"
 *
 * A line's quantity is chargeable + free; the scheme (one that fits the quantity) splits it (BCS_SO_ITEMS C / F).
 * The same item can't be on the order twice with the same scheme. Upload: quantity + free; the scheme is the only one
 * with that chargeable : free (else it is all chargeable, as before); the tax environment is the one set up for the
 * item (with the 4th column's offer in its description, else not a DIWALI one).
 */

require_once __DIR__ . "/soCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** Is the item + scheme already on the order (another line than $lineId)? */
function eppSoDupLine(string $soNo, string $item, string $scheme, string $lineId = ''): bool
{
    return !empty(multiRec(
        "SELECT 1 AS OK FROM BCS_SO_DETAILS
          WHERE SALE_ORDER = :p_so AND ITEM_CODE = :p_item AND NVL(SCHEME_CODE, '-') = NVL(:p_sch, '-')
            AND (:p_id IS NULL OR ID <> TO_NUMBER(:p_id2)) AND ROWNUM = 1",
        [':p_so' => $soNo, ':p_item' => $item, ':p_sch' => $scheme === '' ? null : $scheme, ':p_id' => $lineId === '' ? null : $lineId, ':p_id2' => $lineId]
    ));
}

/** Inserts a line and its split: the new line's ID. */
function eppSoInsertLine(array $so, string $item, int $qty, string $scheme, string $env, array $split, string $by): string
{
    $soNo = eppSoT($so['SALE_ORDER']);
    $site = eppSoT($so['SITE_CODE']);
    $si = eppSoSiteItem($site, $item);
    $b = [
        ':p_so' => $soNo, ':p_site' => $site, ':p_qty' => (string)$qty, ':p_unit' => $si['unit'],
        ':p_cls' => eppSoTaxClass($site, eppSoT($so['CUST_CODE'])) ?: null, ':p_chap' => $si['taxChap'] ?: null, ':p_env' => $env,
        ':p_item' => $item, ':p_sch' => $scheme === '' ? null : $scheme, ':p_by' => $by, ':o_id' => '',
    ];
    eppTaskExec(
        "INSERT INTO BCS_SO_DETAILS (SALE_ORDER, SITE_CODE, QUANTITY, UNIT, TAX_CLASS, TAX_CHAP, TAX_ENV, STATUS, STATUS_DATE, ITEM_CODE,
                                     SCHEME_CODE, CHG_ON, CHG_BY)
         VALUES (:p_so, :p_site, TO_NUMBER(:p_qty), :p_unit, :p_cls, :p_chap, :p_env, 'O', SYSDATE, :p_item, :p_sch, SYSDATE, :p_by)
         RETURNING TO_CHAR(ID) INTO :o_id",
        $b,
        [':o_id']
    );
    $id = (string)$b[':o_id'];
    eppSoWriteSplit($soNo, $site, $id, $item, $si['unit'], $scheme, $split[0], $split[1]);
    return $id;
}

try {
    eppSoAccess($empCode, true);
    $site = eppPoSite();
    $soNo = mb_strtoupper(trim((string)($data['so'] ?? '')));
    $so = eppSoEditable($soNo, $site);
    $date = (string)$so['ORD_ISO'];
    $by = eppSoBy($empCode);
    $up = fn($a, $k) => mb_strtoupper(eppSoT($a[$k] ?? ''));
    $items = null;
    $itemOk = function (string $item) use (&$items, $so) {
        $items ??= array_column(eppSoItemOptions($so), 'value');
        return in_array($item, $items, true);
    };
    $lineRow = fn($id) => ctype_digit($id) ? (multiRec(
        "SELECT ITEM_CODE, UNIT FROM BCS_SO_DETAILS WHERE ID = TO_NUMBER(:p_id) AND SALE_ORDER = :p_so",
        [':p_id' => $id, ':p_so' => $soNo]
    )[0] ?? null) : null;

    /* ---------- Upload Item */
    if (is_array($data['upload'] ?? null)) {
        $rows = array_values($data['upload']);
        if (!$rows) {
            apiResponse(false, "The file has no rows with a quantity.", null, 400);
        }
        $errors = [];
        $clean = [];
        $seen = [];
        foreach ($rows as $i => $r) {
            $item = $up($r, 'itemCode');
            $qty = eppSoInt($r['quantity'] ?? '');
            $freeRaw = trim((string)($r['free'] ?? ''));
            $free = $freeRaw === '' ? 0 : eppSoInt($freeRaw);
            if ($item === '' || !$itemOk($item)) {
                $errors[(string)$i] = "Item {$item} can't be ordered (not an item of this series and division).";
                continue;
            }
            if ($qty <= 0 || ($freeRaw !== '' && $free <= 0 && $freeRaw !== '0')) {
                $errors[(string)$i] = "{$item}: quantity and free quantity must be whole numbers.";
                continue;
            }
            $scheme = eppSoMatchScheme($site, $item, $date, $qty, $free);
            $offer = trim((string)($r['offer'] ?? ''));
            $envs = eppSoTaxEnvs($so, $item, $offer === '' ? null : $offer);
            if (!$envs) {
                $errors[(string)$i] = "{$item}: no tax environment is set up for this item" . ($offer !== '' ? " with offer {$offer}" : '') . ".";
                continue;
            }
            $key = $item . '|' . $scheme;
            if (isset($seen[$key]) || eppSoDupLine($soNo, $item, $scheme)) {
                $errors[(string)$i] = "{$item}" . ($scheme !== '' ? " with scheme {$scheme}" : '') . " is already on the order.";
                continue;
            }
            $seen[$key] = true;
            $total = $qty + $free;
            $clean[] = [$item, $total, $scheme, $envs[0]['value'], $scheme !== '' ? [$qty, $free] : [$total, 0]];
        }
        if ($errors) {
            apiResponse(false, count($errors) === 1 ? reset($errors) : count($errors) . " rows can't be uploaded.", null, 400, $errors);
        }
        eppSoLock($soNo);
        $noScheme = 0;
        foreach ($clean as [$item, $total, $scheme, $env, $split]) {
            eppSoInsertLine($so, $item, $total, $scheme, $env, $split, $by);
        }
        foreach ($rows as $i => $r) {
            if (eppSoInt($r['free'] ?? '') > 0 && ($clean[$i][2] ?? '') === '') {
                $noScheme++;
            }
        }
        oci_commit($sql___func___con);
        $n = count($clean);
        $msg = ($n === 1 ? "1 item uploaded." : "{$n} items uploaded.")
            . ($noScheme ? " {$noScheme} row(s) with free quantity matched no scheme: added as chargeable." : '');
        apiResponse(true, $msg, eppSoLoad($soNo));
    }

    /* ---------- Update Item (every line) */
    if (is_array($data['update'] ?? null)) {
        $rows = array_values($data['update']);
        $errors = [];
        $clean = [];
        $keys = [];
        foreach ($rows as $r) {
            $id = trim((string)($r['lineId'] ?? ''));
            $det = $lineRow($id);
            if (!$det) {
                $errors[$id] = "This line is no longer on the order. Please reload.";
                continue;
            }
            $item = eppSoT($det['ITEM_CODE']);
            $qty = eppSoInt($r['quantity'] ?? '');
            $scheme = $up($r, 'scheme');
            $env = $up($r, 'taxEnv');
            if ($qty <= 0) {
                $errors[$id] = "{$item}: please enter a whole quantity above 0.";
                continue;
            }
            $split = eppSoSplit($site, $item, $date, $qty, $scheme);
            if (!$split) {
                $errors[$id] = "{$item}: scheme {$scheme} doesn't fit the quantity {$qty}.";
                continue;
            }
            if ($env === '' || !in_array($env, array_column(eppSoTaxEnvs($so, $item), 'value'), true)) {
                $errors[$id] = "{$item}: please select a tax environment set up for this item.";
                continue;
            }
            $key = $item . '|' . $scheme;
            if (isset($keys[$key])) {
                $errors[$id] = "{$item}" . ($scheme !== '' ? " with scheme {$scheme}" : '') . " is on the order twice.";
                continue;
            }
            $keys[$key] = true;
            $clean[] = [$id, $item, eppSoT($det['UNIT']), $qty, $scheme, $env, $split];
        }
        if ($errors) {
            apiResponse(false, reset($errors), null, 400, $errors);
        }
        eppSoLock($soNo);
        foreach ($clean as [$id, $item, $unit, $qty, $scheme, $env, $split]) {
            $b = [':p_qty' => (string)$qty, ':p_env' => $env, ':p_sch' => $scheme === '' ? null : $scheme, ':p_by' => $by, ':p_id' => $id];
            eppTaskExec(
                "UPDATE BCS_SO_DETAILS SET QUANTITY = TO_NUMBER(:p_qty), TAX_ENV = :p_env, SCHEME_CODE = :p_sch, CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE ID = TO_NUMBER(:p_id)",
                $b
            );
            eppSoWriteSplit($soNo, $site, $id, $item, $unit, $scheme, $split[0], $split[1]);
        }
        oci_commit($sql___func___con);
        apiResponse(true, count($clean) === 1 ? "1 item updated." : count($clean) . " items updated.", eppSoLoad($soNo));
    }

    /* ---------- one line */
    $lineId = trim((string)($data['lineId'] ?? ''));
    $det = null;
    if ($lineId !== '') {
        $det = $lineRow($lineId);
        if (!$det) {
            apiResponse(false, "This line is no longer on the order. Please reload.", eppSoLoad($soNo), 404);
        }
    }
    $item = $det ? eppSoT($det['ITEM_CODE']) : $up($data, 'itemCode');
    $qty = eppSoInt($data['quantity'] ?? '');
    $scheme = $up($data, 'scheme');
    $env = $up($data, 'taxEnv');
    $errors = [];
    if (!$det && ($item === '' || !$itemOk($item))) {
        $errors['itemCode'] = $item === '' ? "Please select the item." : "This item can't be ordered on this order.";
    }
    if ($qty <= 0) {
        $errors['quantity'] = "Please enter a whole quantity above 0.";
    }
    $split = null;
    if (!$errors) {
        $split = eppSoSplit($site, $item, $date, $qty, $scheme);
        if (!$split) {
            $errors['scheme'] = "This scheme doesn't fit the quantity. Please select another.";
        }
        if ($env === '' || !in_array($env, array_column(eppSoTaxEnvs($so, $item), 'value'), true)) {
            $errors['taxEnv'] = "Please select the tax environment.";
        }
    }
    if (!$errors && eppSoDupLine($soNo, $item, $scheme, $lineId)) {
        $errors['scheme'] = $scheme !== '' ? "This scheme is already on the order for this item." : "This item is already on the order without a scheme.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    eppSoLock($soNo);
    if ($det) {
        $b = [':p_qty' => (string)$qty, ':p_env' => $env, ':p_sch' => $scheme === '' ? null : $scheme, ':p_by' => $by, ':p_id' => $lineId];
        eppTaskExec(
            "UPDATE BCS_SO_DETAILS SET QUANTITY = TO_NUMBER(:p_qty), TAX_ENV = :p_env, SCHEME_CODE = :p_sch, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
        eppSoWriteSplit($soNo, $site, $lineId, $item, eppSoT($det['UNIT']), $scheme, $split[0], $split[1]);
        $msg = "Item {$item} updated.";
    } else {
        eppSoInsertLine($so, $item, $qty, $scheme, $env, $split, $by);
        $msg = "Item {$item} added.";
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppSoLoad($soNo));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveSoLines: " . $e->getMessage());
    apiResponse(false, "Unable to save the items. Please try again.", null, 500);
}
