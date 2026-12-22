<?php
/*
 * EPP > Accounts > Transaction Setup > PDC (old pdc.php / pdc_sv.php): a customer's post-dated
 * cheques (BCS_CUST_PDC) at the chosen site. ID from its trigger.
 *
 * Customers: those set up for PDC at the site (BCS_SITE_CUSTOMER.PDC_APPL = 'Y').
 * A cheque is added as New (N); Send for Authorization makes the customer's new cheques at the
 * site pending (T) and raises the "pdc" task (one per customer and site); authorizing it makes
 * them Active (A), rejecting sends them back to New (common/eppTaskFlow.php). Active cheques are
 * used (C) by receipts, or cancelled (D) here. Sales Order authorization counts the Active ones.
 *
 * Changing a cheque makes it New again (as before), so it is authorized again. Only New cheques
 * are deleted; only Active ones are cancelled. A used cheque isn't changed.
 *
 * Changes to the old page:
 *   - a cheque awaiting authorization can't be changed, deleted or cancelled;
 *   - the same bank and cheque no can't be added twice for the customer on a change either;
 *   - Send for Authorization covers the customer's cheques at this site only (the old page
 *     took them at every site), and is offered whenever there are new cheques.
 */

require_once __DIR__ . "/tranSetupCommon.php";

const EPP_PDC_PROC = 'pdc.php';
const EPP_PDC_SCREEN = 'PDC';
const EPP_PDC_TASK = 'pdc';
const EPP_PDC_STATUS = ['N' => 'New', 'T' => 'Awaiting Authorization', 'A' => 'Active', 'C' => 'Used', 'D' => 'Cancelled'];
const EPP_PDC_TYPES = ['Y' => 'Security', 'W' => 'Written'];

/** 'edit' (the screen) or 'view' (the task only); stops otherwise. */
function eppPdcAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_PDC_PROC, EPP_PDC_SCREEN, EPP_PDC_TASK, $needEdit);
}

/** The site's PDC customers: [{value, label}]. */
function eppPdcCustomers(string $site): array
{
    return eppItemOpts(multiRec(
        "SELECT C.CUST_CODE AS V, C.CUST_NAME AS D FROM BCS_CUSTOMER C
           JOIN BCS_SITE_CUSTOMER S ON S.CUST_CODE = C.CUST_CODE
          WHERE S.PDC_APPL = 'Y' AND S.SITE_CODE = :p_site
          ORDER BY C.CUST_NAME, C.CUST_CODE",
        [':p_site' => $site]
    ));
}

/** A customer's cheques at a site: [{id, date, bank, branch, acctNo, ifsc, chequeNo, type, typeText, status, statusText}]. */
function eppPdcCheques(string $cust, string $site): array
{
    return array_map('eppPdcRow', multiRec(
        "SELECT ID, CUST_CODE, SITE_CODE, TO_CHAR(ASON_DATE, 'YYYY-MM-DD') AS DT, BANK_NAME, BRANCH_NAME, ACCT_NO, IFSC_NO, REF_NO, SEC_FLAG, STATUS
           FROM BCS_CUST_PDC WHERE CUST_CODE = :p_cust AND SITE_CODE = :p_site ORDER BY ID",
        [':p_cust' => $cust, ':p_site' => $site]
    ) ?: []);
}

function eppPdcRow(array $r): array
{
    $status = trim((string)$r['STATUS']);
    $type = trim((string)($r['SEC_FLAG'] ?? ''));
    return [
        'id'         => (string)$r['ID'],
        'date'       => (string)($r['DT'] ?? ''),
        'bank'       => trim((string)$r['BANK_NAME']),
        'branch'     => trim((string)($r['BRANCH_NAME'] ?? '')),
        'acctNo'     => trim((string)($r['ACCT_NO'] ?? '')),
        'ifsc'       => trim((string)($r['IFSC_NO'] ?? '')),
        'chequeNo'   => trim((string)$r['REF_NO']),
        'type'       => $type,
        'typeText'   => EPP_PDC_TYPES[$type] ?? '',
        'status'     => $status,
        'statusText' => EPP_PDC_STATUS[$status] ?? $status,
    ];
}

/** What the screen shows for a customer at a site. */
function eppPdcView(string $cust, string $site): array
{
    $cheques = eppPdcCheques($cust, $site);
    $last = $cheques ? end($cheques) : null;
    $count = fn($s) => count(array_filter($cheques, fn($c) => $c['status'] === $s));
    return [
        'cust'     => $cust,
        'custName' => trim((string)(multiRec("SELECT CUST_NAME FROM BCS_CUSTOMER WHERE CUST_CODE = :p_c", [':p_c' => $cust])[0]['CUST_NAME'] ?? '')),
        'site'     => $site,
        'cheques'  => $cheques,
        // The bank details of the latest cheque, to start a new one with (as before).
        'last'     => $last ? ['bank' => $last['bank'], 'branch' => $last['branch'], 'acctNo' => $last['acctNo'], 'ifsc' => $last['ifsc']] : null,
        'newCount' => $count('N'),
        'pending'  => $count('T'),
    ];
}

/** A PDC task for the approval screen: [task, customer, site]; stops when it isn't one this user may see. */
function eppPdcTask(string $taskId, string $empCode): array
{
    $task = eppTaskLoad($taskId, $empCode);
    if (!$task || $task['group'] !== EPP_PDC_TASK) {
        apiResponse(false, "This task doesn't exist.", null, 404);
    }
    if (!eppTaskHasProfile($task['taskTypeId'], $empCode) && mb_strtoupper($task['createdBy']) !== mb_strtoupper($empCode)) {
        apiResponse(false, "This task isn't yours to see.", null, 403);
    }
    return [$task, $task['tranCode'], $task['site']];
}
