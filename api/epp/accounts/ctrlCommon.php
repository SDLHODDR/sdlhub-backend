<?php
/*
 * EPP > Accounts > Transaction Setup > IBCA Payment, IBCA Receipt and Fund Transfer (old
 * ibca_pay_ctrl.php, ibca_rcp_ctrl.php, fund_transfer_ctrl.php and their _sv pages).
 *
 * One row per pair of sites of the chosen site's company (FIN_ENTITY_FROM = FIN_ENTITY_TO =
 * the company): the receipt account / cost centre and the payment account / cost centre that
 * the inter-branch postings (BCS_GENTRAN / BCS_AUTHTRAN) use. ID from the tables' triggers.
 * Rows are added and changed, not deleted (as before).
 *
 * Changes to the old pages:
 *   - IBCA Payment saved every row Inactive (STATUS 'N'); every row on live is Active, so rows
 *     are saved Active, as IBCA Receipt did.
 *   - a site pair already set up is refused when a row is changed too (the old pages failed
 *     with a database error), and a site can't be paired with itself.
 *   - Payment's "Account Code Payment" and "Cost Center Payment" were typed codes; they are
 *     picked from the lists like the others.
 * LINK_TYPE / AUTO_CONFIRM are kept as the old pages set them: Fund Transfer adds 'A' / 'N',
 * the IBCA pages leave them empty; changing a row leaves them as they are.
 */

require_once __DIR__ . "/tranSetupCommon.php";

const EPP_CTRL_KINDS = [
    'pay'  => ['table' => 'BCS_IBCA_PAY_CTRL', 'proc' => 'ibca_pay_ctrl.php', 'screen' => 'IBCA Payment', 'on' => 'CHG_ON', 'by' => 'CHG_BY', 'status' => true, 'link' => false],
    'rcp'  => ['table' => 'BCS_IBCA_RCP_CTRL', 'proc' => 'ibca_rcp_ctrl.php', 'screen' => 'IBCA Receipt', 'on' => 'CHG_DATE', 'by' => 'CHG_USER', 'status' => true, 'link' => false],
    'fund' => ['table' => 'BCS_FUND_TRANSFER_CTRL', 'proc' => 'fund_transfer_ctrl.php', 'screen' => 'Fund Transfer', 'on' => 'CHG_ON', 'by' => 'CHG_BY', 'status' => false, 'link' => true],
];
const EPP_CTRL_FIELDS = ['SITE_CODE_FROM', 'SITE_CODE_TO', 'ACCT_CODE_RCP', 'CCTR_CODE_RCP', 'ACCT_CODE_PAY', 'CCTR_CODE_PAY'];

/** The screen of $kind, after checking the user has it; stops otherwise. */
function eppCtrlKind(string $kind, string $empCode): array
{
    $k = EPP_CTRL_KINDS[$kind] ?? null;
    if (!$k) {
        apiResponse(false, "Unknown screen.", null, 400);
    }
    eppItemAccess($empCode, $k['proc'], $k['screen']);
    return $k;
}

/** The company's rows: [{id, siteFrom, siteTo, acctRcp, acctRcpDescr, cctrRcp, cctrRcpDescr, acctPay, ...}]. */
function eppCtrlRows(array $k, string $fin): array
{
    return array_map(fn($r) => [
        'id'           => (string)$r['ID'],
        'siteFrom'     => trim((string)$r['SITE_CODE_FROM']),
        'siteTo'       => trim((string)$r['SITE_CODE_TO']),
        'acctRcp'      => trim((string)$r['ACCT_CODE_RCP']),
        'acctRcpDescr' => trim((string)($r['AR_D'] ?? '')),
        'cctrRcp'      => trim((string)$r['CCTR_CODE_RCP']),
        'cctrRcpDescr' => trim((string)($r['CR_D'] ?? '')),
        'acctPay'      => trim((string)$r['ACCT_CODE_PAY']),
        'acctPayDescr' => trim((string)($r['AP_D'] ?? '')),
        'cctrPay'      => trim((string)$r['CCTR_CODE_PAY']),
        'cctrPayDescr' => trim((string)($r['CP_D'] ?? '')),
    ], multiRec(
        "SELECT T.ID, T.SITE_CODE_FROM, T.SITE_CODE_TO, T.ACCT_CODE_RCP, T.CCTR_CODE_RCP, T.ACCT_CODE_PAY, T.CCTR_CODE_PAY,
                AR.DESCR AS AR_D, CR.DESCR AS CR_D, AP.DESCR AS AP_D, CP.DESCR AS CP_D
           FROM {$k['table']} T
           LEFT JOIN BCS_ACCOUNTS AR ON AR.ACCT_CODE = T.ACCT_CODE_RCP
           LEFT JOIN BCS_COSTCTR CR ON CR.CCTR_CODE = T.CCTR_CODE_RCP
           LEFT JOIN BCS_ACCOUNTS AP ON AP.ACCT_CODE = T.ACCT_CODE_PAY
           LEFT JOIN BCS_COSTCTR CP ON CP.CCTR_CODE = T.CCTR_CODE_PAY
          WHERE TRIM(T.FIN_ENTITY_FROM) = :p_fin
          ORDER BY T.SITE_CODE_FROM, T.SITE_CODE_TO",
        [':p_fin' => $fin]
    ) ?: []);
}

/** The lists of the form: sites of the company, accounts, cost centres (with those the rows use). */
function eppCtrlOptions(array $rows, string $fin): array
{
    return [
        'sites'    => eppTsCompanySites($fin),
        'accounts' => eppTsAccounts(array_merge(array_column($rows, 'acctRcp'), array_column($rows, 'acctPay'))),
        'cctrs'    => eppTsCctrs(array_merge(array_column($rows, 'cctrRcp'), array_column($rows, 'cctrPay'))),
    ];
}
