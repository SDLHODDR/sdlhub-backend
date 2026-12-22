<?php
/*
 * EPP > Accounts > Transaction Setup > Expense Setup (old exp_setup.php / exp_setup_sv.php).
 *   BCS_EXP_SETUP      ID, DESCR (unique), EXP_TYPE
 *   BCS_EXP_SETUP_DET  the setup's accounts: ACCT_CODE, CCTR_CODE (one of the account's cost
 *                      centres), TAX_ENV_LIST (tax environments, comma separated)
 *   BCS_EXP_SETUP_COL  the setup's extra columns: COL_SEQ (next number), COL_LBL, COL_TYPE,
 *                      COL_LN, COL_REQ; label and type are fixed once added
 * IDs come from the tables' triggers. Setups are added and changed, not deleted (as before);
 * accounts are added or deleted; columns are added, changed or deleted.
 *
 * Changes to the old page: the same account and cost centre can't be added twice to a setup,
 * nor two columns with the same label.
 */

require_once __DIR__ . "/tranSetupCommon.php";

const EPP_EXP_PROC = 'exp_setup.php';
const EPP_EXP_SCREEN = 'Expense Setup';
const EPP_EXP_TYPES = [
    ['value' => 'E-PAY', 'label' => 'Direct Payment'],
    ['value' => 'M-VOUC', 'label' => 'Miscellaneous Voucher'],
    ['value' => 'M-VOUC-ADJ', 'label' => 'Advance To Be Adjusted'],
];
const EPP_EXP_COL_TYPES = [['value' => 'C', 'label' => 'Character'], ['value' => 'N', 'label' => 'Number'], ['value' => 'D', 'label' => 'Date']];
const EPP_EXP_COL_REQ = [['value' => 'M', 'label' => 'Mandatory'], ['value' => 'N', 'label' => 'Non-Mandatory']];
const EPP_EXP_TABLES = ['BCS_EXP_SETUP', 'BCS_EXP_SETUP_DET', 'BCS_EXP_SETUP_COL'];

eppItemAccess($empCode, EPP_EXP_PROC, EPP_EXP_SCREEN);

function eppExpSizes(): array
{
    static $sizes = null;
    return $sizes ??= eppAcSizes(EPP_EXP_TABLES);
}

/** All setups: [{id, descr, type}]. */
function eppExpList(): array
{
    return array_map(fn($r) => [
        'id'    => (string)$r['ID'],
        'descr' => trim((string)$r['DESCR']),
        'type'  => trim((string)($r['EXP_TYPE'] ?? '')),
    ], multiRec("SELECT ID, DESCR, EXP_TYPE FROM BCS_EXP_SETUP ORDER BY DESCR") ?: []);
}

/** Active tax environments [{value, label}]. */
function eppExpTaxEnvs(): array
{
    return eppItemOpts(multiRec("SELECT TAX_ENV AS V, DESCR AS D FROM BCS_TAX_ENVIRONMENTS WHERE STATUS = 'A' ORDER BY TAX_ENV"));
}

/** The form's lists. */
function eppExpOptions(): array
{
    return [
        'types'    => EPP_EXP_TYPES,
        'accounts' => eppTsAccounts(),
        'taxEnvs'  => eppExpTaxEnvs(),
        'colTypes' => EPP_EXP_COL_TYPES,
        'colReq'   => EPP_EXP_COL_REQ,
    ];
}

/** A setup with its accounts and columns, or null. */
function eppExpSetup(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $row = multiRec("SELECT ID, DESCR, EXP_TYPE FROM BCS_EXP_SETUP WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $id])[0] ?? null;
    if (!$row) {
        return null;
    }
    $envNames = array_column(eppItemOpts(multiRec("SELECT TAX_ENV AS V, DESCR AS D FROM BCS_TAX_ENVIRONMENTS")), 'label', 'value');
    $accounts = array_map(function ($r) use ($envNames) {
        $envs = array_values(array_filter(array_map('trim', explode(',', (string)($r['TAX_ENV_LIST'] ?? ''))), fn($e) => $e !== ''));
        return [
            'id'        => (string)$r['ID'],
            'acct'      => trim((string)$r['ACCT_CODE']),
            'acctDescr' => trim((string)($r['ACCT_DESCR'] ?? '')),
            'cctr'      => trim((string)$r['CCTR_CODE']),
            'cctrDescr' => trim((string)($r['CCTR_DESCR'] ?? '')),
            'taxEnvs'   => array_map(fn($e) => $envNames[$e] ?? $e, $envs),
        ];
    }, multiRec(
        "SELECT D.ID, D.ACCT_CODE, A.DESCR AS ACCT_DESCR, D.CCTR_CODE, C.DESCR AS CCTR_DESCR, D.TAX_ENV_LIST
           FROM BCS_EXP_SETUP_DET D
           LEFT JOIN BCS_ACCOUNTS A ON A.ACCT_CODE = D.ACCT_CODE
           LEFT JOIN BCS_COSTCTR C ON C.CCTR_CODE = D.CCTR_CODE
          WHERE D.SETUP_ID = TO_NUMBER(:p_id) ORDER BY D.ID",
        [':p_id' => $id]
    ) ?: []);
    $columns = array_map(fn($r) => [
        'id'       => (string)$r['ID'],
        'seq'      => (string)$r['COL_SEQ'],
        'label'    => (string)$r['COL_LBL'],
        'type'     => trim((string)$r['COL_TYPE']),
        'length'   => trim((string)($r['COL_LN'] ?? '')),
        'required' => trim((string)$r['COL_REQ']),
    ], multiRec(
        "SELECT ID, COL_SEQ, COL_LBL, COL_TYPE, COL_LN, COL_REQ FROM BCS_EXP_SETUP_COL WHERE SETUP_ID = TO_NUMBER(:p_id) ORDER BY COL_SEQ, ID",
        [':p_id' => $id]
    ) ?: []);
    return [
        'id'       => (string)$row['ID'],
        'descr'    => trim((string)$row['DESCR']),
        'type'     => trim((string)($row['EXP_TYPE'] ?? '')),
        'accounts' => $accounts,
        'columns'  => $columns,
    ];
}

/** The setup of a request, or stops with 404. */
function eppExpNeedSetup(string $id): array
{
    $setup = eppExpSetup($id);
    if (!$setup) {
        apiResponse(false, "This expense setup no longer exists. Please reload.", null, 404);
    }
    return $setup;
}
