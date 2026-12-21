<?php
/*
 * SO Despatch: data the form loads as it is filled.
 *   GET ?kind=order&so=                          what the sale order fills in (bill-to, deliver-to, category) -> {soNo, soDate, ...}
 *   GET ?kind=states                             states for the deliver-to address          -> [{value, label}]
 *   GET ?kind=details&id=                        the Dispatch Details tab: order lines and their lots / bins -> {lines}
 *   GET ?kind=preview&id=&sodet=&lot=&qty=&rate=&clg=   one lot's scheme discount and tax  -> {schemeDisc, taxAmt, total, error}
 *   GET ?kind=month&month=YYYY-MM                the site's despatches of a month (list)    -> [...]
 *   GET ?kind=all                                the site's despatches of the EPP year (table view) -> [...]
 *   GET ?kind=picklist&id=                       Show Pick List: the lots to pick (rate: the clearing price list's) -> {head, rows}
 *
 * details and preview call store and tax procedures that write work rows; both are rolled back.
 */

require_once __DIR__ . "/despCommon.php";

try {
    $kind = (string)($_GET['kind'] ?? '');
    $site = eppTaskSite();
    $up = fn($k) => mb_strtoupper(trim((string)($_GET[$k] ?? '')));

    if ($kind === 'picklist') {
        eppSdpAccess($empCode);
        $d = eppSdpRow($up('id'));
        if (!$d || (eppSoT($d['SITE_CODE']) !== $site && ($_GET['task'] ?? '') !== '1')) {
            apiResponse(false, "This despatch wasn't found for the chosen company.", null, 404);
        }
        $plc = eppSoT($d['PRICE_LIST_CLG']);
        $rows = array_map(fn($r) => [
            'itemCode' => eppSoT($r['ITEM_CODE']), 'descr' => eppSoT($r['DESCR']), 'unit' => eppSoT($r['UNIT']),
            'lotNo' => eppSoT($r['LOT_NO']), 'binNo' => eppSoT($r['BIN_NO']),
            'qty' => number_format((float)eppPoNumText($r['QTY']), 3, '.', ''),
            'rate' => number_format(eppSdpLotPrice($plc, eppSoT($r['ITEM_CODE']), eppSoT($r['LOT_NO'])), 3, '.', ''),
        ], multiRec(
            "SELECT A.ITEM_CODE, B.DESCR, B.UNIT, A.LOT_NO, A.BIN_NO, " . eppSdpNumSql('A.QUANTITY') . " AS QTY
               FROM BCS_DESPATCH_DETAILS A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
              WHERE A.DESP_ID = :p_id ORDER BY A.ID",
            [':p_id' => eppSoT($d['DESP_ID'])]
        ) ?: []);
        $addr = implode(' ', array_filter([eppSoT($d['DLV_ADD1']), eppSoT($d['DLV_ADD2']), eppSoT($d['DLV_ADD3'])]));
        apiResponse(true, "OK", [
            'head' => [
                'despId' => eppSoT($d['DESP_ID']), 'despDate' => (string)$d['DESP_ISO'], 'site' => eppSoT($d['SITE_CODE']),
                'soNo' => eppSoT($d['SORD_NO']), 'customer' => eppSoT($d['CUST_CODE']) . ' - ' . eppSoT($d['CUST_NAME']),
                'address' => trim($addr . ' ' . eppSoT($d['DLV_CITY']) . (eppSoT($d['DLV_PIN']) !== '' ? ', ' . eppSoT($d['DLV_PIN']) : '')),
                'phone' => implode(', ', array_filter([eppSoT($d['DLV_TELE1']), eppSoT($d['DLV_TELE2']), eppSoT($d['DLV_TELE3'])])),
            ],
            'rows' => $rows,
        ]);
    }
    if ($kind === 'all' || $kind === 'month') {
        eppSdpAccess($empCode);
        if ($kind === 'all') {
            apiResponse(true, "OK", eppSdpYearList($site));
        }
        $m = trim((string)($_GET['month'] ?? ''));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Please choose a valid month.", null, 400);
        }
        apiResponse(true, "OK", eppSdpMonth($site, $m));
    }

    eppSdpAccess($empCode, true);
    if ($kind === 'order') {
        $info = eppSdpOrderInfo($up('so'), $site);
        if (!$info || !$info['open']) {
            apiResponse(false, "Please select an authorized, open sale order of this company.", null, 400);
        }
        apiResponse(true, "OK", $info);
    }
    if ($kind === 'states') {
        apiResponse(true, "OK", eppSoStates());
    }
    if ($kind === 'details' || $kind === 'preview') {
        $d = eppSdpEditable($up('id'), $site);
        try {
            if ($kind === 'details') {
                $lines = eppSdpDetails($d, true, true);
                oci_rollback($sql___func___con);
                apiResponse(true, "OK", ['lines' => $lines]);
            }
            $sodet = trim((string)($_GET['sodet'] ?? ''));
            $lot = trim((string)($_GET['lot'] ?? ''));
            $line = null;
            foreach (eppSdpDetails($d, false, false) as $l) {
                if ($l['sodetId'] === $sodet) {
                    $line = $l;
                }
            }
            if (!$line) {
                oci_rollback($sql___func___con);
                apiResponse(false, "This item is no longer on the sale order.", null, 400);
            }
            $num = fn($k) => is_numeric($_GET[$k] ?? null) ? (float)$_GET[$k] : 0.0;
            $p = eppSdpPreview($d, $line, $lot, max(0.0, round($num('qty'), 3)), $num('rate'), $num('clg'));
            oci_rollback($sql___func___con);
            apiResponse(true, "OK", [
                'schemeDisc' => eppSdpMoney($p['schemeDisc']), 'taxAmt' => eppSdpMoney($p['taxAmt']),
                'total' => eppSdpMoney($p['total']), 'error' => $p['error'],
            ]);
        } catch (Throwable $e) {
            oci_rollback($sql___func___con);
            throw $e;
        }
    }
    apiResponse(false, "Unknown request.", null, 400);
} catch (Throwable $e) {
    error_log("getDespOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the data. Please try again.", null, 500);
}
