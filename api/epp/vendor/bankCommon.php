<?php
/*
 * EPP > System > Vendor Master > Bank (old bank.php).
 *
 * BCS_BANK (key BANK_CODE, entered when adding) and the sites that use it (BCS_BANK_SITES).
 * One form, no tabs. Maker-checker as before: every save sets it pending ('T') and raises (or
 * refreshes) the "bank" task; authorizing sets it Active again.
 *
 * Access: users with the Bank screen (bank.php) may view and change; users whose profiles
 * hold the bank task may view (to authorize).
 */

require_once __DIR__ . "/vendorCommon.php";

const EPP_BANK_TASK = 'bank';
const EPP_BANK_TABLES = ['BCS_BANK', 'BCS_BANK_SITES'];
const EPP_BANK_TYPES = ['SB' => 'SB', 'CA' => 'CA', 'TL' => 'TL', 'CC' => 'CC', 'CS' => 'CS', 'FD' => 'FD', 'FC' => 'FC'];

/** The account / cost-centre pairs: account field => [cost centre field, record list key, label]. */
const EPP_BANK_ACCOUNTS = [
    'ACCT_CODE_BAL' => ['CCTR_CODE_BAL', 'cctrBal', 'Balance', true],
    'ACCT_CODE_BC' => ['CCTR_CODE_BC', 'cctrBc', 'Bank Charges', true],
    'ACCT_CODE_CF_AP' => ['CCTR_CODE_CF_AP', 'cctrCfAp', 'Payable', true],
    'ACCT_CODE_CF_AR' => ['CCTR_CODE_CF_AR', 'cctrCfAr', 'Receivable', true],
    'ACCT_CODE_OD' => ['CCTR_CODE_OD', 'cctrOd', 'Over Draft', false],
    'ACCT_CODE_CF' => ['CCTR_CODE_CF', 'cctrCf', 'Carry Forward', false],
];

/** Form fields of BCS_BANK (BANK_CODE aside): name => [label, type, required]. */
function eppBankFields(): array
{
    $fields = [
        'BANK_NAME' => ['Bank Name', 'text', true],
        'BRANCH_NAME' => ['Branch Name', 'text', true],
        'BANK_TYPE' => ['Bank Type', 'select', false],
        'ADDR1' => ['Address 1', 'text', true],
        'ADDR2' => ['Address 2', 'text', false],
        'ADDR3' => ['Address 3', 'text', false],
        'CITY' => ['City', 'text', true],
        'STATE_CODE' => ['State Code', 'select', false],
        'PIN' => ['Pin Code', 'text', false],
        'TELE1' => ['Telephone 1', 'text', true],
        'TELE2' => ['Telephone 2', 'text', false],
        'TELE3' => ['Telephone 3', 'text', false],
    ];
    foreach (EPP_BANK_ACCOUNTS as $acct => [$cctr, , $label, $required]) {
        $fields[$acct] = ["A/c {$label}", 'select', $required];
        $fields[$cctr] = ["Cost Center {$label}", 'select', $required];
    }
    $fields['GROUP_CODE'] = ['Group Code', 'select', false];
    $fields['AC_NO'] = ['Account No', 'text', false];

    // The old page showed Address 3 but never saved it: used only when the column exists.
    $columns = eppVndSizes(EPP_BANK_TABLES)['BCS_BANK'] ?? [];
    return array_filter($fields, fn($col) => isset($columns[$col]), ARRAY_FILTER_USE_KEY);
}

/** 'edit' (has the Bank screen) or 'view' (may authorize bank tasks); 403 otherwise. */
function eppBankAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, 'bank.php', EPP_BANK_TASK, 'banks', $needEdit);
}

/** The login site's company (the Site list is its sites, as before). */
function eppBankCompany(): string
{
    $site = eppTaskSite();
    $row = $site === '' ? [] : multiRec("SELECT FIN_ENTITY FROM BCS_SITE WHERE SITE_CODE = :p_site", [':p_site' => $site]);
    return trim((string)($row[0]['FIN_ENTITY'] ?? ''));
}

/** The select lists of the page. */
function eppBankOptions(): array
{
    return [
        'bankTypes' => eppVndFixed(EPP_BANK_TYPES),
        'states'    => eppVndOpts(multiRec("SELECT STATE_CODE AS V, DESCR AS D FROM BCS_STATE WHERE STATUS = 'A' ORDER BY STATE_CODE")),
        'accounts'  => eppVndOpts(multiRec("SELECT ACCT_CODE AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY ACCT_CODE")),
        'groups'    => eppVndOpts(multiRec("SELECT BANK_CODE AS V, BANK_NAME AS D FROM BCS_BANK WHERE STATUS = 'A' ORDER BY BANK_CODE")),
        'sites'     => eppVndOpts(multiRec(
            "SELECT SITE_CODE AS V, NVL(SH_DESCR, DESCR) AS D FROM BCS_SITE WHERE STATUS = 'A' AND FIN_ENTITY = :p_fin ORDER BY SITE_CODE",
            [':p_fin' => eppBankCompany()]
        )),
    ];
}

/** Banks for the picker: [{code, label, status}]. */
function eppBankList(): array
{
    return array_map(fn($r) => [
        'code'   => trim((string)$r['BANK_CODE']),
        'label'  => trim((string)$r['BANK_CODE']) . ' - ' . trim((string)$r['BANK_NAME']),
        'status' => trim((string)$r['STATUS']),
    ], multiRec("SELECT BANK_CODE, BANK_NAME, STATUS FROM BCS_BANK ORDER BY BANK_CODE") ?: []);
}

/** The bank's sites (codes). */
function eppBankSites(string $code): array
{
    return array_map(fn($r) => trim((string)$r['SITE_CODE']), multiRec(
        "SELECT SITE_CODE FROM BCS_BANK_SITES WHERE BANK_CODE = :p_code ORDER BY SITE_CODE",
        [':p_code' => $code]
    ) ?: []);
}

/** One bank; null when not found. basic.SITE_CODE is the list of its sites. */
function eppBankGet(string $code): ?array
{
    $fields = eppBankFields();
    $rows = multiRec(
        "SELECT BANK_CODE, STATUS, CURR_CODE, TO_CHAR(CHG_ON, 'DD-Mon-YYYY') AS CHG_ON_TXT, CHG_BY, "
            . implode(', ', array_keys($fields)) . "
           FROM BCS_BANK WHERE BANK_CODE = :p_code",
        [':p_code' => $code]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $bankCode = trim((string)$r['BANK_CODE']);
    $basic = ['BANK_CODE' => $bankCode];
    foreach (array_keys($fields) as $c) {
        $basic[$c] = trim((string)($r[$c] ?? ''));
    }
    $basic['SITE_CODE'] = eppBankSites($bankCode);

    $bank = [
        'code'      => $bankCode,
        'status'    => trim((string)$r['STATUS']),
        'currency'  => trim((string)$r['CURR_CODE']),
        'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
        'openTask'  => eppVndOpenTask(EPP_BANK_TASK, $bankCode),
        'basic'     => $basic,
    ];
    foreach (EPP_BANK_ACCOUNTS as $acct => [, $listKey]) {
        $bank[$listKey] = eppVndCctrs($basic[$acct] ?? '');
    }
    return $bank;
}
