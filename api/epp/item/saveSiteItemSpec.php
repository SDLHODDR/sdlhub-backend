<?php
/*
 * Site Items: adds a specification of the item at the EPP site, or changes one.
 * Request:  POST { code, id (empty for a new one), SPECS, PRINT: Y | N }
 * Response: { specs: [{id, SPECS, PRINT}] }; field errors as errors: { SPECS | PRINT: message }.
 * The text is kept as typed (as the old page).
 */

require_once __DIR__ . "/siteItemCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSitmAccess($empCode, true);
    $site = eppSitmSite($empCode);
    $code = eppItemText($data['code'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    $specs = eppItemText($data['SPECS'] ?? '', false);
    $print = eppItemText($data['PRINT'] ?? '');

    if ($code === '' || empty(multiRec(
        "SELECT 1 AS OK FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_code AND SITE_CODE = :p_site",
        [':p_code' => $code, ':p_site' => $site]
    ))) {
        apiResponse(false, "This item isn't kept at site {$site}. Please reload.", null, 404);
    }
    if ($id !== '' && !ctype_digit($id)) {
        apiResponse(false, "Invalid specification.", null, 400);
    }

    $size = eppItemSizes()['BCS_SITE_ITEM_SPECS']['SPECS'] ?? 500;
    $errors = [];
    if ($specs === '') {
        $errors['SPECS'] = "Please enter the specification.";
    } elseif (mb_strlen($specs) > $size) {
        $errors['SPECS'] = "Specification can be at most {$size} characters.";
    }
    if (!in_array($print, ['Y', 'N'], true)) {
        $errors['PRINT'] = "Please select whether it's printable.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $binds = [':p_site' => $site, ':p_code' => $code, ':p_specs' => $specs, ':p_print' => $print,
              ':p_by' => eppItemBy($empCode, 'BCS_SITE_ITEM_SPECS', 'CHG_BY')];
    if ($id === '') {
        eppItemExec(
            "INSERT INTO BCS_SITE_ITEM_SPECS (SITE_CODE, ITEM_CODE, SPECS, PRINT, CHG_ON, CHG_BY)
             VALUES (:p_site, :p_code, :p_specs, :p_print, SYSDATE, :p_by)",
            $binds
        );
    } else {
        $binds[':p_id'] = $id;
        if (eppItemExec(
            "UPDATE BCS_SITE_ITEM_SPECS SET SPECS = :p_specs, PRINT = :p_print, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND SITE_CODE = :p_site AND ITEM_CODE = :p_code",
            $binds
        ) !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This specification no longer exists. Please reload.", null, 404);
        }
    }
    oci_commit($sql___func___con);

    apiResponse(true, $id === '' ? "Specification added." : "Specification updated.", ['specs' => eppSitmSpecs($code, $site)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveSiteItemSpec: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
