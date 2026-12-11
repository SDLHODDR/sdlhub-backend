<?php
/*
 * Consumption Order: saves the header of a new order, or of a New one.
 * Request:  POST { consOrder?, orderDate, itemSer, remarks }
 * Response: the order, as getConsOrder.php's { order, lines }
 *
 * A new order's number comes from utility_proc.get_tranId(site, year, 'CO') (as before); its type 'C', its currency
 * the company's (with its standard exchange rate), its department and employee the user's.
 * The order date must be in the chosen year and not after today; the item series can't change once it has lines.
 */

require_once __DIR__ . "/consOrderCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppCoAccess($empCode, true);
    $site = eppCoSite();
    [$year, $fr, $to] = eppCoYear();
    $no = mb_strtoupper(trim((string)($data['consOrder'] ?? '')));
    $date = eppCoDate($data['orderDate'] ?? '');
    $itemSer = mb_strtoupper(eppCoText($data['itemSer'] ?? ''));
    $remarks = mb_strtoupper(eppCoText($data['remarks'] ?? ''));

    $old = $no !== '' ? eppCoEditable($no, $site) : null;
    $hasLines = $old && !empty(multiRec(
        "SELECT 1 AS OK FROM BCS_CONS_ORDER_DETAILS WHERE CONS_ORDER = :p_no AND ROWNUM = 1",
        [':p_no' => $no]
    ));
    if ($hasLines) {
        $itemSer = trim((string)$old['ITEM_SER']); // fixed once there are lines (they are of this series)
    }

    $errors = [];
    if ($date === '') {
        $errors['orderDate'] = "Please enter the order date.";
    } elseif (($fr !== '' && $date < $fr) || ($to !== '' && $date > $to)) {
        $errors['orderDate'] = "The order date must be in the chosen year.";
    } elseif ($date > date('Y-m-d')) {
        $errors['orderDate'] = "The order date can't be in the future.";
    }
    if ($itemSer === '') {
        $errors['itemSer'] = "Please select the item series.";
    } elseif (!$hasLines && !in_array($itemSer, array_column(eppCoItemSeries($site), 'value'), true)) {
        $errors['itemSer'] = "Please select an item series of this company.";
    }
    if ($remarks === '') {
        $errors['remarks'] = "Please enter the remark.";
    } elseif (mb_strlen($remarks) > EPP_CO_REMARKS_MAX) {
        $errors['remarks'] = "The remark can be at most " . EPP_CO_REMARKS_MAX . " characters.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    if ($old) {
        eppCoLock($no);
        $b = [':p_dt' => $date, ':p_rem' => $remarks, ':p_ser' => $itemSer, ':p_by' => $by, ':p_no' => $no, ':p_site' => $site];
        eppTaskExec(
            "UPDATE BCS_CONS_ORDER SET ORDER_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), REMARKS = :p_rem, ITEM_SER = :p_ser,
                    CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE CONS_ORDER = :p_no AND SITE_CODE = :p_site AND NVL(TRIM(STATUS), 'N') = 'N'",
            $b
        );
        $msg = "Consumption order {$no} updated.";
    } else {
        if ($year === '') {
            apiResponse(false, "Please choose the EPP year first.", null, 400);
        }
        $n = multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, 'CO') AS NO FROM DUAL", [':p_site' => $site, ':p_yr' => $year]);
        $no = trim((string)($n[0]['NO'] ?? ''));
        if ($no === '') {
            error_log("saveConsOrder: utility_proc.get_tranId('{$site}', '{$year}', 'CO') returned no order number");
            apiResponse(false, "Unable to generate the consumption order number for {$site} (transaction series CO). "
                . "Please check its number series set-up.", null, 500);
        }
        $emp = multiRec("SELECT DEPT_CODE FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_emp", [':p_emp' => $empCode]);
        // The company's currency and its standard exchange rate (as the old login's session values).
        $cur = multiRec(
            "SELECT F.CURR_CODE, TO_CHAR(C.STD_EXCHRT) AS RATE
               FROM BCS_SITE S JOIN BCS_FINENT F ON F.FIN_ENTITY = S.FIN_ENTITY
               LEFT JOIN BCS_CURRENCY C ON C.CURR_CODE = F.CURR_CODE
              WHERE S.SITE_CODE = :p_site",
            [':p_site' => $site]
        );
        $b = [
            ':p_no' => $no, ':p_dt' => $date, ':p_site' => $site, ':p_ser' => $itemSer, ':p_emp' => $by, ':p_rem' => $remarks,
            ':p_curr' => trim((string)($cur[0]['CURR_CODE'] ?? '')), ':p_rate' => (string)($cur[0]['RATE'] ?? ''),
            ':p_dept' => trim((string)($emp[0]['DEPT_CODE'] ?? '')), ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_CONS_ORDER (CONS_ORDER, ORDER_DATE, SITE_CODE, ITEM_SER, EMP_CODE, REMARKS, CONF_DATE, CURR_CODE,
                                         DEPT_CODE, EXCH_RATE, NET_AMT, ORDER_TYPE, CONFIRMED, STATUS, STATUS_DATE, TASK_ID,
                                         CHG_ON, CHG_BY)
             VALUES (:p_no, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_site, :p_ser, :p_emp, :p_rem, NULL, :p_curr,
                     :p_dept, TO_NUMBER(NULLIF(:p_rate, '')), 0, 'C', 'N', 'N', SYSDATE, NULL, SYSDATE, :p_by)",
            $b
        );
        $msg = "Consumption order {$no} saved. Now add its items.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppCoLoad($no));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveConsOrder: " . $e->getMessage());
    apiResponse(false, "Unable to save the consumption order. Please try again.", null, 500);
}
