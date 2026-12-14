<?php
/*
 * EPP > Stores > Stock Transfer Control (old stock_transfer_ctrl.php / stock_transfer_ctrl_sv.php): for each pair of the
 * company's sites (site from -> site to) the accounts and cost centres a stock transfer between them is posted to
 * (receivable side RCP, payable side PAY).
 *
 *   BCS_STOCK_TRANSFER_CTRL  ID (set by the database), FIN_ENTITY_FROM / FIN_ENTITY_TO (the chosen site's finance entity,
 *                            both, as before), SITE_CODE_FROM, SITE_CODE_TO, ACCT_CODE_RCP, CCTR_CODE_RCP, ACCT_CODE_PAY,
 *                            CCTR_CODE_PAY, STATUS 'A', CHG_ON, CHG_BY.
 *
 * As before: one row per site pair of the finance entity; rows are added and changed, not deleted.
 * Not carried over: the old grid saved without checking anything (a site could transfer to itself, accounts could be
 * blank or closed); its finance-entity picker only ever had the user's own entity.
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess, with eppHead + eppTaskFlow

const EPP_STC_PROC = 'stock_transfer_ctrl.php';
const EPP_STC_SCREEN = 'Stock Transfer Control';

function eppStcAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_STC_PROC, EPP_STC_SCREEN, null, $needEdit);
}

/** The chosen site's finance entity; stops when no site is chosen. */
function eppStcFinEntity(): string
{
    $site = eppTaskSite();
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }
    $r = multiRec("SELECT FIN_ENTITY FROM BCS_SITE WHERE SITE_CODE = :p_site", [':p_site' => $site]);
    $fe = trim((string)($r[0]['FIN_ENTITY'] ?? ''));
    if ($fe === '') {
        apiResponse(false, "The chosen company {$site} has no finance entity.", null, 400);
    }
    return $fe;
}

/** The choices: { sites, accounts, cctrs } as [{value, label}]. */
function eppStcOptions(string $fe): array
{
    $opts = fn($rows, $code) => array_map(fn($r) => [
        'value' => trim((string)$r[$code]),
        'label' => trim((string)$r[$code]) . (isset($r['DESCR']) && trim((string)$r['DESCR']) !== '' ? ' - ' . trim((string)$r['DESCR']) : ''),
    ], $rows ?: []);
    return [
        'sites'    => $opts(multiRec(
            "SELECT SITE_CODE, DESCR FROM BCS_SITE WHERE FIN_ENTITY = :p_fe ORDER BY SITE_CODE",
            [':p_fe' => $fe]
        ), 'SITE_CODE'),
        'accounts' => $opts(multiRec("SELECT ACCT_CODE, DESCR FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY ACCT_CODE"), 'ACCT_CODE'),
        'cctrs'    => $opts(multiRec("SELECT CCTR_CODE, DESCR FROM BCS_COSTCTR WHERE STATUS = 'A' ORDER BY CCTR_CODE"), 'CCTR_CODE'),
    ];
}

/** The finance entity's rows: [{ id, siteFrom, siteTo, acctRcp, acctRcpName, cctrRcp, cctrRcpName, acctPay, ..., changedOn, changedBy }]. */
function eppStcList(string $fe): array
{
    $name = fn($c) => trim((string)$c);
    return array_map(fn($r) => [
        'id'          => (string)$r['ID'],
        'code'        => (string)$r['ID'],
        'label'       => trim((string)$r['SITE_CODE_FROM']) . ' → ' . trim((string)$r['SITE_CODE_TO']),
        'siteFrom'    => trim((string)$r['SITE_CODE_FROM']),
        'siteTo'      => trim((string)$r['SITE_CODE_TO']),
        'acctRcp'     => trim((string)$r['ACCT_CODE_RCP']),
        'acctRcpName' => $name($r['ACCT_RCP_NAME']),
        'cctrRcp'     => trim((string)$r['CCTR_CODE_RCP']),
        'cctrRcpName' => $name($r['CCTR_RCP_NAME']),
        'acctPay'     => trim((string)$r['ACCT_CODE_PAY']),
        'acctPayName' => $name($r['ACCT_PAY_NAME']),
        'cctrPay'     => trim((string)$r['CCTR_CODE_PAY']),
        'cctrPayName' => $name($r['CCTR_PAY_NAME']),
        'changedOn'   => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy'   => trim((string)($r['BY_NAME'] ?? '')),
    ], multiRec(
        "SELECT C.ID, C.SITE_CODE_FROM, C.SITE_CODE_TO, C.ACCT_CODE_RCP, C.CCTR_CODE_RCP, C.ACCT_CODE_PAY, C.CCTR_CODE_PAY,
                (SELECT MAX(A.DESCR) FROM BCS_ACCOUNTS A WHERE A.ACCT_CODE = C.ACCT_CODE_RCP) AS ACCT_RCP_NAME,
                (SELECT MAX(A.DESCR) FROM BCS_ACCOUNTS A WHERE A.ACCT_CODE = C.ACCT_CODE_PAY) AS ACCT_PAY_NAME,
                (SELECT MAX(K.DESCR) FROM BCS_COSTCTR K WHERE K.CCTR_CODE = C.CCTR_CODE_RCP) AS CCTR_RCP_NAME,
                (SELECT MAX(K.DESCR) FROM BCS_COSTCTR K WHERE K.CCTR_CODE = C.CCTR_CODE_PAY) AS CCTR_PAY_NAME,
                TO_CHAR(C.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_ON_TXT, NVL(GET_EMP_NAME(C.CHG_BY), C.CHG_BY) AS BY_NAME
           FROM BCS_STOCK_TRANSFER_CTRL C
          WHERE C.FIN_ENTITY_FROM = :p_fe
          ORDER BY C.SITE_CODE_FROM, C.SITE_CODE_TO",
        [':p_fe' => $fe]
    ) ?: []);
}
