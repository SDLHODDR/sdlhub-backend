<?php
/*
 * Stock Transfer - Site: saves the header of a new transfer, or of a New one.
 * Request:  POST { tranId?, tranDate, siteTo, remarks }
 * Response: the transfer, as getStockTrf.php's { adj, lines }
 *
 * The site from is the chosen site; the site to must have a Stock Transfer Control row from it, whose payment / receipt
 * accounts become the transfer's. A new transfer's number comes from utility_proc.get_tranId(site, year, 'ST').
 * The date must be in the chosen year and not after today; the date and site to can't change once it has lines.
 */

require_once __DIR__ . "/stockTrfCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppStfAccess($empCode, true);
    $site = eppAdiSite();
    [$year, $fr, $to] = eppAdiYear();
    $id = mb_strtoupper(trim((string)($data['tranId'] ?? '')));
    $date = eppAdiDate($data['tranDate'] ?? '');
    $siteTo = mb_strtoupper(trim((string)($data['siteTo'] ?? '')));
    $remarks = mb_strtoupper(eppAdiText($data['remarks'] ?? ''));

    $old = $id !== '' ? eppStfEditable($id, $site) : null;
    $hasLines = $old && eppStfRawLines($id);
    if ($hasLines) {
        // Fixed once there are lines: their stock is of this date, their items the site to's.
        $date = (string)$old['DT_ISO'];
        $siteTo = trim((string)$old['SITE_CODE_TO']);
    }

    $errors = [];
    if ($date === '') {
        $errors['tranDate'] = "Please enter the date.";
    } elseif (!$hasLines && (($fr !== '' && $date < $fr) || ($to !== '' && $date > $to))) {
        $errors['tranDate'] = "The date must be in the chosen year.";
    } elseif (!$hasLines && $date > date('Y-m-d')) {
        $errors['tranDate'] = "The date can't be in the future.";
    }
    $target = null;
    foreach (eppStfTargets($site) as $t) {
        if ($t['value'] === $siteTo) {
            $target = $t;
        }
    }
    if ($siteTo === '') {
        $errors['siteTo'] = "Please select the site to.";
    } elseif (!$target) {
        $errors['siteTo'] = "{$site} → {$siteTo} isn't set up in Stock Transfer Control.";
    } elseif ($target['acctFrom'] === '' || $target['acctTo'] === '') {
        $errors['siteTo'] = "Stock Transfer Control {$site} → {$siteTo} has no payment / receipt account.";
    }
    if ($remarks === '') {
        $errors['remarks'] = "Please enter the remarks.";
    } elseif (mb_strlen($remarks) > EPP_STF_REMARKS_MAX) {
        $errors['remarks'] = "The remarks can be at most " . EPP_STF_REMARKS_MAX . " characters.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $fe = eppStfFinEntity($site);
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $b = [
        ':p_dt' => $date, ':p_to' => $siteTo, ':p_af' => $target['acctFrom'], ':p_cf' => $target['cctrFrom'] ?: null,
        ':p_at' => $target['acctTo'], ':p_ct' => $target['cctrTo'] ?: null, ':p_rem' => $remarks, ':p_by' => $by,
    ];
    if ($old) {
        eppStfLock($id);
        $b += [':p_id' => $id, ':p_site' => $site];
        eppTaskExec(
            "UPDATE BCS_STOCK_TRANSFER SET TRAN_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), SITE_CODE_TO = :p_to, ACCT_CODE_FROM = :p_af,
                    CCTR_CODE_FROM = :p_cf, ACCT_CODE_TO = :p_at, CCTR_CODE_TO = :p_ct, REMARKS = :p_rem, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_ID = :p_id AND SITE_CODE_FROM = :p_site AND NVL(TRIM(CONFIRMED), 'N') = 'N'",
            $b
        );
        $msg = "Stock transfer {$id} updated.";
    } else {
        if ($year === '') {
            apiResponse(false, "Please choose the EPP year first.", null, 400);
        }
        $n = multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, :p_ser) AS NO FROM DUAL",
            [':p_site' => $site, ':p_yr' => $year, ':p_ser' => EPP_STF_SERIES]);
        $id = trim((string)($n[0]['NO'] ?? ''));
        if ($id === '') {
            error_log("saveStockTrf: utility_proc.get_tranId('{$site}', '{$year}', '" . EPP_STF_SERIES . "') returned no number");
            apiResponse(false, "Unable to generate the stock transfer number for {$site} (transaction series " . EPP_STF_SERIES
                . "). Please check its number series set-up.", null, 500);
        }
        $b += [':p_id' => $id, ':p_fe' => $fe, ':p_site' => $site];
        eppTaskExec(
            "INSERT INTO BCS_STOCK_TRANSFER (TRAN_ID, FIN_ENTITY_FROM, FIN_ENTITY_TO, TRAN_DATE, SITE_CODE_FROM, SITE_CODE_TO,
                                             ACCT_CODE_FROM, CCTR_CODE_FROM, ACCT_CODE_TO, CCTR_CODE_TO, REMARKS, TRAN_TYPE, CONFIRMED,
                                             NET_AMT, CHG_ON, CHG_BY)
             VALUES (:p_id, :p_fe, :p_fe, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_site, :p_to, :p_af, :p_cf, :p_at, :p_ct, :p_rem, 'F', 'N',
                     0, SYSDATE, :p_by)",
            $b
        );
        $msg = "Stock transfer {$id} saved. Now add its items.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppStfLoad($id));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveStockTrf: " . $e->getMessage());
    apiResponse(false, "Unable to save the stock transfer. Please try again.", null, 500);
}
