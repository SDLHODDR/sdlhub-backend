<?php
/*
 * EPP > System > Vendor Master > Transporter (old transporter.php, "Transporter Maintenance").
 *
 * BCS_TRANSPORTER (key TRAN_CODE, type 'T') and the sites it serves (BCS_SITE_TRANSPORTER).
 * One form, no tabs. Maker-checker: a save sets it New ('N'); Send For Authorization sends it
 * ('T', the "transporter" task); authorizing sets it Active (vendorCommon.php).
 *
 * Access: users with the Transporter screen (transporter.php) may view and change; users whose
 * profiles hold the transporter task may view (to authorize).
 */

require_once __DIR__ . "/vendorCommon.php";

const EPP_TRAN_TASK = 'transporter';
const EPP_TRAN_TABLES = ['BCS_TRANSPORTER', 'BCS_SITE_TRANSPORTER'];

/** Form fields of BCS_TRANSPORTER: name => [label, type, required]. */
const EPP_TRAN_BASIC = [
    'TRAN_NAME' => ['Name', 'text', true],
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
    'AC_BRANCH_NAME' => ['Branch Name', 'text', false],
    'AC_NO' => ['A/c No', 'text', false],
    'AC_IFSC_NO' => ['IFSC Code', 'text', false],
    'ACCT_CODE_AP' => ['A/c Payable', 'select', true],
    'CCTR_CODE_AP' => ['Cost Center Payable', 'select', true],
    'ACCT_CODE_ADV' => ['A/c Advance', 'select', false],
    'CCTR_CODE_ADV' => ['Cost Center Advance', 'select', false],
    'CONT_PERSON' => ['Contact Person', 'text', true],
    'PAN_NO' => ['PAN No', 'text', false],
    'GST_NO' => ['GST No', 'text', false],
    'CR_TERM' => ['Credit Term', 'select', false],
    'EMAIL_ADDR' => ['Email Id', 'email', false],
];

/** 'edit' (has the Transporter screen) or 'view' (may authorize transporter tasks); 403 otherwise. */
function eppTranAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, 'transporter.php', EPP_TRAN_TASK, 'transporters', $needEdit);
}

/** The select lists of the page. */
function eppTranOptions(string $empCode): array
{
    return [
        'states'      => eppVndOpts(multiRec("SELECT STATE_CODE AS V, DESCR AS D FROM BCS_STATE WHERE STATUS = 'A' ORDER BY STATE_CODE")),
        'accounts'    => eppVndOpts(multiRec("SELECT ACCT_CODE AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY ACCT_CODE")),
        'creditTerms' => eppVndOpts(multiRec("SELECT CR_TERM AS V, DESCR AS D FROM BCS_CREDIT_TERMS WHERE STATUS = 'A' ORDER BY CR_TERM")),
        'userSites'   => eppVndUserSites($empCode),
    ];
}

/** Transporters for the picker: [{code, label, status}]. */
function eppTranList(): array
{
    return array_map(fn($r) => [
        'code'   => trim((string)$r['TRAN_CODE']),
        'label'  => trim((string)$r['TRAN_CODE']) . ' - ' . trim((string)$r['TRAN_NAME']),
        'status' => trim((string)$r['STATUS']),
    ], multiRec("SELECT TRAN_CODE, TRAN_NAME, STATUS FROM BCS_TRANSPORTER ORDER BY TRAN_NAME, TRAN_CODE") ?: []);
}

/** The transporter's sites (codes). */
function eppTranSites(string $code): array
{
    return array_map(fn($r) => trim((string)$r['SITE_CODE']), multiRec(
        "SELECT SITE_CODE FROM BCS_SITE_TRANSPORTER WHERE TRAN_CODE = :p_code ORDER BY SITE_CODE",
        [':p_code' => $code]
    ) ?: []);
}

/** One transporter; null when not found. basic.SITE_CODE is the list of its sites. */
function eppTranGet(string $code): ?array
{
    $rows = multiRec(
        "SELECT TRAN_CODE, STATUS, CURR_CODE, TO_CHAR(CHG_ON, 'DD-Mon-YYYY') AS CHG_ON_TXT, CHG_BY, "
            . implode(', ', array_keys(EPP_TRAN_BASIC)) . "
           FROM BCS_TRANSPORTER WHERE TRAN_CODE = :p_code",
        [':p_code' => $code]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $basic = [];
    foreach (array_keys(EPP_TRAN_BASIC) as $c) {
        $basic[$c] = trim((string)($r[$c] ?? ''));
    }
    $tranCode = trim((string)$r['TRAN_CODE']);
    $basic['SITE_CODE'] = eppTranSites($tranCode);

    return [
        'code'      => $tranCode,
        'status'    => trim((string)$r['STATUS']),
        'currency'  => trim((string)$r['CURR_CODE']),
        'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
        'openTask'  => eppVndOpenTask(EPP_TRAN_TASK, $tranCode),
        'basic'     => $basic,
        'cctrAp'    => eppVndCctrs($basic['ACCT_CODE_AP']),
        'cctrAdv'   => eppVndCctrs($basic['ACCT_CODE_ADV']),
    ];
}
