<?php
/*
 * Saves one part of a supplier (old supplier_sv.php). Every save sets the supplier pending
 * ('T') and raises its "supplier" task, as before (a further change while it is pending
 * refreshes the same open task).
 *
 * Request: POST { section, code, row }
 *   basic  row = Basic Info fields; code '' creates the supplier (code from
 *          utility_proc.get_supp_code for the login site; its own payee, as before)
 *   site   row = { id (site code of the row being edited, '' to add), SITE_CODE, TAX_CLASS,
 *                  QC_REQD, SITE_CODE_PAY, CR_TERM }   (one row per site, never deleted)
 *   items  row = { SITE_CODE, ITEM_SER, items: [{ ITEM_CODE, APPROVED }] }
 *          replaces the supplier's items of that site + item series (as the old popup)
 * Response: { supplier (reloaded), suppliers (picker list, after a basic save) }
 * Field errors come back in `errors` (400).
 *
 * Not carried over from the old page: an update no longer moves the supplier to the login
 * site, resets the currency or blanks the columns the form doesn't show (country, fax, ...).
 */

require_once __DIR__ . "/supplierCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $section = strtolower(trim((string)($data['section'] ?? '')));
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    if (!in_array($section, ['basic', 'site', 'items'], true)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
    if ($section !== 'basic' && $code === '') {
        apiResponse(false, "Please save the supplier's basic info first.", null, 400);
    }
    eppSuppAccess($empCode, true);
    $name = $code === '' ? '' : eppSuppRequire($code);
    $by = mb_substr($empCode, 0, 10);
    $sizes = eppSuppSizes();
    $options = eppSuppOptions();
    $errors = [];

    if ($section === 'basic') {
        $current = $code !== '' ? (eppSuppGet($code)['basic'] ?? []) : [];
        $values = [];
        foreach (EPP_SUPP_BASIC as $col => [$label, $type, $required]) {
            $values[$col] = eppVndValue($errors, $col, $label, $row[$col] ?? null, $sizes['BCS_SUPPLIER'][$col] ?? null, $type, $required);
        }
        if ($values['BLACK_LIST'] !== 'Y') {
            $values['BLACK_LIST_DATE'] = null;
        }
        eppVndPan($errors, 'PAN_NO', $values['PAN_NO'], $current['PAN_NO'] ?? null);
        $lists = [
            'SUPP_TYPE' => $options['suppTypes'], 'STATE_CODE' => $options['states'], 'CORS_STATE_CODE' => $options['states'],
            'ACCT_CODE_AP' => $options['accounts'], 'CCTR_CODE_AP' => eppVndCctrs((string)$values['ACCT_CODE_AP']),
            'ACCT_CODE_AP_ADV' => $options['accounts'], 'CCTR_CODE_AP_ADV' => eppVndCctrs((string)$values['ACCT_CODE_AP_ADV']),
            'MSME_TYPE' => $options['msmeTypes'], 'PRICE_LIST' => $options['priceLists'], 'PRICE_LIST_CLG' => $options['priceLists'],
            'BLACK_LIST' => $options['yesNo'], 'ITAX_RET' => $options['yesNo'],
        ];
        foreach ($lists as $col => $list) {
            eppVndInList($errors, $col, EPP_SUPP_BASIC[$col][0], $values[$col], $list, ($current[$col] ?? '') ?: null);
        }
        eppVndStopOnErrors($errors);

        // The corresponding address's email is the supplier's email, as before.
        $values['CORS_EMAIL_ADDR'] = $values['EMAIL_ADDR'];
        $binds = [];
        $sets = eppVndSetList($values, ['BLACK_LIST_DATE' => 'date'], $binds);
        $binds[':p_chg_by'] = $by;
        if ($code === '') {
            $login = eppVndLoginSite('supplier');
            $code = eppVndNewCode('GET_SUPP_CODE', $login, $values['SUPP_NAME']);
            $binds[':p_supp_code'] = $code;
            $binds[':p_site'] = $login['site'];
            $binds[':p_curr_code'] = $login['currency'] !== '' ? $login['currency'] : null;
            eppTaskExec(
                "INSERT INTO BCS_SUPPLIER (SUPP_CODE, SH_NAME, SUPP_CODE_PAY, SITE_CODE, CURR_CODE, STATUS, CHG_ON, CHG_BY, "
                    . implode(', ', array_keys($sets)) . ")
                 VALUES (:p_supp_code, :p_supp_name, :p_supp_code, :p_site, :p_curr_code, 'T', SYSDATE, :p_chg_by, "
                    . implode(', ', $sets) . ")",
                $binds
            );
        } else {
            $binds[':p_supp_code'] = $code;
            eppTaskExec(
                "UPDATE BCS_SUPPLIER SET " . eppVndAssign($sets) . ", SH_NAME = :p_supp_name, CHG_ON = SYSDATE, CHG_BY = :p_chg_by
                  WHERE SUPP_CODE = :p_supp_code",
                $binds
            );
        }
        $name = $values['SUPP_NAME'];
    } elseif ($section === 'site') {
        $editing = mb_strtoupper(trim((string)($row['id'] ?? '')));
        $existing = $editing === '' ? null : (multiRec(
            "SELECT SITE_CODE, TAX_CLASS, SITE_CODE_PAY, CR_TERM FROM BCS_SITE_SUPPLIER WHERE SUPP_CODE = :p_code AND SITE_CODE = :p_site",
            [':p_code' => $code, ':p_site' => $editing]
        )[0] ?? null);
        if ($editing !== '' && !$existing) {
            apiResponse(false, "This site row no longer exists. Please reload.", null, 404);
        }
        $old = fn($col) => trim((string)($existing[$col] ?? '')) ?: null;
        $t = $sizes['BCS_SITE_SUPPLIER'] ?? [];
        $site = $existing ? $editing : eppVndValue($errors, 'SITE_CODE', 'Site', $row['SITE_CODE'] ?? null, $t['SITE_CODE'] ?? null, 'select', true);
        if (!$existing) {
            eppVndInList($errors, 'SITE_CODE', 'Site', $site, $options['sites']);
            if ($site !== null && !isset($errors['SITE_CODE']) && eppSuppHasSite($code, $site)) {
                $errors['SITE_CODE'] = "This supplier is already added for site {$site}.";
            }
        }
        $values = [
            'TAX_CLASS' => eppVndValue($errors, 'TAX_CLASS', 'Tax Class', $row['TAX_CLASS'] ?? null, $t['TAX_CLASS'] ?? null, 'select'),
            'QC_REQD' => eppVndValue($errors, 'QC_REQD', 'QC Required', $row['QC_REQD'] ?? null, $t['QC_REQD'] ?? null, 'select', true),
            'SITE_CODE_PAY' => eppVndValue($errors, 'SITE_CODE_PAY', 'Site Code Pay', $row['SITE_CODE_PAY'] ?? null, $t['SITE_CODE_PAY'] ?? null, 'select', true),
            'CR_TERM' => eppVndValue($errors, 'CR_TERM', 'Credit Term', $row['CR_TERM'] ?? null, $t['CR_TERM'] ?? null, 'select', true),
        ];
        eppVndInList($errors, 'TAX_CLASS', 'Tax Class', $values['TAX_CLASS'], $options['taxClasses'], $old('TAX_CLASS'));
        eppVndInList($errors, 'QC_REQD', 'QC Required', $values['QC_REQD'], $options['yesNo']);
        eppVndInList($errors, 'SITE_CODE_PAY', 'Site Code Pay', $values['SITE_CODE_PAY'], $options['sites'], $old('SITE_CODE_PAY'));
        eppVndInList($errors, 'CR_TERM', 'Credit Term', $values['CR_TERM'], $options['creditTerms'], $old('CR_TERM'));
        eppVndStopOnErrors($errors);

        $binds = [];
        $sets = eppVndSetList($values, [], $binds);
        $binds += [':p_chg_by' => $by, ':p_supp_code' => $code, ':p_site' => $site];
        if (!$existing) {
            eppTaskExec(
                "INSERT INTO BCS_SITE_SUPPLIER (SITE_CODE, SUPP_CODE, CHG_ON, CHG_BY, " . implode(', ', array_keys($sets)) . ")
                 VALUES (:p_site, :p_supp_code, SYSDATE, :p_chg_by, " . implode(', ', $sets) . ")",
                $binds
            );
        } else {
            eppTaskExec(
                "UPDATE BCS_SITE_SUPPLIER SET " . eppVndAssign($sets) . ", CHG_ON = SYSDATE, CHG_BY = :p_chg_by
                  WHERE SUPP_CODE = :p_supp_code AND SITE_CODE = :p_site",
                $binds
            );
        }
    } else { // items
        $site = mb_strtoupper(trim((string)($row['SITE_CODE'] ?? '')));
        $itemSer = mb_strtoupper(trim((string)($row['ITEM_SER'] ?? '')));
        if ($site === '' || !eppSuppHasSite($code, $site)) {
            $errors['SITE_CODE'] = "Please select one of the supplier's sites.";
        }
        if ($itemSer === '' || !in_array($itemSer, array_column($options['itemSers'], 'value'), true)) {
            $errors['ITEM_SER'] = "Please select the item series.";
        }
        eppVndStopOnErrors($errors);

        // Only items of the site + series can be mapped.
        $allowed = array_flip(array_column(eppSuppItems($code, $site, $itemSer, true), 'ITEM_CODE'));
        $picked = [];
        foreach (is_array($row['items'] ?? null) ? $row['items'] : [] as $item) {
            $itemCode = trim((string)($item['ITEM_CODE'] ?? ''));
            if ($itemCode === '' || !isset($allowed[$itemCode])) {
                apiResponse(false, "Item {$itemCode} isn't an item of site {$site}, series {$itemSer}. Please reload.", null, 400);
            }
            $picked[$itemCode] = ($item['APPROVED'] ?? '') === 'Y' ? 'Y' : 'N';
        }

        $b = [':p_supp_code' => $code, ':p_site' => $site, ':p_ser' => $itemSer];
        eppTaskExec("DELETE FROM BCS_SUPP_SITE_ITEM WHERE SUPP_CODE = :p_supp_code AND SITE_CODE = :p_site AND ITEM_SER = :p_ser", $b);
        foreach ($picked as $itemCode => $approved) {
            $b = [':p_supp_code' => $code, ':p_site' => $site, ':p_ser' => $itemSer, ':p_item' => $itemCode, ':p_apr' => $approved, ':p_chg_by' => $by];
            eppTaskExec(
                "INSERT INTO BCS_SUPP_SITE_ITEM (SUPP_CODE, ITEM_CODE, ITEM_SER, SITE_CODE, APPROVED, CHG_ON, CHG_BY)
                 VALUES (:p_supp_code, :p_item, :p_ser, :p_site, :p_apr, SYSDATE, :p_chg_by)",
                $b
            );
        }
    }

    eppVndPending('BCS_SUPPLIER', 'SUPP_CODE', EPP_SUPP_TASK, $code, $name, $empCode);
    oci_commit($sql___func___con);

    apiResponse(true, "Saved. The supplier is sent for authorization.", [
        'supplier'  => eppSuppGet($code),
        'suppliers' => $section === 'basic' ? eppSuppList() : null,
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveSupplier: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
