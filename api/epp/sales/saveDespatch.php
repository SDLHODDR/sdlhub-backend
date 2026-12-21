<?php
/*
 * SO Despatch: saves the Sale Order Dispatch tab of a new despatch, or of a New one.
 * Request:  POST { id?, soNo, invFlag (INVOICE | PROFORMA), itypCode, remarks, dlvGstNo, dlvAdd1-3, dlvCity, dlvState, dlvPin,
 *                  dlvEmail, dlvTele1-3 }
 * Response: the despatch, as getDespatch.php's { desp, summary, declarations }
 *
 * As the old page: a new despatch is dated today (within the EPP year) and the date isn't changed later; it is numbered by
 * the order's category (SO/SP SI, MO MI, ZO ZI, EO EI, BO BI, TO TI) or PR for a proforma, with the site's default
 * S-INV declarations. A proforma can be turned into an invoice (it takes its invoice number, given once), not the other
 * way round. Not carried over: changing the sale order of a despatch that has lines (the old page de-allocated and
 * dropped them); clear the details first. Saves are refused while e-invoice tasks of this company older than 5 days
 * are open.
 */

require_once __DIR__ . "/despCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSdpAccess($empCode, true);
    $site = eppPoSite();
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $up = fn($k) => mb_strtoupper(eppSoT($data[$k] ?? ''));

    if (eppSdpEInvPending($site)) {
        apiResponse(false, "E-invoices of {$site} older than 5 days are still pending. Please complete them before saving a despatch.", null, 409);
    }
    $old = $id !== '' ? eppSdpEditable($id, $site) : null;
    $lines = $old ? eppSdpLineCount($id) : 0;

    $v = [
        'soNo' => $up('soNo'), 'invFlag' => $up('invFlag') === 'PROFORMA' ? 'PROFORMA' : 'INVOICE', 'itypCode' => $up('itypCode'),
        'remarks' => $up('remarks'), 'dlvGstNo' => $up('dlvGstNo'),
    ];
    $addr = [];
    foreach (['Add1', 'Add2', 'Add3', 'City', 'Pin', 'Tele1', 'Tele2', 'Tele3', 'State'] as $f) {
        $addr["dlv{$f}"] = $up("dlv{$f}");
    }
    $addr['dlvEmail'] = trim((string)($data['dlvEmail'] ?? ''));

    $errors = [];
    if ($old && $lines > 0 && $v['soNo'] !== eppSoT($old['SORD_NO'])) {
        $errors['soNo'] = "This despatch has details; its sale order can't be changed.";
    }
    $info = $v['soNo'] !== '' ? eppSdpOrderInfo($v['soNo'], $site) : null;
    if ($v['soNo'] === '') {
        $errors['soNo'] = "Please select the sale order.";
    } elseif (!$info || (!$info['open'] && (!$old || $v['soNo'] !== eppSoT($old['SORD_NO'])))) {
        $errors['soNo'] = "Please select an authorized, open sale order of this company.";
    }
    $date = $old ? (string)$old['DESP_ISO'] : eppSdpToday();
    if (!$old && $date === '') {
        $errors['despDate'] = "Today isn't in the EPP year chosen; a despatch can't be made in it.";
    } elseif ($info && $date !== '' && $date < $info['soDate']) {
        $errors['despDate'] = "The despatch date can't be before the sale order date.";
    }
    $wasProforma = $old && eppSdpIsProforma($old);
    if ($old && !$wasProforma && $v['invFlag'] === 'PROFORMA') {
        $errors['invFlag'] = "An invoice can't be turned into a proforma.";
    }
    if (!in_array($v['itypCode'], array_column(eppSdpInvTypes(), 'value'), true)) {
        $errors['itypCode'] = "Please select the invoice type.";
    }
    if ($addr['dlvAdd1'] === '') {
        $errors['dlvAdd1'] = "Please enter the delivery address.";
    }
    if ($addr['dlvCity'] === '') {
        $errors['dlvCity'] = "Please enter the delivery city.";
    }
    if ($addr['dlvTele1'] === '') {
        $errors['dlvTele1'] = "Please enter the delivery telephone.";
    }
    if ($addr['dlvState'] !== '' && !in_array($addr['dlvState'], array_column(eppSoStates(), 'value'), true)) {
        $errors['dlvState'] = "Please select a valid state.";
    }
    if ($addr['dlvEmail'] !== '' && !filter_var($addr['dlvEmail'], FILTER_VALIDATE_EMAIL)) {
        $errors['dlvEmail'] = "Please enter a valid email address.";
    }
    $cols = [
        'remarks' => 'REMARKS', 'dlvGstNo' => 'DLV_GST_NO', 'dlvAdd1' => 'DLV_ADD1', 'dlvAdd2' => 'DLV_ADD2', 'dlvAdd3' => 'DLV_ADD3',
        'dlvCity' => 'DLV_CITY', 'dlvPin' => 'DLV_PIN', 'dlvEmail' => 'DLV_EMAIL', 'dlvTele1' => 'DLV_TELE1', 'dlvTele2' => 'DLV_TELE2',
        'dlvTele3' => 'DLV_TELE3',
    ];
    $all = $v + $addr;
    foreach ($cols as $k => $c) {
        $max = eppSdpSize('BCS_SO_DESPATCH', $c, 0);
        if ($max > 0 && mb_strlen((string)$all[$k]) > $max && !isset($errors[$k])) {
            $errors[$k] = "At most {$max} characters.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $proforma = $v['invFlag'] === 'PROFORMA';
    $by = eppSoBy($empCode);
    [, $curr, $rt] = eppSoFin($site);
    $nul = fn($x) => $x === '' ? null : $x;
    $b = [
        ':p_so' => $v['soNo'], ':p_sdate' => $info['soDate'], ':p_cust' => $info['custCode'], ':p_dlv' => $info['dlvCust'],
        ':p_ityp' => $v['itypCode'], ':p_rem' => $nul($v['remarks']), ':p_gst' => $nul($info['gstNo']), ':p_dgst' => $nul($v['dlvGstNo']),
        ':p_ref' => eppSdpRefDate($date), ':p_by' => $by, ':p_cnt' => $nul($info['dlvCountry']),
    ];
    $set = [];
    $i = 0;
    $map = [
        'DLV_ADD1' => 'dlvAdd1', 'DLV_ADD2' => 'dlvAdd2', 'DLV_ADD3' => 'dlvAdd3', 'DLV_CITY' => 'dlvCity', 'STATE_CODE_DLV' => 'dlvState',
        'DLV_PIN' => 'dlvPin', 'DLV_EMAIL' => 'dlvEmail', 'DLV_TELE1' => 'dlvTele1', 'DLV_TELE2' => 'dlvTele2', 'DLV_TELE3' => 'dlvTele3',
    ];
    foreach ($map as $col => $k) {
        $b[":p_a{$i}"] = $nul((string)$addr[$k]);
        $set[$col] = ":p_a{$i}";
        $i++;
    }

    if (!$old) {
        $ref = eppSdpSeries($info['orderCat'], $proforma);
        $newId = eppSdpNewId($site, $ref);
        if ($newId === '') {
            apiResponse(false, eppSdpSeriesMissing($site, $ref), null, 409);
        }
        $b += [
            ':p_id' => $newId, ':p_date' => $date, ':p_site' => $site, ':p_curr' => $nul($curr), ':p_rt' => $rt ?: '1',
            ':p_pf' => $proforma ? 'Y' : null,
        ];
        $num = fn($x) => eppItemNumSql($x);
        eppTaskExec(
            "INSERT INTO BCS_SO_DESPATCH (DESP_ID, DESP_DATE, SITE_CODE, SORD_NO, SORD_DATE, CUST_CODE, CUST_CODE_DLV, EFF_DATE,
                                          " . implode(', ', array_keys($set)) . ", COUNT_CODE_DLV, LR_DATE, GP_DATE, GR_DATE, REF_DATE, REMARKS,
                                          CONFIRMED, STATUS, CURR_CODE, EXCH_RATE, TOT_VALUE, CHG_ON, CHG_BY, ITYP_CODE, GST_NO, DLV_GST_NO,
                                          PROFORMA_FLAG, PROFORMA_NO, INVOICE_NO)
             VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_so, TO_DATE(:p_sdate, 'YYYY-MM-DD'), :p_cust, :p_dlv,
                     TO_DATE(:p_date, 'YYYY-MM-DD'), " . implode(', ', array_values($set)) . ", :p_cnt, SYSDATE, SYSDATE, SYSDATE,
                     TO_DATE(:p_ref, 'YYYY-MM-DD'), :p_rem, 'N', 'N', :p_curr, {$num(':p_rt')}, 0, SYSDATE, :p_by, :p_ityp, :p_gst, :p_dgst,
                     :p_pf, CASE WHEN :p_pf = 'Y' THEN :p_id END, CASE WHEN :p_pf = 'Y' THEN NULL ELSE :p_id END)",
            $b
        );
        $db = [':p_id' => $newId, ':p_site' => $site];
        eppTaskExec(
            "INSERT INTO BCS_TRAN_DECLARATION (TRAN_ID, DESCR, DECL_ID)
             SELECT :p_id, DESCR, ID FROM BCS_SITE_DECLARATION
              WHERE STATUS = 'A' AND DEFAULT_PRINT = 'Y' AND SITE_CODE = :p_site AND TRAN_REF = 'S-INV'",
            $db
        );
        oci_commit($sql___func___con);
        apiResponse(true, "Despatch {$newId} saved.", eppSdpLoad($newId, true));
    }

    eppSdpLock($id);
    $b[':p_id'] = $id;
    $assign = implode(', ', array_map(fn($c, $p) => "{$c} = {$p}", array_keys($set), array_values($set)));
    eppTaskExec(
        "UPDATE BCS_SO_DESPATCH
            SET SORD_NO = :p_so, SORD_DATE = TO_DATE(:p_sdate, 'YYYY-MM-DD'), CUST_CODE = :p_cust, CUST_CODE_DLV = :p_dlv, {$assign},
                COUNT_CODE_DLV = :p_cnt, REF_DATE = TO_DATE(:p_ref, 'YYYY-MM-DD'), REMARKS = :p_rem, ITYP_CODE = :p_ityp, GST_NO = :p_gst,
                DLV_GST_NO = :p_dgst, CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE DESP_ID = :p_id",
        $b
    );
    $final = $id;
    if ($wasProforma && !$proforma) {
        // The proforma becomes an invoice: its invoice number (given once), or a new one of the order's series.
        $final = eppSoT($old['INVOICE_NO']);
        if ($final === '') {
            $ref = eppSdpSeries($info['orderCat'], false);
            $final = eppSdpNewId($site, $ref);
            if ($final === '') {
                oci_rollback($sql___func___con);
                apiResponse(false, eppSdpSeriesMissing($site, $ref), null, 409);
            }
        }
        if ($final !== $id) {
            eppSdpRename($id, $final, "INVOICE_NO = :p_inv, PROFORMA_FLAG = NULL", [':p_inv' => $final]);
        } else {
            $fb = [':p_id' => $id];
            eppTaskExec("UPDATE BCS_SO_DESPATCH SET PROFORMA_FLAG = NULL WHERE DESP_ID = :p_id", $fb);
        }
    }
    oci_commit($sql___func___con);
    apiResponse(true, $final !== $id ? "Proforma {$id} turned into invoice {$final}." : "Despatch {$id} saved.", eppSdpLoad($final, true));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveDespatch: " . $e->getMessage());
    apiResponse(false, "Unable to save the despatch. Please try again.", null, 500);
}
