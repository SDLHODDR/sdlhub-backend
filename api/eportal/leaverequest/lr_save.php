<?php

require_once "lr_head.php";
require_once "lr_rules.php";
require_once __DIR__ . "/../common/dateWindow.php";   // the dates leave may be applied for

if (!isset($data['saveLrData']) || $data['saveLrData'] !== true) {
    apiResponse(false, "Invalid request.", null, 400);
    exit;
}

try {

    startQry();

    /* =========================================================
       1. BASIC VALIDATION
       ========================================================= */

    // Always the logged-in employee (lr_head.php), never the code the browser sends,
    // so nobody can apply for leave in another employee's name.
    $empCode = trim((string)$empCode);
    $lveCode = trim($data['LVE_CODE'] ?? '');
    $fromDate = trim($data['LVE_DATE_FR'] ?? '');
    $toDate = trim($data['LVE_DATE_TO'] ?? '');
    $leaveStarts = trim($data['LEAVE_STARTS'] ?? '');
    $leaveEnds = trim($data['LEAVE_ENDS'] ?? '');
    $reason = trim($data['REASON'] ?? '');
    $noDays = $data['NO_DAYS'] ?? 0;

    if ($empCode === '') {
        endQry();

        apiResponse(
            false,
            "Employee code is required.",
            null,
            200
        );
        exit;
    }

    if ($lveCode === '') {
        endQry();

        apiResponse(
            false,
            "Leave Code is required.",
            null,
            200
        );
        exit;
    }

    if ($fromDate === '') {
        endQry();

        apiResponse(
            false,
            "From Date is required.",
            null,
            200
        );
        exit;
    }

    if ($toDate === '') {
        endQry();

        apiResponse(
            false,
            "To Date is required.",
            null,
            200
        );
        exit;
    }

    // Only the dates set in EPT_SYS_PARAM (LEAVE_BACK_DAYS, LEAVE_EXTRA_DATES: common/dateWindow.php).
    $leaveWindow = eptDateWindow('LEAVE');
    if (!eptDateInWindow($leaveWindow, $fromDate) || !eptDateInWindow($leaveWindow, $toDate)) {
        endQry();

        apiResponse(
            false,
            eptDateWindowMessage($leaveWindow),
            null,
            200
        );
        exit;
    }

    if ($leaveStarts === '') {
        endQry();

        apiResponse(
            false,
            "Leave Starts is required.",
            null,
            200
        );
        exit;
    }

    if ($leaveEnds === '') {
        endQry();

        apiResponse(
            false,
            "Leave Ends is required.",
            null,
            200
        );
        exit;
    }

    // A leave starting in the middle of the day can only end at the end of the day.
    if ($leaveStarts === 'M' && $leaveEnds !== 'E') {
        endQry();

        apiResponse(
            false,
            "When the leave starts in the middle of the day, it must end at the end of the day.",
            null,
            200
        );
        exit;
    }

    if ((float)$noDays <= 0) {
        endQry();

        apiResponse(
            false,
            "Invalid number of leave days.",
            null,
            200
        );
        exit;
    }

    if ($reason === '') {
        endQry();

        apiResponse(
            false,
            "Reason is required.",
            null,
            200
        );
        exit;
    }


    /* =========================================================
       2. VALIDATE DATE FORMAT
       ========================================================= */

    $fromObj = DateTime::createFromFormat('Y-m-d', $fromDate);
    $toObj = DateTime::createFromFormat('Y-m-d', $toDate);

    if (
        !$fromObj ||
        !$toObj ||
        $fromObj->format('Y-m-d') !== $fromDate ||
        $toObj->format('Y-m-d') !== $toDate
    ) {
        endQry();

        apiResponse(
            false,
            "Invalid leave date format.",
            null,
            200
        );
        exit;
    }

    if ($fromObj > $toObj) {
        endQry();

        apiResponse(
            false,
            "From Date cannot be greater than To Date.",
            null,
            200
        );
        exit;
    }

    if (!in_array($leaveStarts, ['B', 'M'], true) || !in_array($leaveEnds, ['M', 'E'], true)) {
        endQry();
        apiResponse(false, "Invalid leave start or end.", null, 200);
        exit;
    }

    // Days are worked out here as the form does, not taken from the browser.
    $noDays = lrLeaveDays($fromDate, $toDate, $leaveStarts, $leaveEnds);
    if ($noDays <= 0) {
        endQry();
        apiResponse(false, "Invalid number of leave days.", null, 200);
        exit;
    }


    /* =========================================================
       3. GET MANAGER
       ========================================================= */

    $name = singRec(
        "SELECT ept_hr_get_emp_mgr(:emp_code, SYSDATE) AS EMP_CODE FROM DUAL",
        [':emp_code' => (string)$empCode]
    );

    $name1 = findParentOrgEmp($empCode);

    $Manager = !empty($name['EMP_CODE'])
        ? $name['EMP_CODE']
        : $name1;

    if (empty($Manager)) {

        endQry();

        apiResponse(
            false,
            "Your reporting manager is not set in HRMS. Please contact HR.",
            null,
            200
        );
        exit;
    }


    /* =========================================================
       4. MANAGER EMAIL
       ========================================================= */

    $manageremail = singRec(
        "SELECT EMAIL_ID_OFF AS COM_EMAIL
         FROM ept_bcs_employee
         WHERE emp_code = :emp_code",
        [':emp_code' => (string)$Manager]
    );

    $managerEmail = trim($manageremail['COM_EMAIL'] ?? '');


    /* =========================================================
       5. EMPLOYEE DATA
       ========================================================= */

    $empData = singRec(
        "SELECT DEPT_CODE,
                PROC_GROUP AS PROC_GRP
         FROM ept_bcs_employee
         WHERE emp_code = :emp_code",
        [':emp_code' => (string)$empCode]
    );


    /* =========================================================
       6. CHECK OVERLAPPING LEAVE
       ========================================================= */

    /*
       Correct overlap condition:

       Existing From <= New To
       AND
       Existing To >= New From

       This handles all possible overlap scenarios.
    */

    $overlapSql = "
        SELECT emp_code
        FROM ept_bcs_emp_leaves_temp
        WHERE emp_code = :emp_code
          AND status NOT IN ('X', 'R')
          AND lve_date_fr <= TO_DATE(:to_date, 'YYYY-MM-DD')
          AND lve_date_to >= TO_DATE(:from_date, 'YYYY-MM-DD')

        UNION

        SELECT emp_code
        FROM ept_bcs_emp_leaves
        WHERE emp_code = :emp_code
          AND lve_date_fr <= TO_DATE(:to_date, 'YYYY-MM-DD')
          AND lve_date_to >= TO_DATE(:from_date, 'YYYY-MM-DD')
    ";

    $existingLeaves = multiRec($overlapSql, [
        ':emp_code'  => (string)$empCode,
        ':from_date' => (string)$fromDate,
        ':to_date'   => (string)$toDate,
    ]);

    if (!empty($existingLeaves) && count($existingLeaves) > 0) {

        endQry();

        apiResponse(
            false,
            "Leave already available for this period.",
            null,
            200
        );
        exit;
    }


    /* =========================================================
       7. OPTIONAL BACKEND CL VALIDATION
       ========================================================= */

    /*
       IMPORTANT:
       Your React validation checks CL monthly usage.
       But backend should also protect the rule.

       CL maximum = 3 applications in a month.
    */

    if ($lveCode === 'CL') {

        if ($noDays > LR_CL_MAX_DAYS) {
            endQry();
            apiResponse(false, "CL can not be taken for more than 2 days!",
                ["validation" => "CL_MAX_DAYS", "no_days" => $noDays], 200);
            exit;
        }

        // Each CL request counts once (lr_rules.php), not once per approved day.
        $clCount = lrClApplicationsInMonth($empCode, $fromDate);
        if ($clCount >= LR_CL_MAX_PER_MONTH) {
            endQry();
            apiResponse(false, "CL can not be taken more than thrice in a month!",
                ["validation" => "CL_MONTHLY_LIMIT", "cl_count" => $clCount], 200);
            exit;
        }
    }

    /* Balance: the balance on the first leave day, less requests still pending,
       must cover the days (LWP needs no balance). */
    if (!in_array($lveCode, LR_RULE_NO_BALANCE_TYPES, true)) {
        $available = lrAvailableBalance($empCode, $lveCode, $fromDate);
        if ($available === null || $available < $noDays) {
            endQry();
            $days = fn($n) => rtrim(rtrim(number_format(max(0, (float)$n), 1, '.', ''), '0'), '.');
            // Say why: days already applied and waiting for approval are counted.
            $pending = $available === null ? 0 : lrPendingDays($empCode, $lveCode);
            apiResponse(false, $available === null
                ? "No $lveCode balance is available for these dates."
                : ($pending > 0
                    ? "Not enough $lveCode: " . $days($pending) . " of your " . $days($available + $pending)
                        . " day(s) are already applied and waiting for approval, so " . $days($available)
                        . " left to apply (this leave needs " . $days($noDays) . ")."
                    : "Not enough $lveCode: " . $days($available) . " day(s) left to apply (this leave needs " . $days($noDays) . ")."),
                ["validation" => "BALANCE"], 200);
            exit;
        }
    }


    /* =========================================================
       8. PREPARE DATES
       ========================================================= */

    $LVE_DATE_FR = $fromObj->format('d-M-Y');
    $LVE_DATE_TO = $toObj->format('d-M-Y');


    /* =========================================================
       9. INSERT LEAVE
       ========================================================= */

    $insertSql = "
        INSERT INTO EPT_BCS_EMP_LEAVES_TEMP
        (
            EMP_CODE,
            LVE_DATE_FR,
            LVE_DATE_TO,
            LVE_START_ON,
            LVE_END_ON,
            LVE_CODE,
            TOTAL_DAYS,
            REASON,
            CHG_BY,
            CHG_ON,
            APRVR_ID,
            RAISED_BY,
            STATUS
        )
        VALUES
        (
            :emp_code,
            TO_DATE(:from_date, 'YYYY-MM-DD'),
            TO_DATE(:to_date, 'YYYY-MM-DD'),
            :leave_starts,
            :leave_ends,
            :lve_code,
            :no_days,
            :reason,
            :chg_by,
            SYSDATE,
            :aprvr_id,
            :emp_code,
            'T'
        )
        RETURNING ID INTO :newId
    ";

    $insert_id = executeQry(
        $insertSql,
        'newId',
        '',
        [
            ':emp_code'     => (string)$empCode,
            ':from_date'    => (string)$fromDate,
            ':to_date'      => (string)$toDate,
            ':leave_starts' => (string)$leaveStarts,
            ':leave_ends'   => (string)$leaveEnds,
            ':lve_code'     => (string)$lveCode,
            ':no_days'      => (string)$noDays,
            ':reason'       => (string)$reason,
            ':chg_by'       => (string)($_SESSION['eptPrimaryId'] ?? ''),
            ':aprvr_id'     => (string)$Manager,
        ]
    );


    /* =========================================================
       10. VERIFY INSERT
       ========================================================= */

    if (!$insert_id) {

        endQry();

        apiResponse(
            false,
            "Unable to save leave request.",
            null,
            200
        );
        exit;
    }


    /* =========================================================
       11. GET INSERTED RECORD
       ========================================================= */

    $get_temp_leave = plainRec(singRec(
        "SELECT *
         FROM EPT_BCS_EMP_LEAVES_TEMP
         WHERE ID = :id",
        [':id' => (string)$insert_id]
    ));


    if (empty($get_temp_leave)) {

        endQry();

        apiResponse(
            false,
            "Leave was not saved correctly.",
            null,
            200
        );
        exit;
    }


    /* =========================================================
       12. GENERATE TASK
       ========================================================= */

    $task_id = generateTask(
        'leave_application',
        $insert_id,
        getEmpInfoByCode($empCode) .
        " (" .
        strtoupper($fromDate) .
        " TO " .
        strtoupper($toDate) .
        ")",
        '',
        '',
        '',
        '',
        $Manager
    );

    if (empty($task_id)) {
        forceRollback('lr_save task');
        endQry();
        apiResponse(false, "Unable to send the leave request to your reporting manager.", null, 200);
        exit;
    }


    /* =========================================================
       13. EMAIL
       ========================================================= */

    /*
       IMPORTANT:

       Email should NOT decide whether the leave was saved.

       Even if the manager email is in MAIL_SKIP_EMAILS (env.php),
       leave must remain successfully saved.
    */

    try {

        if ($managerEmail !== '') {

            $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

            $mailBody =
                'Hi, ' . $h(ucwords(strtolower(getEmpInfoByCode($empCode)))) .
                ' has sent a leave request, the details are as follows.<br><br>' .
                '<b>Leave from Date:</b> ' . $h($get_temp_leave['LVE_DATE_FR']) . '<br>' .
                '<b>Leave to Date:</b> ' . $h($get_temp_leave['LVE_DATE_TO']) . '<br>' .
                '<b>Total Days:</b> ' . $h($get_temp_leave['TOTAL_DAYS']) . '<br>' .
                '<b>Leave Type:</b> ' . $h($get_temp_leave['LVE_CODE']) . '<br>' .
                '<b>Reason:</b> ' . $h($get_temp_leave['REASON']) . '<br>' .
                '<b>Status:</b> <b>Pending Approval</b><br><br>' .
                'Regards,<br>Admin';

            queueEportalMail(
                'Leave Request of ' . getEmpInfoByCode($get_temp_leave['EMP_CODE'])
                    . ' from ' . $get_temp_leave['LVE_DATE_FR'] . ' to ' . $get_temp_leave['LVE_DATE_TO'],
                $mailBody,
                $managerEmail,
                null,
                'Leave',
                (string)$empCode
            );
        }

    } catch (Throwable $mailError) {

        /*
         * Log mail error only.
         *
         * DO NOT rollback leave.
         */
        error_log(
            "Leave mail notification failed for ID " .
            $insert_id .
            ": " .
            $mailError->getMessage()
        );
    }


    /* =========================================================
       14. COMMIT / COMPLETE TRANSACTION
       ========================================================= */

    // Nothing is kept unless every statement succeeded.
    if (!endQry()) {
        apiResponse(false, "Unable to save leave request.", null, 200);
        exit;
    }


    /* =========================================================
       15. SUCCESS RESPONSE
       ========================================================= */

    apiResponse(
        true,
        "Leave Added successfully.",
        [
            "message" => "Leave Added Successfully !!",
            "data" => $get_temp_leave,
            "leave_id" => $insert_id,
            "task_id" => $task_id
        ]
    );

    exit;


} catch (Throwable $e) {

    /*
     * IMPORTANT:
     * If startQry() opened a transaction,
     * rollback should happen here if your helper supports it.
     */

    error_log(
        "Leave Save Error: " .
        $e->getMessage()
    );

    try {
        if (function_exists('rollbackQry')) {
            rollbackQry();
        }
    } catch (Throwable $rollbackError) {
        error_log(
            "Leave Rollback Error: " .
            $rollbackError->getMessage()
        );
    }

    apiResponse(
        false,
        "Unable to apply leaves: " . $e->getMessage(),
        null,
        500
    );

    exit;
}