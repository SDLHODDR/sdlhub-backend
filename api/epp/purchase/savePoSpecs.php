<?php
/*
 * Purchase Order: a line's specifications (New order).
 * Request:  POST { po, lineId, site: [{ id, text }] (the ticked site item specifications), extra: [text] }
 * Response: the order, as getPurchaseOrder.php's { po, lines, terms }
 */

require_once __DIR__ . "/poCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPoAccess($empCode, true);
    $site = eppPoSite();
    $poNo = mb_strtoupper(trim((string)($data['po'] ?? '')));
    eppPoEditable($poNo, $site);
    $lineId = trim((string)($data['lineId'] ?? ''));
    $det = ctype_digit($lineId) ? (multiRec(
        "SELECT ITEM_CODE FROM BCS_PO_DETAILS WHERE ID = TO_NUMBER(:p_id) AND PURC_ORDER = :p_po",
        [':p_id' => $lineId, ':p_po' => $poNo]
    )[0] ?? null) : null;
    if (!$det) {
        apiResponse(false, "This line is no longer on the order. Please reload.", null, 404);
    }
    $item = trim((string)$det['ITEM_CODE']);
    $max = eppPoSize('BCS_PO_ITEM_SPECS', 'SPECS', 100);
    $siteIds = array_column(multiRec(
        "SELECT TO_CHAR(ID) AS ID FROM BCS_SITE_ITEM_SPECS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site",
        [':p_item' => $item, ':p_site' => $site]
    ) ?: [], 'ID');

    $rows = [];
    $errors = [];
    foreach ((array)($data['site'] ?? []) as $s) {
        $id = trim((string)($s['id'] ?? ''));
        $text = eppPoText($s['text'] ?? '');
        if (!in_array($id, $siteIds, true)) {
            continue;
        }
        if ($text === '') {
            $errors["s{$id}"] = "Please enter the specification, or untick it.";
        } elseif (mb_strlen($text) > $max) {
            $errors["s{$id}"] = "A specification can be at most {$max} characters.";
        }
        $rows[] = [$id, $text];
    }
    foreach (array_values((array)($data['extra'] ?? [])) as $i => $t) {
        $text = eppPoText($t);
        if ($text === '') {
            continue;
        }
        if (mb_strlen($text) > $max) {
            $errors["x{$i}"] = "A specification can be at most {$max} characters.";
        }
        $rows[] = [null, $text];
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    eppPoLock($poNo);
    $b = [':p_po' => $poNo, ':p_item' => $item, ':p_id' => $lineId];
    eppTaskExec(
        "DELETE FROM BCS_PO_ITEM_SPECS WHERE PURC_ORDER = :p_po AND ITEM_CODE = :p_item AND NVL(DET_ID, TO_NUMBER(:p_id)) = TO_NUMBER(:p_id)",
        $b
    );
    foreach ($rows as [$sid, $text]) {
        $ib = [':p_po' => $poNo, ':p_item' => $item, ':p_id' => $lineId, ':p_sid' => $sid, ':p_text' => $text];
        eppTaskExec(
            "INSERT INTO BCS_PO_ITEM_SPECS (PURC_ORDER, ITEM_CODE, DET_ID, SPECS_ID, SPECS)
             VALUES (:p_po, :p_item, TO_NUMBER(:p_id), TO_NUMBER(:p_sid), :p_text)",
            $ib
        );
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Specifications of {$item} saved.", eppPoLoad($poNo));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("savePoSpecs: " . $e->getMessage());
    apiResponse(false, "Unable to save the specifications. Please try again.", null, 500);
}
