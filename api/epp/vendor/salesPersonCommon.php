<?php
/*
 * EPP > System > Vendor Master > Sales Person (old sales_person.php, "Sales Person Maintenance").
 *
 * BCS_SALES_PERS (key SALES_PERS, status column ACTIVE) and its sites (BCS_SITE_SALES_PERS).
 * One form, no tabs. Maker-checker: a save sets it New ('N'); Send For Authorization sends it
 * ('T', the "salesperson" task); authorizing sets it Active (vendorCommon.php). When the salesperson
 * task type isn't set up in BCS_TASK_MASTER, the save keeps the record Active instead (no one
 * could authorize it).
 *
 * Access: users with the Sales Person screen (sales_person.php) may view and change; users
 * whose profiles hold the salesperson task may view (to authorize).
 */

require_once __DIR__ . "/vendorCommon.php";

const EPP_SP_TASK = 'salesperson';
const EPP_SP_TABLES = ['BCS_SALES_PERS', 'BCS_SITE_SALES_PERS'];

/** Form fields of BCS_SALES_PERS: name => [label, type, required]. */
const EPP_SP_BASIC = [
    'SP_NAME' => ['Person Name', 'text', true],
    'CHQ_NAME' => ['Cheque Name', 'text', false],
    'ADDR1' => ['Address 1', 'text', true],
    'ADDR2' => ['Address 2', 'text', false],
    'ADDR3' => ['Address 3', 'text', false],
    'CITY' => ['City', 'text', true],
    'STATE_CODE' => ['State', 'select', false],
    'PIN' => ['Pin Code', 'text', false],
    'TELE1' => ['Telephone 1', 'text', true],
    'TELE2' => ['Telephone 2', 'text', false],
    'TELE3' => ['Telephone 3', 'text', false],
    'BANK_NAME' => ['Bank Name', 'text', false],
    'BRANCH_NAME' => ['Branch Name', 'text', false],
    'AC_NO' => ['A/c No', 'text', false],
    'IFSC_NO' => ['IFSC No', 'text', false],
    'ACCT_CODE_AP' => ['A/c Payable', 'select', true],
    'CCTR_CODE_AP' => ['Cost Center Payable', 'select', true],
    'ACCT_CODE_AP_ADV' => ['A/c Advance', 'select', false],
    'CCTR_CODE_AP_ADV' => ['Cost Center Advance', 'select', false],
    'CONT_PERS' => ['Contact Person', 'text', false],
    'PAN_NO' => ['Pan No', 'text', false],
    'EMAIL_ADDR' => ['Email Id', 'email', false],
];

/** 'edit' (has the Sales Person screen) or 'view' (may authorize its tasks); 403 otherwise. */
function eppSpAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, 'sales_person.php', EPP_SP_TASK, 'sales persons', $needEdit);
}

/** The select lists of the page. */
function eppSpOptions(string $empCode): array
{
    return [
        'states'    => eppVndOpts(multiRec("SELECT STATE_CODE AS V, DESCR AS D FROM BCS_STATE WHERE STATUS = 'A' ORDER BY STATE_CODE")),
        'accounts'  => eppVndOpts(multiRec("SELECT ACCT_CODE AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY ACCT_CODE")),
        'userSites' => eppVndUserSites($empCode),
    ];
}

/** Sales persons for the picker: [{code, label, status}]. */
function eppSpList(): array
{
    return array_map(fn($r) => [
        'code'   => trim((string)$r['SALES_PERS']),
        'label'  => trim((string)$r['SALES_PERS']) . ' - ' . trim((string)$r['SP_NAME']),
        'status' => trim((string)$r['ACTIVE']),
    ], multiRec("SELECT SALES_PERS, SP_NAME, ACTIVE FROM BCS_SALES_PERS ORDER BY SALES_PERS") ?: []);
}

/** The sales person's sites (codes). */
function eppSpSites(string $code): array
{
    return array_map(fn($r) => trim((string)$r['SITE_CODE']), multiRec(
        "SELECT SITE_CODE FROM BCS_SITE_SALES_PERS WHERE SALES_PERS = :p_code ORDER BY SITE_CODE",
        [':p_code' => $code]
    ) ?: []);
}

/** One sales person; null when not found. basic.SITE_CODE is the list of its sites. */
function eppSpGet(string $code): ?array
{
    $rows = multiRec(
        "SELECT SALES_PERS, ACTIVE, CURR_CODE, TO_CHAR(CHG_ON, 'DD-Mon-YYYY') AS CHG_ON_TXT, CHG_BY, "
            . implode(', ', array_keys(EPP_SP_BASIC)) . "
           FROM BCS_SALES_PERS WHERE SALES_PERS = :p_code",
        [':p_code' => $code]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $basic = [];
    foreach (array_keys(EPP_SP_BASIC) as $c) {
        $basic[$c] = trim((string)($r[$c] ?? ''));
    }
    $spCode = trim((string)$r['SALES_PERS']);
    $basic['SITE_CODE'] = eppSpSites($spCode);

    return [
        'code'      => $spCode,
        'status'    => trim((string)$r['ACTIVE']),
        'currency'  => trim((string)$r['CURR_CODE']),
        'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
        'openTask'  => eppVndOpenTask(EPP_SP_TASK, $spCode),
        'basic'     => $basic,
        'cctrAp'    => eppVndCctrs($basic['ACCT_CODE_AP']),
        'cctrAdv'   => eppVndCctrs($basic['ACCT_CODE_AP_ADV']),
    ];
}
