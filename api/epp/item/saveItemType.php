<?php
/*
 * Item Type: adds a type or changes one.
 * Request:  POST { code (empty for a new one), values: { ITEM_TYPE, DESCR, STATUS } }
 * Response: { code, types }; field errors come back as errors: { FIELD: message }.
 *
 * The code is typed for a new type (unique) and fixed afterwards. The status is chosen on
 * the form (the old page saved every type Inactive, which hid it from Site Items).
 */

require_once __DIR__ . "/itemTypeCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $code = eppItemText($data['code'] ?? '');
    $isNew = $code === '';
    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $v = [
        'ITEM_TYPE' => $isNew ? eppItemText($in['ITEM_TYPE'] ?? '') : $code,
        'DESCR'     => eppItemText($in['DESCR'] ?? ''),
        'STATUS'    => eppItemText($in['STATUS'] ?? ''),
    ];
    $sizes = eppItemSizes()['BCS_ITEM_TYPE'] ?? [];
    $exists = fn($c) => !empty(multiRec("SELECT 1 AS OK FROM BCS_ITEM_TYPE WHERE ITEM_TYPE = :p_c", [':p_c' => $c]));

    if (!$isNew && !$exists($code)) {
        apiResponse(false, "This item type no longer exists. Please reload.", null, 404);
    }

    $errors = [];
    if ($v['ITEM_TYPE'] === '') {
        $errors['ITEM_TYPE'] = "Please enter the item type.";
    } elseif ($isNew && !preg_match('/^[A-Z0-9][A-Z0-9 _.\/&-]*$/', $v['ITEM_TYPE'])) {
        $errors['ITEM_TYPE'] = "Item type can have only letters, digits, spaces and - _ . / &";
    } elseif ($isNew && mb_strlen($v['ITEM_TYPE']) > ($sizes['ITEM_TYPE'] ?? 10)) {
        $errors['ITEM_TYPE'] = "Item type can be at most " . ($sizes['ITEM_TYPE'] ?? 10) . " characters.";
    } elseif ($isNew && $exists($v['ITEM_TYPE'])) {
        $errors['ITEM_TYPE'] = "This item type already exists.";
    }
    if ($v['DESCR'] === '') {
        $errors['DESCR'] = "Please enter the description.";
    } elseif (mb_strlen($v['DESCR']) > ($sizes['DESCR'] ?? 120)) {
        $errors['DESCR'] = "Description can be at most " . ($sizes['DESCR'] ?? 120) . " characters.";
    }
    if (!in_array($v['STATUS'], ['A', 'N'], true)) {
        $errors['STATUS'] = "Please select the status.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $binds = [':p_code' => $v['ITEM_TYPE'], ':p_descr' => $v['DESCR'], ':p_status' => $v['STATUS']];
    try {
        $changed = eppItemExec(
            $isNew
                ? "INSERT INTO BCS_ITEM_TYPE (ITEM_TYPE, DESCR, STATUS) VALUES (:p_code, :p_descr, :p_status)"
                : "UPDATE BCS_ITEM_TYPE SET DESCR = :p_descr, STATUS = :p_status WHERE ITEM_TYPE = :p_code",
            $binds
        );
    } catch (RuntimeException $e) {
        oci_rollback($sql___func___con);
        if ($isNew && $e->getCode() === 1) {
            apiResponse(false, "This item type already exists.", null, 400, ['ITEM_TYPE' => "This item type already exists."]);
        }
        throw $e;
    }
    if ($changed !== 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This item type no longer exists. Please reload.", null, 404);
    }
    oci_commit($sql___func___con);

    apiResponse(true, $isNew ? "Item type added successfully." : "Item type updated successfully.", [
        'code'  => $v['ITEM_TYPE'],
        'types' => eppItemTypeList(),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveItemType: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
