<?php
/*
 * Claims actions, from an open claim task of the user (at the claim's step):
 *   POST { action: "saveLine", task, det, site, invoice, lot, mfg, exp, mrp, rate, qty, scheme, taxEnv }   N / T / Y
 *   POST { action: "calc", task, det, ...the same }    the amounts the item would get (nothing saved)    N / T / Y
 *   POST { action: "addItem", task, item, lot, invoice, mfg, qty, mrp }                                     T
 *   POST { action: "mark", task, ids: [...], status: "D" | "X" }   Remove Item / Expired Item               T
 *   POST { action: "delete", task, ids: [...] }                    Delete Item (S)                          Y
 *   POST { action: "receipt", task, receivedOn, lrNo, lrDate, articles, transporter }                       T
 *   POST { action: "settle", task, full: true|false }              Full Settlement                          Y
 * Claims - Expired (menu): { action: "saveLine" | "calc", expired: 1, id: <claim>, det, ... } for an Expired item of a closed
 * claim (stays Expired; the claim total isn't changed; tax on today) -> { claim, lines (Expired only), totals, expAmt }
 * Response: { claim, lines, totals } (calc: { schemeDisc, taxAmt, net, error, expiry, months })
 */

require_once __DIR__ . "/claimCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $action = (string)($data['action'] ?? '');
    if (!empty($data['expired'])) {
        if (!in_array($action, ['saveLine', 'calc'], true)) {
            apiResponse(false, "Unknown action.", null, 400);
        }
        $c = eppClmxFor(trim((string)($data['id'] ?? '')), $empCode);
        $det = trim((string)($data['det'] ?? ''));
        if ($action === 'calc') {
            $out = eppClmPreview($c, $det, $data, $empCode, true);
            oci_rollback($sql___func___con);
            apiResponse(true, "OK", $out);
        }
        eppClmSaveLine($c, 'E', $det, $data, $empCode);
        oci_commit($sql___func___con);
        apiResponse(true, "Item saved.", eppClmxLoad((string)$c['ID']));
    }
    [, $c, $st] = eppClmTaskFor(trim((string)($data['task'] ?? '')), $empCode);
    $need = ['saveLine' => ['N', 'T', 'Y'], 'calc' => ['N', 'T', 'Y'], 'addItem' => ['T'], 'mark' => ['T'],
             'delete' => ['Y'], 'receipt' => ['T'], 'settle' => ['Y']][$action] ?? null;
    if ($need === null) {
        apiResponse(false, "Unknown action.", null, 400);
    }
    if (!in_array($st, $need, true)) {
        apiResponse(false, "This can't be done at this step of the claim.", null, 400);
    }
    $det = trim((string)($data['det'] ?? ''));
    if ($action === 'calc') {
        $out = eppClmPreview($c, $det, $data, $empCode);
        oci_rollback($sql___func___con);
        apiResponse(true, "OK", $out);
    }
    if ($action === 'saveLine') {
        eppClmSaveLine($c, $st, $det, $data, $empCode);
        $msg = "Item saved.";
    } elseif ($action === 'addItem') {
        eppClmAddItem($c, $data, $empCode);
        $msg = "Item added.";
    } elseif ($action === 'mark') {
        $status = (string)($data['status'] ?? '');
        if (!in_array($status, ['D', 'X'], true)) {
            apiResponse(false, "Unknown item status.", null, 400);
        }
        $n = eppClmMark($c, (array)($data['ids'] ?? []), $status, $empCode);
        $msg = $status === 'D' ? "{$n} item(s) removed." : "{$n} item(s) marked expired.";
    } elseif ($action === 'delete') {
        $n = eppClmMark($c, (array)($data['ids'] ?? []), 'S', $empCode);
        $msg = "{$n} item(s) deleted.";
    } elseif ($action === 'receipt') {
        eppClmSaveReceipt($c, $data, $empCode);
        $msg = "Receipt details saved.";
    } else {
        eppClmSaveSettlement($c, !empty($data['full']), $empCode);
        $msg = !empty($data['full']) ? "Full settlement on." : "Full settlement off.";
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppClmLoad((string)$c['ID']));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("claimAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
