<?php
/*
 * Items: adds an item or changes one, with its divisions and sites.
 * Request:  POST { code (empty for a new one), values: { DESCR, STATUS, ... },
 *                  divisions: [DIVSN], sites: { SITE: ITEM_SER } (the sites that keep the item) }
 * Response: { item }; field errors come back as errors: { FIELD | "divisions" | "sites" | "site.SITE": message }.
 *
 * Sites (BCS_SITE_ITEMS), as the old page:
 * - a site added: inserted with the series' site settings (BCS_SITE_ITEMSER), STATUS 'T', ACTIVE 'Y';
 * - a site whose series changed: updated the same way;
 * - a site left as it was: not touched (the old page reset every site to pending on each save);
 * - a site taken off: removed.
 */

require_once __DIR__ . "/itemMasterCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $code = eppItemText($data['code'] ?? '');
    $isNew = $code === '';
    $current = $isNew ? null : eppItmGet($code);
    if (!$isNew && !$current) {
        apiResponse(false, "This item no longer exists. Please reload.", null, 404);
    }

    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $v = [];
    foreach (array_keys(EPP_ITM_FIELDS) as $f) {
        $v[$f] = eppItemText($in[$f] ?? '');
    }
    if ($v['TRACK_SHELF_LIFE'] !== 'Y') {
        foreach (EPP_ITM_SHELF as $f) {
            $v[$f] = ''; // not used (and not changed) without shelf-life tracking
        }
    }
    $divisions = array_values(array_unique(array_filter(array_map(
        fn($d) => eppItemText($d),
        is_array($data['divisions'] ?? null) ? $data['divisions'] : []
    ), fn($d) => $d !== '')));
    $sitesIn = [];
    foreach (is_array($data['sites'] ?? null) ? $data['sites'] : [] as $site => $ser) {
        $sitesIn[eppItemText($site)] = eppItemText($ser);
    }

    /* ---------- checks ---------- */
    $sizes = eppItemSizes()['BCS_ITEM'] ?? [];
    $options = eppItmOptions();
    $errors = [];

    foreach (EPP_ITM_FIELDS as $f => [$label, $type, $required, $optKey]) {
        $value = $v[$f];
        $name = mb_strtolower($label);
        if ($value === '') {
            if ($required) {
                $errors[$f] = ($type === 'select' ? "Please select the " : "Please enter the ") . "{$name}.";
            }
            continue;
        }
        if ($type === 'select') {
            $unchanged = $current && $current['values'][$f] === $value;
            if (!in_array($value, array_column($options[$optKey], 'value'), true) && !$unchanged) {
                $errors[$f] = "Please select a valid {$name}.";
            }
        } elseif ($type === 'int') {
            $error = eppItemNumError($value, $sizes[$f] ?? null, $name, true);
            if ($error !== '') {
                $errors[$f] = $error;
            }
        } elseif (!empty($sizes[$f]) && is_int($sizes[$f]) && mb_strlen($value) > $sizes[$f]) {
            $errors[$f] = ucfirst($name) . " can be at most {$sizes[$f]} characters.";
        }
    }

    $knownDivisions = array_column($options['divisions'], 'value');
    foreach ($divisions as $d) {
        if (!in_array($d, $knownDivisions, true) && !in_array($d, $current['divisions'] ?? [], true)) {
            $errors['divisions'] = "Please select valid divisions.";
        }
    }

    $currentSites = $current ? (array)$current['sites'] : [];
    $activeSites = array_column(eppItemSites(), 'code');
    $series = array_column($options['series'], 'value');
    foreach ($sitesIn as $site => $ser) {
        $was = $currentSites[$site] ?? null;
        if (!in_array($site, $activeSites, true) && !$was) {
            $errors["site.{$site}"] = "Site {$site} isn't active.";
        } elseif ($ser === '') {
            $errors["site.{$site}"] = "Please select the item series for {$site}.";
        } elseif (!in_array($ser, $series, true) && ($was['series'] ?? '') !== $ser) {
            $errors["site.{$site}"] = "Please select a valid item series for {$site}.";
        }
    }
    if ($isNew && !$sitesIn) {
        $errors['sites'] = "Please tick at least one site and select its item series.";
    }

    $site = eppTaskSite();
    $prefix = '';
    if ($isNew && !$errors) {
        $p = multiRec("SELECT DOC_PREFIX FROM BCS_SITE WHERE SITE_CODE = :p_site", [':p_site' => $site]);
        $prefix = trim((string)($p[0]['DOC_PREFIX'] ?? ''));
        if ($prefix === '') {
            apiResponse(false, "Your EPP site has no document prefix, so an item code can't be made. Please choose the EPP site again.", null, 400);
        }
    }

    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---------- save ---------- */
    $by = eppItemBy($empCode, 'BCS_ITEM', 'CHG_USER');
    $saveCols = array_keys(EPP_ITM_FIELDS);
    if ($v['TRACK_SHELF_LIFE'] !== 'Y') {
        $saveCols = array_values(array_diff($saveCols, EPP_ITM_SHELF));
    }
    $binds = [':p_by' => $by];
    $setSql = [];
    foreach ($saveCols as $f) {
        $b = ':p_' . strtolower($f);
        $binds[$b] = $v[$f] === '' ? null : $v[$f];
        $setSql[$f] = EPP_ITM_FIELDS[$f][1] === 'int' ? eppItemNumSql($b) : $b;
    }

    if ($isNew) {
        $codeRow = multiRec(
            "SELECT utility_proc.get_item_code(:p_pref, :p_ch) AS ICODE FROM DUAL",
            [':p_pref' => $prefix, ':p_ch' => mb_substr($v['DESCR'], 0, 1)]
        );
        $code = trim((string)($codeRow[0]['ICODE'] ?? ''));
        if ($code === '') {
            throw new RuntimeException('utility_proc.get_item_code returned no code');
        }
        $binds[':p_code'] = $code;
        $binds[':p_ser'] = $sitesIn[$site] ?? reset($sitesIn);
        eppItemExec(
            "INSERT INTO BCS_ITEM (ITEM_CODE, ITEM_SER, " . implode(', ', array_keys($setSql)) . ", CHG_DATE, CHG_USER, ADD_DATE, ADD_USER)
             VALUES (:p_code, :p_ser, " . implode(', ', $setSql) . ", SYSDATE, :p_by, SYSDATE, :p_by)",
            $binds
        );
    } else {
        $binds[':p_code'] = $code;
        $changed = eppItemExec(
            "UPDATE BCS_ITEM SET " . implode(', ', array_map(fn($c, $s) => "{$c} = {$s}", array_keys($setSql), $setSql)) . ",
                    CHG_DATE = SYSDATE, CHG_USER = :p_by
              WHERE ITEM_CODE = :p_code",
            $binds
        );
        if ($changed !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This item no longer exists. Please reload.", null, 404);
        }
    }

    // Divisions
    $db = [':p_code' => $code];
    eppItemExec("DELETE FROM BCS_ITEM_DIVISIONS WHERE ITEM_CODE = :p_code", $db);
    $divBy = eppItemBy($empCode, 'BCS_ITEM_DIVISIONS', 'CHG_BY');
    foreach ($divisions as $d) {
        $ib = [':p_code' => $code, ':p_div' => $d, ':p_by' => $divBy];
        eppItemExec("INSERT INTO BCS_ITEM_DIVISIONS (ITEM_CODE, DIVSN, CHG_ON, CHG_BY) VALUES (:p_code, :p_div, SYSDATE, :p_by)", $ib);
    }

    // Sites
    $siteBy = eppItemBy($empCode, 'BCS_SITE_ITEMS', 'CHG_BY');
    $fromSeries = "SELECT STK_OPT, QC_REQD, LOC_CODE_APRV, LOC_CODE_INSP, LOC_CODE_REJ, LOC_CODE_LOSS, LOC_CODE_WIP
                     FROM BCS_SITE_ITEMSER WHERE ITEM_SER = :p_ser AND SITE_CODE = :p_site AND ROWNUM = 1";
    foreach ($sitesIn as $s => $ser) {
        $was = $currentSites[$s] ?? null;
        if ($was && $was['series'] === $ser) {
            continue;
        }
        $sb = [':p_code' => $code, ':p_site' => $s, ':p_ser' => $ser, ':p_by' => $siteBy];
        if ($was) {
            eppItemExec(
                "UPDATE BCS_SITE_ITEMS T
                    SET (STK_OPT, LOC_CODE_APRV, LOC_CODE_INSP, LOC_CODE_REJ, LOC_CODE_LOSS, LOC_CODE_APRB, LOC_CODE_WIP) =
                        (SELECT MAX(STK_OPT), MAX(LOC_CODE_APRV), MAX(LOC_CODE_INSP), MAX(LOC_CODE_REJ), MAX(LOC_CODE_LOSS),
                                MAX(LOC_CODE_WIP), MAX(LOC_CODE_WIP)
                           FROM ({$fromSeries})),
                        ITEM_SER = :p_ser, STATUS = 'T', ACTIVE = 'Y', CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE ITEM_CODE = :p_code AND SITE_CODE = :p_site",
                $sb
            );
        } else {
            eppItemExec(
                "INSERT INTO BCS_SITE_ITEMS (ITEM_CODE, SITE_CODE, ITEM_SER, QC_REQD, STK_OPT, UNIT, LOC_CODE_APRV, LOC_CODE_INSP,
                                             LOC_CODE_REJ, LOC_CODE_LOSS, LOC_CODE_APRB, LOC_CODE_WIP, STATUS, ACTIVE, CHG_ON, CHG_BY)
                 SELECT :p_code, :p_site, :p_ser, MAX(Q.QC_REQD), MAX(Q.STK_OPT), (SELECT UNIT FROM BCS_ITEM WHERE ITEM_CODE = :p_code),
                        MAX(Q.LOC_CODE_APRV), MAX(Q.LOC_CODE_INSP), MAX(Q.LOC_CODE_REJ), MAX(Q.LOC_CODE_LOSS),
                        MAX(Q.LOC_CODE_WIP), MAX(Q.LOC_CODE_WIP), 'T', 'Y', SYSDATE, :p_by
                   FROM ({$fromSeries}) Q",
                $sb
            );
        }
    }
    foreach (array_keys($currentSites) as $s) {
        if (!array_key_exists($s, $sitesIn)) {
            $rb = [':p_code' => $code, ':p_site' => $s];
            eppItemExec("DELETE FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_code AND SITE_CODE = :p_site", $rb);
        }
    }

    oci_commit($sql___func___con);

    apiResponse(true, $isNew ? "Item {$code} added successfully." : "Item updated successfully.", ['item' => eppItmGet($code)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveItem: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
