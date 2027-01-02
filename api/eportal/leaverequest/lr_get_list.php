<?php

require_once "lr_head.php";
include_once('numbertoword.php');

$currency_object = new Currency;

$data = json_decode(
    file_get_contents("php://input"),
    true
);

try {

    /* ============================================================
       STATUS MAP
    ============================================================ */

    $decodeStat = [
        'A' => 'Approved',
        'N' => 'Pending from Admin',
        'R' => 'Rejected',
        'T' => 'In Process',
        'X' => 'Cancelled'
    ];


    /* ============================================================
       STATUS COLOR MAP
    ============================================================ */

    $statusColorMap = [
        'A' => 'success',
        'N' => 'warning',
        'R' => 'danger',
        'T' => 'info',
        'X' => 'secondary'
    ];


    /* ============================================================
       RESULT
    ============================================================ */

    $result = [];

    $cnt = 1;


    /* ============================================================
       RANGE
       year=YYYY: that whole year.
       month=YYYY-MM (the month shown in the page's calendar): the leaves
       of that month, also one that only starts or ends in it.
       No month: the current calendar year, by From Date (as before).
    ============================================================ */

    $month = (string)($_GET['month'] ?? $data['month'] ?? '');
    // year=YYYY: the whole calendar year (the page's "Whole year"), also a leave that only ends in it
    $year = (string)($_GET['year'] ?? $data['year'] ?? '');

    if (preg_match('/^(19|20)\d{2}$/', $year)) {
        $month = '';
        $leaveFromDate = "01-01-" . $year;
        $leaveToDate = "01-01-" . ((int)$year + 1);
        $rangeSql = "LVE_DATE_FR < TO_DATE(:to_date, 'DD-MM-YYYY') AND NVL(LVE_DATE_TO, LVE_DATE_FR) >= TO_DATE(:from_date, 'DD-MM-YYYY')";
    } elseif (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $mm)) {
        $year = '';
        $first = new DateTime("{$mm[1]}-{$mm[2]}-01");
        $leaveFromDate = $first->format('d-m-Y');
        $leaveToDate = (clone $first)->modify('+1 month')->format('d-m-Y');
        // LVE_DATE_FR < month end and LVE_DATE_TO on or after the month start
        $rangeSql = "LVE_DATE_FR < TO_DATE(:to_date, 'DD-MM-YYYY') AND NVL(LVE_DATE_TO, LVE_DATE_FR) >= TO_DATE(:from_date, 'DD-MM-YYYY')";
    } else {
        $month = '';
        $year = '';
        $currentYear = (int)date('Y');
        $leaveFromDate = "01-01-" . $currentYear;
        $leaveToDate = "01-01-" . ($currentYear + 1);
        $rangeSql = "LVE_DATE_FR >= TO_DATE(:from_date, 'DD-MM-YYYY') AND LVE_DATE_FR < TO_DATE(:to_date, 'DD-MM-YYYY')";
    }

    $rangeBinds = [':emp_code' => (string)$empCode, ':from_date' => $leaveFromDate, ':to_date' => $leaveToDate];


    /* ============================================================
       FETCH TEMP / UNAPPROVED LEAVES
       
       STATUS:
       T = In Process
       R = Rejected

       Only current year
    ============================================================ */

    $tourDetail_unapproved = multiRec("
        SELECT *
        FROM EPT_BCS_EMP_LEAVES_TEMP
        WHERE EMP_CODE = :emp_code
          AND STATUS IN ('T', 'R')
          AND {$rangeSql}
        ORDER BY
            LVE_DATE_FR DESC,
            ID DESC
    ", $rangeBinds);


    /* ============================================================
       REJECTION REASONS, by request ID: the remark saved on the authorizer's
       leave task (109). The log keeps it as typed; the task row is the fallback.
    ============================================================ */

    $rejectReasons = [];

    foreach (multiRec("
        SELECT K.TRAN_CODE, NVL(L.REMARKS, K.REMARKS) AS REASON
        FROM EPT_BCS_EMP_LEAVES_TEMP T
        INNER JOIN EPT_USER_TASKS K ON K.TASK_ID = 109 AND K.TRAN_CODE = TO_CHAR(T.ID)
        LEFT JOIN EPT_USER_TASKS_LOG L ON L.USER_TASKID = K.ID AND L.STATUS = 'C'
        WHERE T.EMP_CODE = :emp_code
          AND T.STATUS = 'R'
          AND T.ID IN (SELECT ID FROM EPT_BCS_EMP_LEAVES_TEMP WHERE EMP_CODE = :emp_code AND {$rangeSql})
        ORDER BY K.ID, L.ID
    ", $rangeBinds) ?: [] as $row) {
        if (trim((string)$row['REASON']) !== '') {
            $rejectReasons[(string)$row['TRAN_CODE']] = trim((string)$row['REASON']);
        }
    }


    /* ============================================================
       PROCESS TEMP / UNAPPROVED LEAVES
    ============================================================ */

    if (!empty($tourDetail_unapproved)) {

        foreach ($tourDetail_unapproved as $tour) {

            $totalDays =
                (float)($tour['TOTAL_DAYS'] ?? 0);


            $no_of_days_text =
                ($totalDays == 0.5)
                    ? 'Half Day'
                    : $currency_object
                        ->get_number_to_text(
                            $totalDays
                        );


            $rawStatus =
                strtoupper(
                    trim(
                        $tour['STATUS'] ?? ''
                    )
                );


            $result[] = [

                "ID" =>
                    $tour['ID'] ?? '',


                "LVE_CODE" =>
                    ucwords(
                        trim(
                            $tour['LVE_CODE'] ?? ''
                        )
                    ),


                "NO_DAYS" =>
                    $no_of_days_text,


                "LVE_DATE_FR" =>
                    !empty($tour['LVE_DATE_FR'])
                        ? date(
                            'd-M-Y',
                            strtotime(
                                $tour['LVE_DATE_FR']
                            )
                        )
                        : '',


                "LVE_DATE_TO" =>
                    !empty($tour['LVE_DATE_TO'])
                        ? date(
                            'd-M-Y',
                            strtotime(
                                $tour['LVE_DATE_TO']
                            )
                        )
                        : '',


                "REMARKS" =>
                    $tour['REASON'] ?? '',


                /*
                 * Raw status
                 *
                 * A = Approved
                 * N = Pending from Admin
                 * R = Rejected
                 * T = In Process
                 */
                "status" =>
                    $rawStatus,


                /*
                 * Human-readable status
                 */
                "STATUS" =>
                    $decodeStat[$rawStatus]
                    ?? $rawStatus,


                "statusColor" =>
                    $statusColorMap[$rawStatus]
                    ?? "secondary",


                // Why it was rejected ("" for a request still in process)
                "authremarks" =>
                    $rawStatus === 'R'
                        ? ($rejectReasons[(string)($tour['ID'] ?? '')] ?? '')
                        : '',


                "type" =>
                    "unapproved",

                // Number of days, for the month's totals on the page
                "days" => $totalDays,

                "bySystem" => false,


                "cnt" =>
                    $cnt++

            ];
        }
    }


    /* ============================================================
       FETCH APPROVED / PROCESSED LEAVES
       
       STATUS:
       A = Approved
       N = Pending from Admin

       Only current year
    ============================================================ */

    $tourDetail_approved = multiRec("
        SELECT *
        FROM EPT_BCS_EMP_LEAVES
        WHERE EMP_CODE = :emp_code
          AND STATUS IN ('A', 'N')
          AND {$rangeSql}
        ORDER BY
            LVE_DATE_FR DESC,
            ID DESC
    ", $rangeBinds);


    /* ============================================================
       PROCESS APPROVED / PROCESSED LEAVES
    ============================================================ */

    if (!empty($tourDetail_approved)) {

        foreach ($tourDetail_approved as $tour) {

            $totalDays =
                (float)($tour['NO_DAYS'] ?? 0);


            $no_of_days_text =
                ($totalDays == 0.5)
                    ? 'Half Day'
                    : $currency_object
                        ->get_number_to_text(
                            $totalDays
                        );


            $rawStatus =
                strtoupper(
                    trim(
                        $tour['STATUS'] ?? ''
                    )
                );


            $result[] = [

                "ID" =>
                    $tour['ID'] ?? '',


                "LVE_CODE" =>
                    ucwords(
                        trim(
                            $tour['LVE_CODE'] ?? ''
                        )
                    ),


                "NO_DAYS" =>
                    $no_of_days_text,


                "LVE_DATE_FR" =>
                    !empty($tour['LVE_DATE_FR'])
                        ? date(
                            'd-M-Y',
                            strtotime(
                                $tour['LVE_DATE_FR']
                            )
                        )
                        : '',


                "LVE_DATE_TO" =>
                    !empty($tour['LVE_DATE_TO'])
                        ? date(
                            'd-M-Y',
                            strtotime(
                                $tour['LVE_DATE_TO']
                            )
                        )
                        : '',


                /*
                 * Existing table appears to use
                 * REMARKS for approved records.
                 */
                "REMARKS" =>
                    $tour['REMARKS']
                    ?? $tour['REASON']
                    ?? '',


                /*
                 * Raw status
                 */
                "status" =>
                    $rawStatus,


                /*
                 * Human-readable status
                 */
                "STATUS" =>
                    $decodeStat[$rawStatus]
                    ?? $rawStatus,


                "statusColor" =>
                    $statusColorMap[$rawStatus]
                    ?? "secondary",


                "type" =>
                    "approved",

                "days" => $totalDays,

                // Added by HRMS itself (e.g. the month-end late-mark deduction), not applied for
                "bySystem" => strtoupper(trim((string)($tour['EMP_CODE_APRV'] ?? ''))) === 'SYSTEM',


                "cnt" =>
                    $cnt++

            ];
        }
    }


    /* ============================================================
       ABSENT DAYS (month / year view only)
       A past working day with no punch, no leave (approved, with the admin,
       or applied and waiting), no approved tour and no approved
       regularization: the same rules as the attendance page
       (attendance/attendanceDay.php). Payroll counts such a day as LWP
       when no CL, PL or SL is left. A half-day leave without a punch
       leaves the other half absent.
       Only for an employee with at least one punch in the period: someone
       whose attendance is not recorded here would show every day absent.
    ============================================================ */

    if ($month !== '' || $year !== '') {

        $absentDays = multiRec("
            WITH D AS (
                SELECT TO_DATE(:from_date, 'DD-MM-YYYY') + LEVEL - 1 AS DT
                  FROM DUAL
                CONNECT BY LEVEL <= TO_DATE(:to_date, 'DD-MM-YYYY') - TO_DATE(:from_date, 'DD-MM-YYYY')
            )
            SELECT TO_CHAR(D.DT, 'YYYY-MM-DD') AS DT,
                   CASE WHEN EXISTS (SELECT 1 FROM EPT_BCS_EMP_LEAVES L
                                      WHERE L.EMP_CODE = E.EMP_CODE AND L.STATUS IN ('A', 'N')
                                        AND TRUNC(L.LVE_DATE_FR) = D.DT AND TRUNC(L.LVE_DATE_TO) = D.DT
                                        AND L.NO_DAYS = 0.5)
                        THEN 0.5 ELSE 1 END AS DAYS
              FROM D
              JOIN EPT_BCS_EMPLOYEE E ON E.EMP_CODE = :emp_code
             WHERE D.DT < TRUNC(SYSDATE)
               AND D.DT >= TRUNC(NVL(E.DATE_JOIN, D.DT))
               AND (E.RELIEVE_DATE IS NULL OR D.DT <= TRUNC(E.RELIEVE_DATE))
               AND TO_CHAR(D.DT, 'DY', 'NLS_DATE_LANGUAGE=ENGLISH') <> 'SUN'
               AND EXISTS (SELECT 1 FROM EPT_BCS_ATTD_REG P
                            WHERE P.EMP_CODE = E.EMP_CODE AND P.IN_TIME IS NOT NULL
                              AND P.ATTD_DATE >= TO_DATE(:from_date, 'DD-MM-YYYY')
                              AND P.ATTD_DATE < TO_DATE(:to_date, 'DD-MM-YYYY'))
               AND NOT EXISTS (SELECT 1 FROM EPT_BCS_HOLIDAYS H
                                WHERE H.HOL_GRP = E.HOL_TBLNO AND H.HOL_DATE = D.DT AND H.STATUS = 'A'
                                  AND NVL(TRIM(H.HOL_TYPE), 'H') <> 'O')
               AND NOT EXISTS (SELECT 1 FROM EPT_BCS_ATTD_REG R
                                WHERE R.EMP_CODE = E.EMP_CODE AND R.ATTD_DATE >= D.DT AND R.ATTD_DATE < D.DT + 1
                                  AND R.IN_TIME IS NOT NULL)
               AND NOT EXISTS (SELECT 1 FROM EPT_BCS_EMP_LEAVES L
                                WHERE L.EMP_CODE = E.EMP_CODE AND L.STATUS IN ('A', 'N')
                                  AND D.DT BETWEEN TRUNC(L.LVE_DATE_FR) AND TRUNC(L.LVE_DATE_TO)
                                  AND NOT (TRUNC(L.LVE_DATE_FR) = TRUNC(L.LVE_DATE_TO) AND L.NO_DAYS = 0.5))
               AND NOT EXISTS (SELECT 1 FROM EPT_BCS_EMP_LEAVES_TEMP T
                                WHERE T.EMP_CODE = E.EMP_CODE AND T.STATUS = 'T'
                                  AND D.DT BETWEEN TRUNC(T.LVE_DATE_FR) AND TRUNC(T.LVE_DATE_TO))
               AND NOT EXISTS (SELECT 1 FROM EPT_BCS_ATTD_REGULARIZE_TOUR TR
                                WHERE TR.EMP_CODE = E.EMP_CODE AND TR.STATUS = 'A'
                                  AND D.DT BETWEEN TRUNC(TR.FROM_DATE) AND TRUNC(TR.TO_DATE))
               AND NOT EXISTS (SELECT 1 FROM EPT_BCS_ATTD_REGULARIZE G
                                WHERE G.EMP_CODE = E.EMP_CODE AND G.STATUS = 'A' AND TRUNC(G.ATTD_DATE) = D.DT)
        ", $rangeBinds) ?: [];

        foreach ($absentDays as $abs) {

            $days = (float)$abs['DAYS'];

            $dateText = date('d-M-Y', strtotime($abs['DT']));

            $result[] = [
                "ID" => "AB-" . $abs['DT'],
                "LVE_CODE" => "Absent",
                "NO_DAYS" => $days == 0.5 ? 'Half Day' : $currency_object->get_number_to_text($days),
                "LVE_DATE_FR" => $dateText,
                "LVE_DATE_TO" => $dateText,
                "REMARKS" => $days == 0.5
                    ? "Half-day leave, no attendance for the other half. Counted as LWP if no CL, PL or SL is left."
                    : "No attendance and no leave. Counted as LWP if no CL, PL or SL is left.",
                "status" => "AB",
                "STATUS" => "Absent",
                "statusColor" => "danger",
                "authremarks" => "",
                "type" => "absent",
                "days" => $days,
                "bySystem" => false,
                "cnt" => $cnt++
            ];
        }
    }


    /* ============================================================
       SORT ALL RECORDS
       
       Since records are coming from two different tables,
       sort the final combined result again.
       
       Newest leave date first.
    ============================================================ */

    usort(
        $result,
        function ($a, $b) {

            $dateA =
                strtotime(
                    $a['LVE_DATE_FR'] ?? ''
                );


            $dateB =
                strtotime(
                    $b['LVE_DATE_FR'] ?? ''
                );


            /*
             * If dates are same,
             * sort by ID descending.
             */
            if ($dateA === $dateB) {

                return
                    ((int)($b['ID'] ?? 0))
                    <=>
                    ((int)($a['ID'] ?? 0));
            }


            /*
             * Newest first
             */
            return $dateB <=> $dateA;

        }
    );


    /* ============================================================
       RE-CREATE COUNT AFTER SORT
    ============================================================ */

    foreach (
        $result as $index => &$row
    ) {

        $row['cnt'] =
            $index + 1;

    }

    unset($row);


    /* ============================================================
       TOTAL RECORDS
    ============================================================ */

    $totalRecords =
        count($result);


    /* ============================================================
       RESPONSE
    ============================================================ */

    if (!empty($result)) {

        apiResponse(
            true,
            "Leave Request fetched successfully.",
            [
                "data" =>
                    $result,

                "total" =>
                    $totalRecords,

                "month" => $month,

                "year" => $year
            ]
        );

    } else {

        /*
         * Empty result is still a successful API request.
         */
        apiResponse(
            true,
            "No leave requests found.",
            [
                "data" => [],

                "total" => 0,

                "month" => $month,

                "year" => $year
            ]
        );
    }


    exit;


} catch (Throwable $e) {

    /* ============================================================
       ERROR HANDLING
    ============================================================ */

    logOracleError($e);


    apiResponse(
        false,
        "Unable to fetch leave request data.",
        null,
        500
    );


} finally {

    /* ============================================================
       CLOSE ORACLE CONNECTION
    ============================================================ */

    if (
        isset($sql___func___con) &&
        $sql___func___con
    ) {

        oci_close(
            $sql___func___con
        );

    }

}