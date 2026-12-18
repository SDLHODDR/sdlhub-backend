<?php
/*
 * Work Order (Contract): the changes of a New contract.
 * Request:  POST { action: "save", id?, date, suppCode, refOrder, bomCode, quantity, remarks, choices: { lineId: itemCode | "" } }
 *                  the Work Order tab: the details and the materials (each the item, an alternate, or "" to leave it out)
 *           POST { action: "addPack", id, bomCode, quantity, used }     adds a packing BOM (Packing tab)
 *           POST { action: "deletePack", id, packId }                    deletes one
 *           POST { action: "send", id }                                  Send For Authorization (the "wo_subcontract" task)
 * Response: the contract, as getWoContract.php?id= ({ contract, bom, lines, issued, packs })
 * Errors:   date, suppCode, refOrder, bomCode, quantity, remarks, materials; packBom, packQty, packUsed
 */

require_once __DIR__ . "/woContractCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** Stops with the first error when there are any. */
function eppScStop(array $errors): void
{
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
}

try {
    eppScAccess($empCode, true);
    $site = eppAdiSite();
    $action = (string)($data['action'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $num = fn($b) => eppItemNumSql($b);
    $message = '';

    if ($action === 'save') {
        if ($id !== '') {
            eppScEditable($id, $site);
        }
        $date = eppAdiDate($data['date'] ?? '');
        $supp = trim((string)($data['suppCode'] ?? ''));
        $ref = mb_strtoupper(eppAdiText($data['refOrder'] ?? ''));
        $code = trim((string)($data['bomCode'] ?? ''));
        $qty = eppAdiQty($data['quantity'] ?? '');
        $remarks = mb_strtoupper(eppAdiText($data['remarks'] ?? ''));
        [, $fr, $to] = eppAdiYear();
        $current = $id !== '' ? eppWoTrim(eppScRow($id)['SUPP_CODE'] ?? '') : '';

        $errors = [];
        if ($date === '') {
            $errors['date'] = "Please enter the date.";
        } elseif (($fr !== '' && $date < $fr) || ($to !== '' && $date > $to)) {
            $errors['date'] = "The date must be in the chosen year.";
        }
        if ($supp === '') {
            $errors['suppCode'] = "Please select the supplier.";
        } elseif (!in_array($supp, array_column(eppScSuppliers($site, $current), 'value'), true)) {
            $errors['suppCode'] = "Please select a valid supplier.";
        }
        $refMax = eppScSize('REF_ORDER', 500);
        if ($ref === '') {
            $errors['refOrder'] = "Please enter the reference order.";
        } elseif (mb_strlen($ref) > $refMax) {
            $errors['refOrder'] = "The reference order can be at most {$refMax} characters.";
        }
        $bom = $code !== '' && eppScBoms($site, false, $code) ? eppScBom($code, $site) : null;
        if ($code === '') {
            $errors['bomCode'] = "Please select the BOM.";
        } elseif (!$bom) {
            $errors['bomCode'] = "This BOM can't be used (its item or series isn't active).";
        } elseif ($bom['blocked'] !== '') {
            $errors['bomCode'] = $bom['blocked'] . '.';
        }
        if ($qty === '') {
            $errors['quantity'] = "Please enter a process quantity above 0 (up to 3 decimals).";
        }
        $remMax = eppScSize('REMARKS', 200);
        if ($remarks === '') {
            $errors['remarks'] = "Please enter the remarks.";
        } elseif (mb_strlen($remarks) > $remMax) {
            $errors['remarks'] = "The remarks can be at most {$remMax} characters.";
        }
        eppScStop($errors);

        // The materials chosen: the item or one of its alternates, with stock; "" leaves the material out (as the old page).
        $choices = is_array($data['choices'] ?? null) ? $data['choices'] : [];
        $rows = [];
        foreach (eppScMaterials($code, $qty, $bom['batchQty'], $site, $date, null) as $l) {
            $pick = trim((string)($choices[$l['id']] ?? ''));
            if ($pick === '') {
                continue;
            }
            $use = $pick === $l['itemCode'] ? $l : (array_values(array_filter($l['alts'], fn($a) => $a['itemCode'] === $pick))[0] ?? null);
            if (!$use) {
                apiResponse(false, "{$pick} isn't an alternate of {$l['itemCode']}. Please click Get Data again.", null, 409);
            }
            if ($use['short']) {
                apiResponse(false, "Stock not available for {$pick} (operation {$l['operation']}).", null, 400, ['materials' => "Stock not available for {$pick}."]);
            }
            $rows[] = ['itemCode' => $pick, 'quantity' => $use['required'], 'unit' => $use['unit']];
        }
        if (!$rows) {
            eppScStop(['materials' => "Please choose the item of at least one material (one with stock)."]);
        }

        $b = [
            ':p_date' => $date, ':p_supp' => $supp, ':p_ref' => $ref, ':p_bom' => $code, ':p_batch' => $bom['batchQty'],
            ':p_unit' => $bom['unit'] === '' ? null : $bom['unit'], ':p_qty' => $qty, ':p_rem' => $remarks, ':p_site' => $site, ':p_by' => $by,
        ];
        if ($id === '') {
            $b[':p_new'] = '';
            eppTaskExec(
                "INSERT INTO BCS_SUB_CONTRACT (REF_ORDER, ORD_DATE, SUPP_CODE, BOM_CODE, BATCH_QTY, UNIT, PROC_QTY, REMARKS, STATUS, CONFIRMED,
                                               SITE_CODE, CHG_ON, CHG_BY)
                 VALUES (:p_ref, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_supp, :p_bom, {$num(':p_batch')}, :p_unit, {$num(':p_qty')}, :p_rem, 'N', 'N',
                         :p_site, SYSDATE, :p_by)
                 RETURNING TO_CHAR(ID) INTO :p_new",
                $b,
                [':p_new']
            );
            $id = trim((string)$b[':p_new']);
            if ($id === '') {
                throw new RuntimeException("BCS_SUB_CONTRACT gave no ID (its ID trigger is missing?)");
            }
        } else {
            $b[':p_id'] = $id;
            eppTaskExec(
                "UPDATE BCS_SUB_CONTRACT SET REF_ORDER = :p_ref, ORD_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), SUPP_CODE = :p_supp, BOM_CODE = :p_bom,
                        BATCH_QTY = {$num(':p_batch')}, UNIT = :p_unit, PROC_QTY = {$num(':p_qty')}, REMARKS = :p_rem, SITE_CODE = :p_site,
                        CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE ID = TO_NUMBER(:p_id)",
                $b
            );
            $b = [':p_id' => $id];
            eppTaskExec("DELETE FROM BCS_SUB_CONTRACT_ISSUE WHERE REF_ID = TO_NUMBER(:p_id) AND OPERATION = 1", $b);
        }
        foreach ($rows as $r) {
            $b = [
                ':p_bom' => $code, ':p_item' => $r['itemCode'], ':p_qty' => $r['quantity'], ':p_unit' => $r['unit'] === '' ? null : $r['unit'],
                ':p_by' => $by, ':p_id' => $id,
            ];
            eppTaskExec(
                "INSERT INTO BCS_SUB_CONTRACT_ISSUE (WORK_ORDER, BOM_CODE, OPERATION, ITEM_CODE, QUANTITY, UNIT, CHG_ON, CHG_BY, REF_ID)
                 VALUES (NULL, :p_bom, 1, :p_item, {$num(':p_qty')}, :p_unit, TRUNC(SYSDATE), :p_by, TO_NUMBER(:p_id))",
                $b
            );
        }
        $message = "Saved.";
    } elseif ($action === 'addPack') {
        $r = eppScEditable($id, $site);
        $code = trim((string)($data['bomCode'] ?? ''));
        $qty = eppAdiQty($data['quantity'] ?? '');
        $used = eppAdiQty($data['used'] ?? '');
        $errors = [];
        $bom = $code !== '' && eppScBoms($site, true, $code) ? eppScBom($code, $site) : null;
        if ($code === '') {
            $errors['packBom'] = "Please select the packing BOM.";
        } elseif (!$bom) {
            $errors['packBom'] = "This BOM can't be used for packing (not confirmed, or its item isn't sellable or active).";
        } elseif (multiRec("SELECT 1 AS OK FROM BCS_SUB_CONTRACT_RECPT WHERE REF_ID = TO_NUMBER(:p_id) AND BOM_CODE = :p_bom", [':p_id' => $id, ':p_bom' => $code])) {
            $errors['packBom'] = "This packing BOM is already added.";
        }
        if ($qty === '') {
            $errors['packQty'] = "Please enter a pack quantity above 0 (up to 3 decimals).";
        }
        if ($used === '') {
            $errors['packUsed'] = "Please enter the process quantity used, above 0 (up to 3 decimals).";
        }
        eppScStop($errors);
        $lines = multiRec(
            "SELECT ITEM_CODE, " . eppWoNum('QTY_PER') . " AS QTY FROM BCS_BOMDET WHERE BOM_CODE = :p_bom AND OPERATION >= 1 ORDER BY OPERATION, ROWID",
            [':p_bom' => $code]
        ) ?: [];
        if (!$lines) {
            eppScStop(['packBom' => "This packing BOM has no materials."]);
        }
        $items = eppWoItems($site, (string)$r['ORD_ISO'], array_map(fn($l) => eppWoTrim($l['ITEM_CODE']), $lines));

        $b = [
            ':p_bom' => $code, ':p_item' => $bom['itemCode'], ':p_qty' => $qty, ':p_unit' => $bom['unit'] === '' ? null : $bom['unit'],
            ':p_used' => $used, ':p_by' => $by, ':p_id' => $id,
        ];
        eppTaskExec(
            "INSERT INTO BCS_SUB_CONTRACT_RECPT (WORK_ORDER, BOM_CODE, ITEM_CODE, QUANTITY, UNIT, BATCH_QTY_USED, CHG_ON, CHG_BY, REF_ID)
             VALUES (NULL, :p_bom, :p_item, {$num(':p_qty')}, :p_unit, {$num(':p_used')}, TRUNC(SYSDATE), :p_by, TO_NUMBER(:p_id))",
            $b
        );
        foreach ($lines as $l) {
            $item = eppWoTrim($l['ITEM_CODE']);
            $unit = $items[$item]['unit'] ?? '';
            $b = [
                ':p_bom' => $code, ':p_item' => $item, ':p_qty' => eppScPackQty($qty, eppPoNumText($l['QTY']), $unit),
                ':p_unit' => $unit === '' ? null : $unit, ':p_by' => $by, ':p_id' => $id,
            ];
            eppTaskExec(
                "INSERT INTO BCS_SUB_CONTRACT_ISSUE (WORK_ORDER, BOM_CODE, OPERATION, ITEM_CODE, QUANTITY, UNIT, CHG_ON, CHG_BY, REF_ID)
                 VALUES (NULL, :p_bom, 2, :p_item, {$num(':p_qty')}, :p_unit, TRUNC(SYSDATE), :p_by, TO_NUMBER(:p_id))",
                $b
            );
        }
        $message = "Packing BOM added.";
    } elseif ($action === 'deletePack') {
        eppScEditable($id, $site);
        $packId = trim((string)($data['packId'] ?? ''));
        $pack = ctype_digit($packId) ? (multiRec(
            "SELECT BOM_CODE FROM BCS_SUB_CONTRACT_RECPT WHERE ID = TO_NUMBER(:p_pid) AND REF_ID = TO_NUMBER(:p_id)",
            [':p_pid' => $packId, ':p_id' => $id]
        )[0] ?? null) : null;
        if (!$pack) {
            apiResponse(false, "This packing BOM was already deleted. Please reload.", null, 404);
        }
        $b = [':p_id' => $id, ':p_bom' => eppWoTrim($pack['BOM_CODE'])];
        eppTaskExec("DELETE FROM BCS_SUB_CONTRACT_ISSUE WHERE REF_ID = TO_NUMBER(:p_id) AND BOM_CODE = :p_bom AND OPERATION = 2", $b);
        $b = [':p_pid' => $packId];
        eppTaskExec("DELETE FROM BCS_SUB_CONTRACT_RECPT WHERE ID = TO_NUMBER(:p_pid)", $b);
        $message = "Packing BOM deleted.";
    } elseif ($action === 'send') {
        $r = eppScEditable($id, $site);
        if (!eppScIssue($id, '1')) {
            apiResponse(false, "Please save the materials on the Work Order tab first.", null, 400);
        }
        if (!multiRec("SELECT 1 AS OK FROM BCS_SUB_CONTRACT_RECPT WHERE REF_ID = TO_NUMBER(:p_id) AND ROWNUM = 1", [':p_id' => $id])) {
            apiResponse(false, "Please add at least one packing BOM on the Packing tab first.", null, 400);
        }
        $bom = eppScBom(eppWoTrim($r['BOM_CODE']), $site);
        $b = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_SUB_CONTRACT SET STATUS = 'T' WHERE ID = TO_NUMBER(:p_id)", $b);
        $taskId = eppTaskRaise(EPP_SC_TASK, $id, ($bom['itemCode'] ?? '') . ' - ' . ($bom['itemDescr'] ?? ''), $empCode);
        if ($taskId === null) {
            eppAdiFail("The \"" . EPP_SC_TASK . "\" task isn't set up (BCS_TASK_MASTER).");
        }
        eppWoTaskMore($taskId, (string)($bom['itemSer'] ?? ''));
        $message = "Sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }

    oci_commit($sql___func___con);
    apiResponse(true, $message, eppScLoad($id));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveWoContract: " . $e->getMessage());
    apiResponse(false, "Unable to save the work order (contract). Please try again.", null, 500);
}
