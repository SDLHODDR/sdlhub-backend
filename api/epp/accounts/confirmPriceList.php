<?php
/*
 * Price List / Special Price List: Confirm - makes the Unconfirmed (N) slabs of the division's (and
 * category's) items Active. Base: only the items active at the user's sites, as the old page.
 * (The old pages' approval task was switched off; Confirm activates straight away.)
 * Request:  POST { kind: base|special, list, division, category }
 * Response: { confirmed }
 */

require_once __DIR__ . "/priceListCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$kind = eppPlKind($empCode, $data['kind'] ?? '');
if (!in_array($kind, ['base', 'special'], true)) {
    apiResponse(false, "Unknown price list screen.", null, 400);
}

try {
    $pl = eppPlList($empCode, $kind, $data['list'] ?? '')['value'];
    $division = eppItemText($data['division'] ?? '');
    if ($division === '') {
        apiResponse(false, "Please select the division.", null, 400, ['division' => "Please select the division."]);
    }
    $binds = [':p_pl' => $pl, ':p_div' => $division, ':p_cat' => eppItemText($data['category'] ?? ''),
              ':p_by' => eppAcBy($empCode, eppPlSizes()['BCS_PRICE_LIST_DETAILS']['CHG_BY'] ?? 10)];
    $siteCond = $kind === 'base' ? eppPlSiteFilter($empCode, 'S.SITE_CODE', $binds) . " AND S.STATUS = 'A'" : '1 = 1';
    $count = eppItemExec(
        "UPDATE BCS_PRICE_LIST_DETAILS D SET STATUS = 'A', CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE D.PRICE_LIST = :p_pl AND D.STATUS = 'N'
            AND D.ITEM_CODE IN (SELECT S.ITEM_CODE FROM BCS_SITE_ITEMS S JOIN BCS_ITEM I ON I.ITEM_CODE = S.ITEM_CODE
                                 WHERE {$siteCond} AND TRIM(I.PHY_ATTRIB_4) = :p_div
                                   AND (:p_cat IS NULL OR TRIM(I.PHY_ATTRIB_2) = :p_cat))",
        $binds
    );
    oci_commit($sql___func___con);
    apiResponse(true, $count ? "{$count} slab" . ($count === 1 ? '' : 's') . " confirmed." : "There were no unconfirmed slabs.", ['confirmed' => $count]);
} catch (Throwable $e) {
    eppAcFail($e, "confirmPriceList", "Unable to confirm. Please try again.");
}
