<?php
/*
 * Saves a bank (old bank_sv.php): the form and its site. Sets it New ('N') and raises no
 * task; sendVendorAuth.php sends it for authorization.
 *
 * Request: POST { code ('' = new), row: form fields + BANK_CODE (new only) + SITE_CODE }
 *   new: BANK_CODE as entered (unique); login site, its company and currency; country IND (as before)
 *   Site (required): one of the login company's sites; it takes the place of the site shown
 *         before, the bank's other sites (set up when it could have several) are kept.
 * Response: { bank (reloaded), banks (picker list) }
 *
 * Not carried over from the old page: an update no longer resets the country / currency or
 * blanks the columns that aren't on the form (credit balance; A/c Payable, Receivable, Over
 * Draft and Carry Forward with their cost centres), and other companies' sites aren't dropped.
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

    // Site: one of the login company's (or the one the bank already has).
    $oldSite = (string)($currentBasic['SITE_CODE'] ?? '');
    $site = eppVndValue($errors, 'SITE_CODE', 'Site', is_array($row['SITE_CODE'] ?? null) ? null : ($row['SITE_CODE'] ?? null), null, 'select', true);
    eppVndInList($errors, 'SITE_CODE', 'Site', $site, $options['sites'], $oldSite ?: null);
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
             VALUES (:p_code, :p_site, :p_fin, :p_curr_code, 'IND', 'N', SYSDATE, :p_chg_by, " . implode(', ', $sets) . ")",
            $binds
        );
    } else {
        $binds[':p_code'] = $code;
        eppTaskExec(
            "UPDATE BCS_BANK SET " . eppVndAssign($sets) . ", CHG_ON = SYSDATE, CHG_BY = :p_chg_by WHERE BANK_CODE = :p_code",
            $binds
        );
    }

    // The picked site takes the place of the one shown; the bank's other sites stay.
    if ($site !== $oldSite) {
        if ($oldSite !== '') {
            $b = [':p_site' => $oldSite, ':p_code' => $code];
            eppTaskExec("DELETE FROM BCS_BANK_SITES WHERE SITE_CODE = :p_site AND BANK_CODE = :p_code", $b);
        }
        if (!in_array($site, $current['otherSites'] ?? [], true)) {
            $b = [':p_site' => $site, ':p_code' => $code];
            eppTaskExec("INSERT INTO BCS_BANK_SITES (SITE_CODE, BANK_CODE) VALUES (:p_site, :p_code)", $b);
        }
    }

    eppVndChanged(EPP_BANK_TASK, $code, $empCode);
    oci_commit($sql___func___con);

    apiResponse(true, "Saved. Send the bank for authorization.", [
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
