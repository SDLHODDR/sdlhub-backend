<?php
/*
 * Allocation Order: the pickers and one order.
 * Request:  GET [?id=<order ID>][&task=<task ID>]   (task: opened from its "item_issue" task)
 * Response: { canEdit, canIssue, site, today, itemSeries, customers, orders, sizes, dlvAddrs, order|null, lines, issues, sfm }
 *   order:    { id, site, date, itemSer, itemSerName, custCode, custName, dlvAddrId, remarks, gift, madeBy, status, statusText }
 *   lines:    [{ id, empCode, empName, itemCode, descr, unit, remarks, quantity, issued, pending, remaining, lrNo, lrDate,
 *                divsn, address, notInSfm }]
 *   issues:   [{ id, date, refNo, amount, qty, madeBy }]
 *   sfm:      { checked (false: TeamSDL couldn't be read), missing: [item codes not in SFM's item master] }
 *   canIssue: from the task, and this user may issue it now (allocate, confirm, close, reject)
 */

require_once __DIR__ . "/allocOrderCommon.php";

try {
    $access = eppAloAccess($empCode);
    $site = eppTaskSite();
    $id = trim((string)($_GET['id'] ?? ''));
    $taskId = trim((string)($_GET['task'] ?? ''));
    $fromTask = $taskId !== '';

    $loaded = null;
    $canIssue = false;
    if ($fromTask) {
        $task = eppTaskLoad($taskId, $empCode);
        if (!$task || $task['group'] !== EPP_ALO_TASK || $task['tranCode'] !== $id) {
            apiResponse(false, "This task isn't for allocation order {$id}.", null, 404);
        }
        $loaded = eppAloLoad($id);
        if (!$loaded) {
            apiResponse(false, "Allocation order {$id} no longer exists.", null, 404);
        }
        $canIssue = $task['status'] === 'O' && $task['canDecide'] && $loaded['order']['status'] === 'T'
            && $loaded['order']['site'] === $site;
    } elseif ($id !== '') {
        $loaded = eppAloLoad($id);
        if (!$loaded || $loaded['order']['site'] !== $site) {
            apiResponse(false, "Allocation order {$id} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to " . EPP_ALO_SCREEN . ".", null, 403);
    }

    $canEdit = $access === 'edit' && !$fromTask && $site !== '';
    $order = $loaded['order'] ?? null;
    apiResponse(true, "OK", [
        'canEdit'    => $canEdit,
        'canIssue'   => $canIssue,
        'site'       => $site,
        'today'      => date('Y-m-d'),
        'itemSeries' => $canEdit ? eppAdiItemSeries($site) : [],
        'customers'  => $canEdit ? eppAloCustomers($site) : [],
        'orders'     => $canEdit ? eppAloList($site) : [],
        'dlvAddrs'   => $order && $order['custCode'] !== '' ? eppAloCustAddrs($order['custCode']) : [],
        'sizes'      => EPP_ALO_MAX,
        'order'      => $order,
        'lines'      => $loaded['lines'] ?? [],
        'issues'     => $loaded['issues'] ?? [],
        'sfm'        => $loaded['sfm'] ?? ['checked' => true, 'missing' => []],
    ]);
} catch (Throwable $e) {
    error_log("getAllocOrder: " . $e->getMessage());
    apiResponse(false, "Unable to load the allocation order. Please try again.", null, 500);
}
