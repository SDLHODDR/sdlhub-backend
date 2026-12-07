<?php
/*
 * Saves a sales person (old sales_person_sv.php): the form and its sites. Sets it pending
 * (ACTIVE 'T') and raises its "salesperson" task, as before (a further change while pending
 * refreshes the same open task). If that task type isn't set up, the sales person stays
 * Active (otherwise nobody could ever authorize it).
 *
 * Request: POST { code ('' = new), row: form fields + SITE_CODE: [site codes] }
 *   new: code = the row's ID padded to 8 digits (as before), type 'A', login site currency
 *   Site: only the user's sites (BCS_USER_SITE) are offered and changed; the sales person's
 *         other sites are kept.
 * Response: { salesPerson (reloaded), salesPersons (picker list) }
 *
 * Not carried over from the old page: an update no longer resets the currency or blanks the
 * columns the form doesn't show (short name, country, fax, credit, tax class, price list ...),
 * or drops the sites the user can't see.
 */

require_once __DIR__ . "/salesPersonCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    eppSpAccess($empCode, true);
    $current = $code !== '' ? eppSpGet($code) : null;
    if ($code !== '' && !$current) {
        apiResponse(false, "This sales person no longer exists. Please reload.", null, 404);
    }
    $currentBasic = $current['basic'] ?? [];
    $sizes = eppVndSizes(EPP_SP_TABLES)['BCS_SALES_PERS'] ?? [];
    $options = eppSpOptions($empCode);
    $errors = [];

    $values = [];
    foreach (EPP_SP_BASIC as $col => [$label, $type, $required]) {
        $values[$col] = eppVndValue($errors, $col, $label, $row[$col] ?? null, $sizes[$col] ?? null, $type, $required);
    }
    eppVndPan($errors, 'PAN_NO', $values['PAN_NO'], ($currentBasic['PAN_NO'] ?? '') ?: null);
    $lists = [
        'STATE_CODE' => $options['states'], 'ACCT_CODE_AP' => $options['accounts'],
        'CCTR_CODE_AP' => eppVndCctrs((string)$values['ACCT_CODE_AP']), 'ACCT_CODE_AP_ADV' => $options['accounts'],
        'CCTR_CODE_AP_ADV' => eppVndCctrs((string)$values['ACCT_CODE_AP_ADV']),
    ];
    foreach ($lists as $col => $list) {
        eppVndInList($errors, $col, EPP_SP_BASIC[$col][0], $values[$col], $list, ($currentBasic[$col] ?? '') ?: null);
    }

    // Sites: only the user's own sites can be ticked / unticked.
    $userSites = array_column($options['userSites'], 'value');
    $picked = [];
    foreach (is_array($row['SITE_CODE'] ?? null) ? $row['SITE_CODE'] : [] as $site) {
        $site = mb_strtoupper(trim((string)$site));
        if ($site === '') {
            continue;
        }
        if (!in_array($site, $userSites, true)) {
            $errors['SITE_CODE'] = "Site {$site} isn't one of your sites.";
            break;
        }
        $picked[$site] = true;
    }
    eppVndStopOnErrors($errors);

    $withTask = eppTaskMaster(EPP_SP_TASK) !== null;
    $binds = [];
    $sets = eppVndSetList($values, [], $binds);
    $binds[':p_chg_by'] = mb_substr($empCode, 0, 10);
    $binds[':p_active'] = $withTask ? 'T' : 'A';
    if ($code === '') {
        // As before: inserted as 'SDL', then the code is the new row's ID padded to 8 digits.
        $login = eppVndLoginSite('sales person');
        $binds[':p_curr_code'] = $login['currency'] !== '' ? $login['currency'] : null;
        $binds[':p_new_id'] = '';
        eppTaskExec(
            "INSERT INTO BCS_SALES_PERS (SALES_PERS, SP_TYPE, CURR_CODE, ACTIVE, CHG_ON, CHG_BY, " . implode(', ', array_keys($sets)) . ")
             VALUES ('SDL', 'A', :p_curr_code, :p_active, SYSDATE, :p_chg_by, " . implode(', ', $sets) . ")
             RETURNING TO_CHAR(ID) INTO :p_new_id",
            $binds,
            [':p_new_id']
        );
        $id = trim((string)$binds[':p_new_id']);
        if ($id === '' || !ctype_digit($id)) {
            throw new RuntimeException("BCS_SALES_PERS insert returned no ID");
        }
        $code = str_pad($id, 8, '0', STR_PAD_LEFT);
        $b = [':p_code' => $code, ':p_id' => $id];
        eppTaskExec("UPDATE BCS_SALES_PERS SET SALES_PERS = :p_code WHERE ID = TO_NUMBER(:p_id)", $b);
    } else {
        $binds[':p_code'] = $code;
        eppTaskExec(
            "UPDATE BCS_SALES_PERS SET " . eppVndAssign($sets) . ", ACTIVE = :p_active, CHG_ON = SYSDATE, CHG_BY = :p_chg_by
              WHERE SALES_PERS = :p_code",
            $binds
        );
    }

    // Sites: replace the user's sites of this sales person with the ticked ones.
    $had = array_flip($current ? $current['basic']['SITE_CODE'] : []);
    foreach ($userSites as $site) {
        $want = isset($picked[$site]);
        $b = [':p_site' => $site, ':p_code' => $code];
        if ($want && !isset($had[$site])) {
            eppTaskExec("INSERT INTO BCS_SITE_SALES_PERS (SITE_CODE, SALES_PERS) VALUES (:p_site, :p_code)", $b);
        } elseif (!$want && isset($had[$site])) {
            eppTaskExec("DELETE FROM BCS_SITE_SALES_PERS WHERE SITE_CODE = :p_site AND SALES_PERS = :p_code", $b);
        }
    }

    if ($withTask) {
        eppVndPending('BCS_SALES_PERS', 'SALES_PERS', EPP_SP_TASK, $code, (string)$values['SP_NAME'], $empCode, 'ACTIVE');
    }
    oci_commit($sql___func___con);

    apiResponse(true, $withTask ? "Saved. The sales person is sent for authorization." : "Saved.", [
        'salesPerson'  => eppSpGet($code),
        'salesPersons' => eppSpList(),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveSalesPerson: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
