<?php
/*
 * Adjustment Issue: saves the header of a new adjustment, or of a New one.
 * Request:  POST { type?: I|R, tranId?, tranDate, itemSer, remarks }
 * Response: the adjustment, as getAdjIssue.php's { adj, lines }
 *
 * A new adjustment's number comes from utility_proc.get_tranId(site, year, 'AI') (as before).
 * The date must be in the chosen year and not after today; the item series can't change once it has lines
 * (nor the date: the lines' stock is of that date).
 */

require_once __DIR__ . "/adjIssueCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $type = eppAdiType($data['type'] ?? 'I');
    $t = EPP_ADJ_TYPES[$type];
    eppAdiAccess($empCode, true, $type);
    $site = eppAdiSite();
    [$year, $fr, $to] = eppAdiYear();
    $id = mb_strtoupper(trim((string)($data['tranId'] ?? '')));
    $date = eppAdiDate($data['tranDate'] ?? '');
    $itemSer = mb_strtoupper(eppAdiText($data['itemSer'] ?? ''));
    $remarks = mb_strtoupper(eppAdiText($data['remarks'] ?? ''));

    $old = $id !== '' ? eppAdiEditable($id, $site, $type) : null;
    $hasLines = $old && eppAdiRawLines($id);
    if ($hasLines) {
        // Fixed once there are lines: they are of this series, with the stock of this date.
        $itemSer = trim((string)$old['ITEM_SER']);
        $date = (string)$old['DT_ISO'];
    }

    $errors = [];
    if ($date === '') {
        $errors['tranDate'] = "Please enter the date.";
    } elseif (!$hasLines && (($fr !== '' && $date < $fr) || ($to !== '' && $date > $to))) {
        $errors['tranDate'] = "The date must be in the chosen year.";
    } elseif (!$hasLines && $date > date('Y-m-d')) {
        $errors['tranDate'] = "The date can't be in the future.";
    }
    if ($itemSer === '') {
        $errors['itemSer'] = "Please select the item series.";
    } elseif (!$hasLines && !in_array($itemSer, array_column(eppAdiItemSeries($site), 'value'), true)) {
        $errors['itemSer'] = "Please select an item series of this company.";
    }
    if ($remarks === '') {
        $errors['remarks'] = "Please enter the remark.";
    } elseif (mb_strlen($remarks) > EPP_ADI_REMARKS_MAX) {
        $errors['remarks'] = "The remark can be at most " . EPP_ADI_REMARKS_MAX . " characters.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    if ($old) {
        eppAdiLock($id);
        $b = [':p_dt' => $date, ':p_ser' => $itemSer, ':p_rem' => $remarks, ':p_by' => $by, ':p_id' => $id, ':p_site' => $site, ':p_type' => $type];
        eppTaskExec(
            "UPDATE BCS_ADJ_ISSUE_RECEIPT SET TRAN_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), ITEM_SER = :p_ser, REMARKS = :p_rem,
                    CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND TRAN_TYPE = :p_type AND NVL(TRIM(CONFIRMED), 'N') = 'N'",
            $b
        );
        $msg = "{$t['screen']} {$id} updated.";
    } else {
        if ($year === '') {
            apiResponse(false, "Please choose the EPP year first.", null, 400);
        }
        $n = multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, :p_ser) AS NO FROM DUAL", [':p_site' => $site, ':p_yr' => $year, ':p_ser' => $t['series']]);
        $id = trim((string)($n[0]['NO'] ?? ''));
        if ($id === '') {
            error_log("saveAdjIssue: utility_proc.get_tranId('{$site}', '{$year}', '{$t['series']}') returned no number");
            apiResponse(false, "Unable to generate the {$t['noun']} number for {$site} (transaction series {$t['series']}). "
                . "Please check its number series set-up.", null, 500);
        }
        $b = [':p_id' => $id, ':p_dt' => $date, ':p_type' => $type, ':p_site' => $site, ':p_ser' => $itemSer, ':p_rem' => $remarks, ':p_by' => $by];
        eppTaskExec(
            "INSERT INTO BCS_ADJ_ISSUE_RECEIPT (TRAN_ID, TRAN_DATE, TRAN_TYPE, SITE_CODE, ITEM_SER, REAS_CODE, REMARKS, CONFIRMED,
                                                CONF_DATE, CHG_ON, CHG_BY, TASK_ID)
             VALUES (:p_id, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_type, :p_site, :p_ser, NULL, :p_rem, 'N', NULL, SYSDATE, :p_by, NULL)",
            $b
        );
        $msg = "{$t['screen']} {$id} saved. Now add its items.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppAdiLoad($id, $type));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveAdjIssue: " . $e->getMessage());
    apiResponse(false, "Unable to save the adjustment. Please try again.", null, 500);
}
