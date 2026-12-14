<?php
/*
 * Allocation Order: saves the header of a new order, or of a New one.
 * Request:  POST { id?, itemSer, custCode, dlvAddrId, remarks, gift (bool) }
 * Response: the order, as getAllocOrder.php's { order, lines, issues, sfm } + dlvAddrs
 *
 * The item series must be the site's (fixed once there are lines); the customer (optional) one of the site's, with
 * one of its addresses for delivery (set by itself when it has only one). The order date is today.
 */

require_once __DIR__ . "/allocOrderCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppAloAccess($empCode, true);
    $site = eppAdiSite();
    $id = trim((string)($data['id'] ?? ''));
    $ser = mb_strtoupper(trim((string)($data['itemSer'] ?? '')));
    $cust = mb_strtoupper(trim((string)($data['custCode'] ?? '')));
    $addr = trim((string)($data['dlvAddrId'] ?? ''));
    $remarks = mb_strtoupper(eppAdiText($data['remarks'] ?? ''));
    $gift = !empty($data['gift']) ? 'Y' : 'N';

    $old = $id !== '' ? eppAloEditable($id, $site) : null;
    if ($old && eppAloRawLines($id)) {
        $ser = trim((string)$old['ITEM_SER']); // its lines' items are of this series
    }

    $errors = [];
    if ($ser === '') {
        $errors['itemSer'] = "Please select the item series.";
    } elseif (!in_array($ser, array_column(eppAdiItemSeries($site), 'value'), true)) {
        $errors['itemSer'] = "{$ser} isn't an item series of {$site}.";
    }
    $addrs = [];
    if ($cust !== '') {
        if (!in_array($cust, array_column(eppAloCustomers($site), 'value'), true)) {
            $errors['custCode'] = "{$cust} isn't an active customer of {$site}.";
        } else {
            $addrs = eppAloCustAddrs($cust);
            if ($addr === '' && count($addrs) === 1) {
                $addr = $addrs[0]['value'];
            } elseif ($addr !== '' && !in_array($addr, array_column($addrs, 'value'), true)) {
                $errors['dlvAddrId'] = "Please select one of the customer's addresses.";
            }
        }
    } else {
        $addr = '';
    }
    if ($remarks === '') {
        $errors['remarks'] = "Please enter the remark.";
    } elseif (mb_strlen($remarks) > EPP_ALO_MAX['remarks']) {
        $errors['remarks'] = "The remark can be at most " . EPP_ALO_MAX['remarks'] . " characters.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $b = [
        ':p_ser' => $ser, ':p_cust' => $cust ?: null, ':p_addr' => $addr ?: null, ':p_rem' => $remarks, ':p_gift' => $gift,
        ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_site' => $site,
    ];
    if ($old) {
        eppAloLock($id);
        $b[':p_id'] = $id;
        eppTaskExec(
            "UPDATE BCS_ITEM_ORDER SET ITEM_SER = :p_ser, CUST_CODE = :p_cust, CUST_DLVADDR_ID = :p_addr, REMARKS = :p_rem,
                    GIFT_ITEM = :p_gift, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND SITE_CODE = :p_site AND NVL(TRIM(STATUS), 'N') = 'N'",
            $b
        );
        $msg = "Allocation order {$id} updated.";
    } else {
        $b[':p_new'] = '';
        eppTaskExec(
            "INSERT INTO BCS_ITEM_ORDER (ORD_DATE, CUST_CODE, SITE_CODE, ITEM_SER, REF_SER, REMARKS, GIFT_ITEM, STATUS,
                                         CUST_DLVADDR_ID, CHG_ON, CHG_BY)
             VALUES (TRUNC(SYSDATE), :p_cust, :p_site, :p_ser, '" . EPP_ALO_REF . "', :p_rem, :p_gift, 'N', :p_addr, SYSDATE, :p_by)
             RETURNING ID INTO :p_new",
            $b,
            [':p_new']
        );
        $id = trim((string)$b[':p_new']);
        $msg = "Allocation order {$id} saved. Now add its items.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppAloLoad($id) + ['dlvAddrs' => $addrs]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveAllocOrder: " . $e->getMessage());
    apiResponse(false, "Unable to save the allocation order. Please try again.", null, 500);
}
