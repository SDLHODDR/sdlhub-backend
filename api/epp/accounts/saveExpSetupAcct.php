<?php
/*
 * Expense Setup > A/c Setup: adds an account to a setup, or deletes one (BCS_EXP_SETUP_DET).
 * Request:  POST { setup, values: { ACCT_CODE, CCTR_CODE, TAX_ENV_LIST: [env] } }
 *           POST { setup, id, delete: true }
 * Response: { setup }; field errors come back as errors: { FIELD: message }.
 */

require_once __DIR__ . "/expSetupCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $setupId = trim((string)($data['setup'] ?? ''));
    $setup = eppExpNeedSetup($setupId);

    if (!empty($data['delete'])) {
        $id = trim((string)($data['id'] ?? ''));
        if (!in_array($id, array_column($setup['accounts'], 'id'), true)) {
            apiResponse(false, "This account is no longer in the setup. Please reload.", null, 404);
        }
        $b = [':p_id' => $id, ':p_s' => $setupId];
        eppItemExec("DELETE FROM BCS_EXP_SETUP_DET WHERE ID = TO_NUMBER(:p_id) AND SETUP_ID = TO_NUMBER(:p_s)", $b);
        eppTsCommit();
        apiResponse(true, "Account deleted successfully.", ['setup' => eppExpSetup($setupId)]);
    }

    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $acct = eppItemText($in['ACCT_CODE'] ?? '');
    $cctr = eppItemText($in['CCTR_CODE'] ?? '');
    $envs = array_values(array_unique(array_filter(array_map(fn($e) => eppItemText($e), is_array($in['TAX_ENV_LIST'] ?? null) ? $in['TAX_ENV_LIST'] : []), fn($e) => $e !== '')));
    $sizes = eppExpSizes()['BCS_EXP_SETUP_DET'] ?? [];

    $errors = [];
    if (!eppTsPickable($acct, eppTsAccounts())) {
        $errors['ACCT_CODE'] = "Please select the account.";
    } elseif (!eppTsIn($cctr, eppItemCctrs($acct))) {
        $errors['CCTR_CODE'] = "Please select one of the account's cost centers.";
    } elseif (in_array("{$acct}|{$cctr}", array_map(fn($a) => "{$a['acct']}|{$a['cctr']}", $setup['accounts']), true)) {
        $errors['CCTR_CODE'] = "This account and cost center are already in the setup.";
    }
    $taxEnvs = eppExpTaxEnvs();
    foreach ($envs as $e) {
        if (!eppTsIn($e, $taxEnvs)) {
            $errors['TAX_ENV_LIST'] = "Please select listed tax environments.";
        }
    }
    $list = implode(',', $envs);
    if (!isset($errors['TAX_ENV_LIST']) && strlen($list) > ($sizes['TAX_ENV_LIST'] ?? 100)) {
        $errors['TAX_ENV_LIST'] = "Too many tax environments: they can take at most " . ($sizes['TAX_ENV_LIST'] ?? 100) . " characters.";
    }
    eppTsErrors($errors);

    $b = [':p_s' => $setupId, ':p_a' => $acct, ':p_c' => $cctr, ':p_l' => $list === '' ? null : $list, ':p_by' => eppAcBy($empCode, $sizes['CHG_BY'] ?? 15)];
    eppItemExec(
        "INSERT INTO BCS_EXP_SETUP_DET (SETUP_ID, ACCT_CODE, CCTR_CODE, TAX_ENV_LIST, CHG_ON, CHG_BY)
         VALUES (TO_NUMBER(:p_s), :p_a, :p_c, :p_l, SYSDATE, :p_by)",
        $b
    );
    eppTsCommit();
    apiResponse(true, "Account added successfully.", ['setup' => eppExpSetup($setupId)]);
} catch (Throwable $e) {
    eppAcFail($e, "saveExpSetupAcct", "Unable to save. Please try again.");
}
