<?php
/*
 * Saves a bank (old bank_sv.php): the form and its sites. Sets it pending ('T') and raises its
 * "bank" task, as before (a further change while pending refreshes the same open task).
 *
 * Request: POST { code ('' = new), row: form fields + BANK_CODE (new only) + SITE_CODE: [sites] }
 *   new: BANK_CODE as entered (unique); login site, its company and currency; country IND (as before)
 *   Site (required): the login company's sites are offered and changed; the bank's sites of
 *         other companies are kept.
 * Response: { bank (reloaded), banks (picker list) }
 *
 * Not carried over from the old page: an update no longer resets the country / currency or
 * blanks the credit balance (not on the form), and other companies' sites aren't dropped.
 */

require_once __DIR__ . "/bankCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    eppBankAccess($empCode, true);
    $current = $code !== '' ? eppBankGet($code) : null;
    if ($code !== '' && !$current) {
        apiResponse(false, "This bank no longer exists. Please reload.", null, 404);
    }
    $currentBasic = $current['basic'] ?? [];
    $sizes = eppVndSizes(EPP_BANK_TABLES)['BCS_BANK'] ?? [];
    $fields = eppBankFields();
    $options = eppBankOptions();
    $errors = [];

    // Bank code: entered when adding, then fixed.
    $newCode = null;
    if ($code === '') {
        $newCode = eppVndValue($errors, 'BANK_CODE', 'Bank Code', $row['BANK_CODE'] ?? null, $sizes['BANK_CODE'] ?? null, 'text', true);
        if ($newCode !== null && !isset($errors['BANK_CODE'])) {
            if (!preg_match('/^[A-Z0-9_\-\/]+$/', $newCode)) {
                $errors['BANK_CODE'] = "Bank code can have letters, digits, - _ / only.";
            } elseif (!empty(multiRec("SELECT 1 AS X FROM BCS_BANK WHERE BANK_CODE = :p_code", [':p_code' => $newCode]))) {
                $errors['BANK_CODE'] = "Bank code {$newCode} already exists.";
            }
        }
    }

    $values = [];
    foreach ($fields as $col => [$label, $type, $required]) {
        $values[$col] = eppVndValue($errors, $col, $label, $row[$col] ?? null, $sizes[$col] ?? null, $type, $required);
    }
    $old = fn($col) => ($currentBasic[$col] ?? '') ?: null;
    eppVndInList($errors, 'BANK_TYPE', 'Bank Type', $values['BANK_TYPE'], $options['bankTypes'], $old('BANK_TYPE'));
    eppVndInList($errors, 'STATE_CODE', 'State Code', $values['STATE_CODE'], $options['states'], $old('STATE_CODE'));
    eppVndInList($errors, 'GROUP_CODE', 'Group Code', $values['GROUP_CODE'], $options['groups'], $old('GROUP_CODE'));
    foreach (EPP_BANK_ACCOUNTS as $acct => [$cctr]) {
        eppVndInList($errors, $acct, $fields[$acct][0], $values[$acct], $options['accounts'], $old($acct));
        eppVndInList($errors, $cctr, $fields[$cctr][0], $values[$cctr], eppVndCctrs((string)$values[$acct]), $old($cctr));
    }

    // Sites: the login company's; at least one (the bank's other sites count too).
    $companySites = array_column($options['sites'], 'value');
    $had = $current ? $current['basic']['SITE_CODE'] : [];
    $picked = [];
    foreach (is_array($row['SITE_CODE'] ?? null) ? $row['SITE_CODE'] : [] as $site) {
        $site = mb_strtoupper(trim((string)$site));
        if ($site === '') {
            continue;
        }
        if (!in_array($site, $companySites, true)) {
            $errors['SITE_CODE'] = "Site {$site} isn't a site of your company.";
            break;
        }
        $picked[$site] = true;
    }
    $otherSites = array_diff($had, $companySites);
    if (!isset($errors['SITE_CODE']) && !$picked && !$otherSites) {
        $errors['SITE_CODE'] = "Please select the site.";
    }
    eppVndStopOnErrors($errors);

    $by = mb_substr($empCode, 0, 10);
    $binds = [];
    $sets = eppVndSetList($values, [], $binds);
    $binds[':p_chg_by'] = $by;
    if ($code === '') {
        $login = eppVndLoginSite('bank');
        $code = $newCode;
        $binds += [
            ':p_code' => $code, ':p_site' => $login['site'], ':p_fin' => eppBankCompany(),
            ':p_curr_code' => $login['currency'] !== '' ? $login['currency'] : null,
        ];
        eppTaskExec(
            "INSERT INTO BCS_BANK (BANK_CODE, SITE_CODE, FIN_ENTITY, CURR_CODE, COUNT_CODE, STATUS, CHG_ON, CHG_BY, "
                . implode(', ', array_keys($sets)) . ")
             VALUES (:p_code, :p_site, :p_fin, :p_curr_code, 'IND', 'T', SYSDATE, :p_chg_by, " . implode(', ', $sets) . ")",
            $binds
        );
    } else {
        $binds[':p_code'] = $code;
        eppTaskExec(
            "UPDATE BCS_BANK SET " . eppVndAssign($sets) . ", CHG_ON = SYSDATE, CHG_BY = :p_chg_by WHERE BANK_CODE = :p_code",
            $binds
        );
    }

    // Sites: replace this company's sites of the bank with the ticked ones.
    $hadSet = array_flip($had);
    foreach ($companySites as $site) {
        $want = isset($picked[$site]);
        $b = [':p_site' => $site, ':p_code' => $code];
        if ($want && !isset($hadSet[$site])) {
            eppTaskExec("INSERT INTO BCS_BANK_SITES (SITE_CODE, BANK_CODE) VALUES (:p_site, :p_code)", $b);
        } elseif (!$want && isset($hadSet[$site])) {
            eppTaskExec("DELETE FROM BCS_BANK_SITES WHERE SITE_CODE = :p_site AND BANK_CODE = :p_code", $b);
        }
    }

    eppVndPending('BCS_BANK', 'BANK_CODE', EPP_BANK_TASK, $code, (string)$values['BANK_NAME'], $empCode);
    oci_commit($sql___func___con);

    apiResponse(true, "Saved. The bank is sent for authorization.", [
        'bank'  => eppBankGet($code),
        'banks' => eppBankList(),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveBank: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
