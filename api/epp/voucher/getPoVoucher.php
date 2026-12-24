<?php
/*
 * Voucher > Purchase Voucher (old po_voucher.php, see poVoucherCommon.php): the page.
 * Request:  GET [id]               -> the page (with the voucher when id is given)
 *           GET ?supp=             -> { info: {crTerm, paidTillDate, msme} } of a supplier
 *           GET ?grn=              -> { grn } a GRN of the site with its items (old po_vouch_details.php)
 */

require_once __DIR__ . "/poVoucherCommon.php";

try {
    $access = eppPvAccess($empCode);
    $ctx = eppVchContext();
    if (isset($_GET['supp'])) {
        $supp = eppItemText($_GET['supp']);
        apiResponse(true, "", ['info' => $supp === '' ? null : eppMvPartyInfo('S', $supp, $ctx)]);
    }
    if (isset($_GET['grn'])) {
        $grn = eppPvGrnDetail(eppItemText($_GET['grn']), $ctx['site']);
        if (!$grn) {
            apiResponse(false, "This GRN isn't one of {$ctx['site']}'s.", null, 404);
        }
        apiResponse(true, "", ['grn' => $grn]);
    }
    $id = eppItemText($_GET['id'] ?? '');
    $page = eppPvPage($ctx, $access, $id);
    if ($id !== '' && !$page['voucher']) {
        apiResponse(false, EPP_PV_NAME . " {$id} isn't one of {$ctx['site']}'s.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getPoVoucher", "Unable to load the purchase vouchers.");
}
