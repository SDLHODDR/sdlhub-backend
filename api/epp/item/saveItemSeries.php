<?php
/*
 * Item Series: adds a series or changes one, with its site rows.
 * Request:  POST { code (empty for a new one), values: { ITEM_SER, DESCR, ACCT_CODE_AP, ... },
 *                  sites: { SITE: { BOM_ENABLE: Y|N, ..., LOC_CODE_APRV: code, ... } } }
 * Response: { series, list }; field errors come back as errors: { FIELD | "SITE.FIELD": message }.
 *
 * - The code is typed for a new series (unique) and fixed afterwards.
 * - Accounts / cost centres / locations must be in their (active) lists; a saved value that is
 *   no longer active may stay as it is.
 * - Each site sent is replaced: its row is removed, then added again when anything is set
 *   (as the old page). Sites not sent are left as they are.
 */

require_once __DIR__ . "/itemSeriesCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $code = eppItemText($data['code'] ?? '');
    $isNew = $code === '';
    $current = $isNew ? null : eppIserGet($code);
    if (!$isNew && !$current) {
        apiResponse(false, "This item series no longer exists. Please reload.", null, 404);
    }

    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $v = [];
    foreach (array_keys(EPP_ISER_FIELDS) as $f) {
        $v[$f] = eppItemText($in[$f] ?? '');
    }
    if (!$isNew) {
        $v['ITEM_SER'] = $code;
    }

    /* ---------- checks ---------- */
    $sizes = eppItemSizes()['BCS_ITEMSER'] ?? [];
    $options = eppIserOptions();
    $accounts = array_column($options['accounts'], 'value');
    $errors = [];

    foreach (EPP_ISER_FIELDS as $f => [$label, $type, $required, $acctField]) {
        $value = $v[$f];
        $name = mb_strtolower($label);
        if ($value === '') {
            if ($required) {
                $errors[$f] = "Please enter the {$name}.";
            }
            continue;
        }
        if ($type === 'acct' || $type === 'cctr') {
            $allowed = $type === 'acct' ? $accounts : array_column(eppItemCctrs($v[$acctField]), 'value');
            $unchanged = $current && $current['values'][$f] === $value
                && ($type === 'acct' || $current['values'][$acctField] === $v[$acctField]);
            if (!in_array($value, $allowed, true) && !$unchanged) {
                $errors[$f] = "Please select a valid {$name}.";
            }
            continue;
        }
        if (!empty($sizes[$f]) && is_int($sizes[$f]) && mb_strlen($value) > $sizes[$f]) {
            $errors[$f] = ucfirst($name) . " can be at most {$sizes[$f]} characters.";
        }
    }
    if ($isNew && empty($errors['ITEM_SER'])) {
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]*$/', $v['ITEM_SER'])) {
            $errors['ITEM_SER'] = "Item series can have only letters, digits, - and _";
        } elseif (eppIserGet($v['ITEM_SER'])) {
            $errors['ITEM_SER'] = "This item series already exists.";
        }
    }

    // Site rows
    $siteCodes = array_column($options['sites'], 'code');
    $locations = array_column($options['locations'], 'value');
    $currentSites = $current ? (array)$current['sites'] : [];
    $sites = [];
    foreach (is_array($data['sites'] ?? null) ? $data['sites'] : [] as $site => $row) {
        $site = eppItemText($site);
        if (!in_array($site, $siteCodes, true) || !is_array($row)) {
            continue; // inactive / unknown site: left as it is
        }
        $clean = eppIserSiteRow(array_map(fn($x) => eppItemText($x), $row));
        foreach (EPP_ISER_SITE_LOCS as $f) {
            $loc = $clean[$f];
            if ($loc !== '' && !in_array($loc, $locations, true) && ($currentSites[$site][$f] ?? '') !== $loc) {
                $errors["{$site}.{$f}"] = "Please select a valid location.";
            }
        }
        $sites[$site] = $clean;
    }

    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---------- save ---------- */
    $binds = [':p_code' => $v['ITEM_SER'], ':p_by' => eppItemBy($empCode, 'BCS_ITEMSER', 'CHG_USER')];
    $cols = [];
    foreach (array_keys(EPP_ISER_FIELDS) as $f) {
        if ($f !== 'ITEM_SER') {
            $cols[] = $f;
            $binds[':p_' . strtolower($f)] = $v[$f] === '' ? null : $v[$f];
        }
    }
    $sql = $isNew
        ? "INSERT INTO BCS_ITEMSER (ITEM_SER, " . implode(', ', $cols) . ", STATUS, CHG_DATE, CHG_USER)
           VALUES (:p_code, " . implode(', ', array_map(fn($c) => ':p_' . strtolower($c), $cols)) . ", 'A', SYSDATE, :p_by)"
        : "UPDATE BCS_ITEMSER SET " . implode(', ', array_map(fn($c) => "{$c} = :p_" . strtolower($c), $cols)) . ",
                  STATUS = 'A', CHG_DATE = SYSDATE, CHG_USER = :p_by
            WHERE ITEM_SER = :p_code";
    try {
        $changed = eppItemExec($sql, $binds);
    } catch (RuntimeException $e) {
        oci_rollback($sql___func___con);
        if ($isNew && $e->getCode() === 1) {
            apiResponse(false, "This item series already exists.", null, 400, ['ITEM_SER' => "This item series already exists."]);
        }
        throw $e;
    }
    if ($changed !== 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This item series no longer exists. Please reload.", null, 404);
    }

    $siteCols = array_merge(EPP_ISER_SITE_FLAGS, EPP_ISER_SITE_LOCS);
    foreach ($sites as $site => $row) {
        $del = [':p_code' => $v['ITEM_SER'], ':p_site' => $site];
        eppItemExec("DELETE FROM BCS_SITE_ITEMSER WHERE ITEM_SER = :p_code AND SITE_CODE = :p_site", $del);
        $anySet = false;
        foreach ($row as $f => $value) {
            $anySet = $anySet || (in_array($f, EPP_ISER_SITE_FLAGS, true) ? $value === 'Y' : $value !== '');
        }
        if (!$anySet) {
            continue;
        }
        $ins = [':p_code' => $v['ITEM_SER'], ':p_site' => $site];
        foreach ($siteCols as $f) {
            $ins[':p_' . strtolower($f)] = $row[$f] === '' ? null : $row[$f];
        }
        eppItemExec(
            "INSERT INTO BCS_SITE_ITEMSER (SITE_CODE, ITEM_SER, " . implode(', ', $siteCols) . ")
             VALUES (:p_site, :p_code, " . implode(', ', array_map(fn($c) => ':p_' . strtolower($c), $siteCols)) . ")",
            $ins
        );
    }

    oci_commit($sql___func___con);

    apiResponse(true, $isNew ? "Item series added successfully." : "Item series updated successfully.", [
        'series' => eppIserGet($v['ITEM_SER']),
        'list'   => eppIserList(),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveItemSeries: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
