<?php
/*
 * Site Items: saves an item's details at the EPP site and sends them for authorization.
 * Request:  POST { code, values: { ITEM_TYPE, UNIT, ... } }
 * Response: { item }; field errors come back as errors: { FIELD: message }.
 *
 * The row is set pending (STATUS 'T') and its "site_items" task raised (or opened again);
 * authorizing the task sets it Active. Sections the item's series doesn't use at the site
 * (purchase / stores), and the QC details when QC isn't required, are left as they are.
 */

require_once __DIR__ . "/siteItemCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSitmAccess($empCode, true);
    $site = eppSitmSite($empCode);
    $code = eppItemText($data['code'] ?? '');
    $current = $code === '' ? null : eppSitmGet($code, $site);
    if (!$current) {
        apiResponse(false, "This item isn't kept at site {$site}. Please reload.", null, 404);
    }

    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $v = [];
    foreach (array_keys(EPP_SITM_FIELDS) as $f) {
        // Lot prefix as typed in capitals; everything else the same.
        $v[$f] = eppItemText($in[$f] ?? '');
    }

    /* ---------- checks ---------- */
    $sizes = eppItemSizes()['BCS_SITE_ITEMS'] ?? [];
    $options = eppSitmOptions();
    $series = $current['series'];
    $errors = [];
    $save = [];

    foreach (EPP_SITM_FIELDS as $f => [$label, $type, $required, $optKey, $section]) {
        if (!eppSitmShown($series, $section, $v['QC_REQD'])) {
            continue;
        }
        $save[] = $f;
        $value = $v[$f];
        $name = mb_strtolower($label);
        $was = $current['values'][$f];
        if ($type === 'loc') {
            $allowed = array_column($current['locations'][$f], 'value');
            $required = $required && $allowed;
            $name = mb_strtolower($label) . " location";
        }
        if ($value === '') {
            if ($required) {
                $errors[$f] = (in_array($type, ['select', 'loc', 'bom'], true) ? "Please select the " : "Please enter the ") . "{$name}.";
            }
            continue;
        }
        switch ($type) {
            case 'select':
                if (!in_array($value, array_column($options[$optKey], 'value'), true) && $value !== $was) {
                    $errors[$f] = "Please select a valid {$name}.";
                }
                break;
            case 'loc':
                if (!in_array($value, $allowed, true)) {
                    $errors[$f] = "Please select the item series' {$name}.";
                }
                break;
            case 'bom':
                $ok = $value === $was || !empty(multiRec(
                    "SELECT 1 AS OK FROM BCS_BOM WHERE BOM_CODE = :p_bom AND ACTIVE = 'Y' AND CONFIRMED = 'Y'",
                    [':p_bom' => $value]
                ));
                if (!$ok) {
                    $errors[$f] = "Please select a valid BOM.";
                }
                break;
            case 'num':
            case 'int':
                $error = eppItemNumError($value, $sizes[$f] ?? null, $name, $type === 'int');
                if ($error !== '') {
                    $errors[$f] = $error;
                }
                break;
            default:
                if (!empty($sizes[$f]) && is_int($sizes[$f]) && mb_strlen($value) > $sizes[$f]) {
                    $errors[$f] = ucfirst($name) . " can be at most {$sizes[$f]} characters.";
                }
        }
    }
    foreach ([['MIN_ORDER_QTY', 'MAX_ORDER_QTY', 'order quantity'], ['MIN_QTY', 'MAX_QTY', 'balance quantity'], ['MIN_STK_DAY', 'MAX_STK_DAY', 'stock days']] as [$min, $max, $what]) {
        if (in_array($max, $save, true) && empty($errors[$min]) && empty($errors[$max])
            && $v[$min] !== '' && $v[$max] !== '' && (float)$v[$max] < (float)$v[$min]) {
            $errors[$max] = "Maximum {$what} can't be less than the minimum.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---------- save ---------- */
    $binds = [':p_code' => $code, ':p_site' => $site, ':p_by' => eppItemBy($empCode, 'BCS_SITE_ITEMS', 'CHG_BY')];
    $set = [];
    foreach ($save as $f) {
        $b = ':p_' . strtolower($f);
        $binds[$b] = $v[$f] === '' ? null : $v[$f];
        $numeric = in_array(EPP_SITM_FIELDS[$f][1], ['num', 'int'], true) || $f === 'ITEM_SUBTYPE';
        $set[] = "{$f} = " . ($numeric ? eppItemNumSql($b) : $b);
    }
    if (in_array('LOC_CODE_WIP', $save, true)) {
        $set[] = "LOC_CODE_APRB = :p_loc_code_wip";
    }
    $changed = eppItemExec(
        "UPDATE BCS_SITE_ITEMS SET " . implode(', ', $set) . ", STATUS = 'T', CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE ITEM_CODE = :p_code AND SITE_CODE = :p_site",
        $binds
    );
    if ($changed !== 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This item isn't kept at site {$site}. Please reload.", null, 404);
    }
    $taskId = eppTaskRaise(EPP_SITM_TASK, $code, "Authorise Site Item: {$code}({$current['descr']})", $empCode);

    oci_commit($sql___func___con);

    apiResponse(true, $taskId ? "Saved and sent for authorization." : "Saved. (The site item task isn't set up, so no authorization request was raised.)", [
        'item' => eppSitmGet($code, $site),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveSiteItem: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
