<?php
/*
 * BMR Machine: adds a machine to the chosen company, or changes one (id).
 * Request:  POST { id?, typeId, descr, capacity, minQty, unit, assetCode }
 * Response: { id, list }
 *
 * As before: all but the asset code are required, capacity and minimum quantity are whole numbers, and the minimum may not
 * exceed the capacity. New: two machines of a type and company can't share a description (work orders show only that);
 * checked when the description or type changes, so existing ones can still be saved.
 */

require_once __DIR__ . "/bmrMachineCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppBmcAccess($empCode, true);
    $in = fn($k) => trim((string)($data[$k] ?? ''));
    $id = $in('id');
    $v = [];
    foreach (['typeId', 'descr', 'capacity', 'minQty', 'unit', 'assetCode'] as $k) {
        $v[$k] = $in($k);
    }

    $old = null;
    if ($id !== '') {
        $old = ctype_digit($id) ? (multiRec(
            "SELECT BMTYP_ID, SITE_CODE, MACHINE_DESCR, UNIT FROM BCS_BMR_MACHINES WHERE ID = :p_id",
            [':p_id' => $id]
        )[0] ?? null) : null;
        if (!$old) {
            apiResponse(false, "This machine wasn't found. Please reload the page.", null, 404);
        }
    }
    $was = fn($k) => trim((string)($old[$k] ?? ''));
    $site = $was('SITE_CODE') ?: trim(eppTaskSite());
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }

    $errors = [];
    if ($v['typeId'] === '') {
        $errors['typeId'] = "Please select the machine type.";
    } elseif ($v['typeId'] !== $was('BMTYP_ID') && !in_array($v['typeId'], array_column(eppBmcTypes(), 'value'), true)) {
        $errors['typeId'] = "Please select a machine type from the list.";
    }
    if ($v['descr'] === '') {
        $errors['descr'] = "Please enter the machine description.";
    }
    foreach (['capacity' => 'machine capacity', 'minQty' => 'process minimum quantity'] as $k => $what) {
        if ($v[$k] === '') {
            $errors[$k] = "Please enter the {$what}.";
        } elseif (!ctype_digit($v[$k])) {
            $errors[$k] = "Please enter a whole number.";
        }
    }
    foreach (EPP_BMC_SIZES as $k => $max) {
        if (!isset($errors[$k]) && strlen($v[$k]) > $max) {
            $errors[$k] = "At most {$max} characters.";
        }
    }
    if (!isset($errors['capacity']) && !isset($errors['minQty']) && (int)$v['minQty'] > (int)$v['capacity']) {
        $errors['minQty'] = "Can't be more than the machine capacity.";
    }
    if ($v['unit'] === '') {
        $errors['unit'] = "Please select the unit.";
    } elseif ($v['unit'] !== $was('UNIT')
        && !multiRec("SELECT 1 AS OK FROM BCS_UOM WHERE TRIM(UNIT) = :p_u AND STATUS = 'A'", [':p_u' => $v['unit']])) {
        $errors['unit'] = "Please select an active unit.";
    }
    $renamed = mb_strtoupper($v['descr']) !== mb_strtoupper($was('MACHINE_DESCR')) || $v['typeId'] !== $was('BMTYP_ID');
    if (!$errors && $renamed && multiRec(
        "SELECT 1 AS OK FROM BCS_BMR_MACHINES
          WHERE BMTYP_ID = :p_type AND TRIM(SITE_CODE) = :p_site AND UPPER(TRIM(MACHINE_DESCR)) = UPPER(:p_descr)
            AND ID <> :p_id AND ROWNUM = 1",
        [':p_type' => $v['typeId'], ':p_site' => $site, ':p_descr' => $v['descr'], ':p_id' => $id === '' ? '-1' : $id]
    )) {
        $errors['descr'] = "{$site} already has a machine of this type with this description.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $b = [
        ':p_type' => $v['typeId'], ':p_site' => $site, ':p_descr' => $v['descr'], ':p_cap' => $v['capacity'],
        ':p_min' => $v['minQty'], ':p_unit' => $v['unit'], ':p_asset' => $v['assetCode'],
        ':p_user' => mb_substr($empCode, 0, 10),
    ];
    if ($old) {
        $b[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_BMR_MACHINES SET BMTYP_ID = :p_type, SITE_CODE = :p_site, MACHINE_DESCR = :p_descr,
                    MACHINE_CAPACITY = :p_cap, PROCESS_MIN_QTY = :p_min, UNIT = :p_unit, ASSET_CODE = :p_asset,
                    CHG_ON = SYSDATE, CHG_BY = :p_user
              WHERE ID = :p_id",
            $b
        );
    } else {
        // ID is set by the table's trigger.
        eppItemExec(
            "INSERT INTO BCS_BMR_MACHINES (BMTYP_ID, SITE_CODE, MACHINE_DESCR, MACHINE_CAPACITY, PROCESS_MIN_QTY, UNIT,
                                           ASSET_CODE, CHG_ON, CHG_BY)
             VALUES (:p_type, :p_site, :p_descr, :p_cap, :p_min, :p_unit, :p_asset, SYSDATE, :p_user)",
            $b
        );
        $new = multiRec(
            "SELECT MAX(ID) AS ID FROM BCS_BMR_MACHINES
              WHERE BMTYP_ID = :p_type AND TRIM(SITE_CODE) = :p_site AND TRIM(MACHINE_DESCR) = :p_descr",
            [':p_type' => $v['typeId'], ':p_site' => $site, ':p_descr' => $v['descr']]
        );
        $id = trim((string)($new[0]['ID'] ?? ''));
    }
    oci_commit($sql___func___con);

    apiResponse(true, $old ? "Machine updated." : "Machine added to {$site}.", ['id' => $id, 'list' => eppBmcList()]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveBmrMachine: " . $e->getMessage());
    apiResponse(false, "Unable to save the machine. Please try again.", null, 500);
}
