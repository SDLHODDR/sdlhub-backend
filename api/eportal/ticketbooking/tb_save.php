<?php

require_once "tb_head.php";

/*
 * Ticket booking: save (optionally sending for authorization), edit, or cancel a request.
 * Every value is sent as a bind variable, so quotes in names or remarks are stored as typed.
 */

/*
 * Arrival date for a journey: an arrival time earlier than the departure
 * time is an overnight journey, so the arrival is on the next day.
 */
function tbArrivalDate($travelDate, $departTime, $arriveTime)
{
    return ($arriveTime < $departTime)
        ? date('d-M-Y', strtotime($travelDate . ' + 1 days'))
        : $travelDate;
}

/* The booking fields sent by the form, as binds (shared by save and edit). */
function tbFormBinds(array $data): array
{
    $isEmployee = ($data['TRVL_EMP'] ?? '') === 'E';
    $empCodeTravel = $isEmployee ? trim((string)($data['EMP_CODE'] ?? '')) : '';

    if ($isEmployee) {
        $pn = plainRec(singRec("SELECT EPT_GET_EMP_NAME(:emp_code) PN FROM DUAL", [':emp_code' => $empCodeTravel]));
        $personName = (string)($pn['PN'] ?? '');
    } else {
        $personName = (string)($data['PERSON_NAME'] ?? '');
    }

    $travelDate = trim((string)($data['TRVL_DATE'] ?? ''));
    $departTime = trim((string)($data['TTNT_DEPR_TIME'] ?? ''));
    $arriveTime = trim((string)($data['TTNT_ARVL_TIME'] ?? ''));

    return [
        ':site_code'   => (string)($_SESSION['eptSiteCode'] ?? ''),
        ':trvl_emp'    => (string)($data['TRVL_EMP'] ?? ''),
        ':emp_code'    => $empCodeTravel,
        ':person_name' => $personName,
        ':trvl_mode'   => (string)($data['TRVL_MODE'] ?? ''),
        ':trvl_class'  => (string)($data['TRVL_CLASS'] ?? ''),
        ':trvl_date'   => $travelDate,
        ':from_loc'    => (string)($data['TRVL_FROM_LOC'] ?? ''),
        ':to_loc'      => (string)($data['TRVL_TO_LOC'] ?? ''),
        ':ft_name'     => (string)($data['TRVL_FT_NAME'] ?? ''),
        ':ft_no'       => (string)($data['TRVL_FT_NO'] ?? ''),
        ':depart_at'   => $travelDate . ' ' . $departTime,
        ':arrive_at'   => tbArrivalDate($travelDate, $departTime, $arriveTime) . ' ' . $arriveTime,
        ':remarks'     => (string)($data['REMARKS'] ?? ''),
    ];
}

/*
 * Closes the open travel desk task (347) of a cancelled request that was not booked.
 * EPT_BCS_USER_TASKS is EPPLIVE.BCS_USER_TASKS, which the ePortal login may insert into
 * but not update, so this uses the EPP connection, after the cancellation is committed.
 * Returns false (and logs) when it could not be closed.
 */
function tbCloseTravelDeskTask(string $ticketId): bool
{
    try {
        $epp = db_epplive();
        if (!$epp) throw new RuntimeException('EPP database connection failed.');
        $st = oci_parse($epp, "UPDATE BCS_USER_TASKS
                                  SET STATUS = 'C', REMARKS = 'Auto Closed , Cancelled Ticket', CHG_ON = SYSDATE
                                WHERE TASK_ID = '347' AND TRAN_CODE = :id AND STATUS = 'O'");
        oci_bind_by_name($st, ':id', $ticketId);
        if (!@oci_execute($st, OCI_NO_AUTO_COMMIT) || !oci_commit($epp)) {
            $e = oci_error($st) ?: oci_error($epp);
            @oci_rollback($epp);
            throw new RuntimeException((string)($e['message'] ?? 'Update failed.'));
        }
        return true;
    } catch (Throwable $e) {
        logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'tb_save.php closeTicket 347');
        return false;
    }
}

// Same departure and arrival time is never a valid journey
if (($data['saveTbrData'] ?? false) || ($data['editTbrData'] ?? false)) {
    if (!empty($data['TTNT_DEPR_TIME']) && $data['TTNT_DEPR_TIME'] === ($data['TTNT_ARVL_TIME'] ?? null)) {
        apiResponse(false, "Arrival time cannot be the same as departure time.", null, 400);
    }
    // PERSON_NAME is VARCHAR2(100 BYTE)
    if (($data['TRVL_EMP'] ?? '') === 'O' && strlen(trim($data['PERSON_NAME'] ?? '')) > 100) {
        apiResponse(false, "Person Name must not exceed 100 characters.", null, 400);
    }
    // EPPLIVE.BCS_TRVLTKT_REQUEST column sizes (VARCHAR2 n BYTE; strlen counts bytes):
    // a clear message instead of an Oracle error. The form cuts at the same lengths.
    foreach ([
        'REMARKS'       => ['Remarks', 500],
        'TRVL_FROM_LOC' => ['Travel From', 100],
        'TRVL_TO_LOC'   => ['Travel To', 100],
        'TRVL_FT_NAME'  => ['Flight / Train Name', 100],
        'TRVL_FT_NO'    => ['Flight / Train Number', 10],
    ] as $field => [$label, $max]) {
        if (strlen((string)($data[$field] ?? '')) > $max) {
            apiResponse(false, "$label can be at most $max characters.", null, 400);
        }
    }
    // Travel mode and class come from the master table (an old record may keep an inactive one).
    if (!isset(masterDataLabels(MASTER_TRAVEL_MODE)[trim((string)($data['TRVL_MODE'] ?? ''))])) {
        apiResponse(false, "Please select a valid travel mode.", null, 400);
    }
    $class = trim((string)($data['TRVL_CLASS'] ?? ''));
    if ($class !== '' && !isset(masterDataLabels(MASTER_TRAVEL_CLASS)[$class])) {
        apiResponse(false, "Please select a valid travel class.", null, 400);
    }
    // Times are HH:MM (24 hours)
    foreach (['TTNT_DEPR_TIME' => 'Earliest Departure Time', 'TTNT_ARVL_TIME' => 'Earliest Arrival Time'] as $field => $label) {
        $t = trim((string)($data[$field] ?? ''));
        if ($t !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $t)) {
            apiResponse(false, "$label must be a valid time, e.g. 14:30.", null, 400);
        }
    }
}

$ticketId = trim((string)($data['ID'] ?? $data['id'] ?? ''));
if ($ticketId !== '' && !ctype_digit($ticketId)) {
    apiResponse(false, "Invalid ticket request.", null, 400);
}

if (!empty($data['saveTbrData'])) {
    startQry();

    $binds = tbFormBinds($data);

    if ($binds[':trvl_emp'] === 'E') {
        // A cancelled (X) or rejected (R) request does not count: the employee may book that date again.
        $checkTicket = singRec("SELECT ID FROM EPT_BCS_TRVLTKT_REQUEST
                                 WHERE EMP_CODE = :emp_code AND TRVL_DATE = TO_DATE(:trvl_date, 'dd-Mon-yyyy')
                                   AND NVL(STATUS, 'N') NOT IN ('X', 'R')",
            [':emp_code' => $binds[':emp_code'], ':trvl_date' => $binds[':trvl_date']]);

        if (!empty($checkTicket['ID'])) {
            endQry();
            echo json_encode([
                "status" => false,
                "status_code" => 200,
                "message" => "Ticket Booking for this date " . $binds[':trvl_date'] . " already exists."
            ]);
            exit;
        }
    }

    $insertId = executeQry("
        INSERT INTO EPT_BCS_TRVLTKT_REQUEST
            (ID, REQ_DATE, REQ_BY, SITE_CODE, TRVL_EMP, EMP_CODE, PERSON_NAME, TRVL_MODE, TRVL_CLASS, TRVL_DATE, TRVL_FROM_LOC,
             TRVL_TO_LOC, TRVL_FT_NAME, TRVL_FT_NO, EVENT_ID, TTNT_DEPR_TIME, TTNT_ARVL_TIME, REMARKS, STATUS, CHG_ON, CHG_BY)
        VALUES (NULL, SYSDATE, :req_by, :site_code, :trvl_emp, :emp_code, :person_name, :trvl_mode, :trvl_class, :trvl_date, :from_loc,
             :to_loc, :ft_name, :ft_no, NULL,
             TO_DATE(:depart_at, 'dd-Mon-yyyy hh24:mi'),
             TO_DATE(:arrive_at, 'dd-Mon-yyyy hh24:mi'),
             :remarks, 'N', SYSDATE, :req_by)
        RETURNING ID INTO :newId", 'newId', '', $binds + [':req_by' => (string)$empCode]);

    if (!$insertId) {
        endQry();
        apiResponse(false, "Failed to save ticket booking", null, 500);
    }

    if (empty($data['withAuth']) || $data['withAuth'] === 'false') {
        if (!endQry()) {
            apiResponse(false, "Failed to save ticket booking", null, 500);
        }
        echo json_encode([
            "status" => true,
            "task_id" => $insertId,
            "status_code" => 200,
            "message" => "Ticket booking generated successfully"
        ]);
        exit;
    }

    $taskId = tbSendForAuth(tbRequest($insertId), (string)$empCode);

    if (!$taskId || !endQry("Sent for Authorization!")) {
        endQry();
        apiResponse(false, "Failed to send the ticket booking for authorization", null, 500);
    }
    echo json_encode([
        "status" => true,
        "status_code" => 200,
        "booking_id" => $insertId,
        "task_id" => $taskId,
        "message" => "Request sent for Authorization"
    ]);
    exit;
}
else if (!empty($data['editTbrData'])) {
    if ($ticketId === '') {
        apiResponse(false, "Invalid ticket request.", null, 400);
    }

    startQry();

    // Only the requester, and only while nobody is deciding it (saved or rejected).
    tbLockOwnRequest($ticketId, (string)$empCode, ['N', 'R'], 'edit');

    $binds = tbFormBinds($data);
    if ($binds[':trvl_emp'] === 'E') {
        $other = singRec("SELECT ID FROM EPT_BCS_TRVLTKT_REQUEST
                           WHERE EMP_CODE = :emp_code AND TRVL_DATE = TO_DATE(:trvl_date, 'dd-Mon-yyyy') AND ID <> :id
                             AND NVL(STATUS, 'N') NOT IN ('X', 'R')",
            [':emp_code' => $binds[':emp_code'], ':trvl_date' => $binds[':trvl_date'], ':id' => $ticketId]);
        if (!empty($other['ID'])) {
            endQry();
            apiResponse(false, "Ticket Booking for this date " . $binds[':trvl_date'] . " already exists.", null, 409);
        }
    }

    executeQry("
        UPDATE EPT_BCS_TRVLTKT_REQUEST
           SET SITE_CODE = :site_code,
               TRVL_EMP = :trvl_emp,
               EMP_CODE = :emp_code,
               PERSON_NAME = :person_name,
               TRVL_MODE = :trvl_mode,
               TRVL_CLASS = :trvl_class,
               TRVL_DATE = TO_DATE(:trvl_date, 'dd-Mon-yyyy'),
               TRVL_FROM_LOC = :from_loc,
               TRVL_TO_LOC = :to_loc,
               TRVL_FT_NAME = :ft_name,
               TRVL_FT_NO = :ft_no,
               TTNT_DEPR_TIME = TO_DATE(:depart_at, 'dd-Mon-yyyy hh24:mi'),
               TTNT_ARVL_TIME = TO_DATE(:arrive_at, 'dd-Mon-yyyy hh24:mi'),
               REMARKS = :remarks,
               STATUS = 'N'
         WHERE ID = :id", '', '', $binds + [':id' => $ticketId]);

    // Save and Send for Authorization from the edit form.
    $withAuth = !empty($data['withAuth']) && $data['withAuth'] !== 'false';
    if ($withAuth && !tbSendForAuth(tbRequest($ticketId), (string)$empCode)) {
        endQry();
        apiResponse(false, "Failed to send the ticket booking for authorization", null, 500);
    }

    if (!endQry()) {
        apiResponse(false, "Failed to update ticket booking", null, 500);
    }
    apiResponse(true, $withAuth ? "Request sent for Authorization" : "Ticket booking updated successfully");
}
else if (!empty($data['closeTicket'])) {
    if ($ticketId === '') {
        apiResponse(false, "Invalid ticket request.", null, 400);
    }

    startQry();

    // Only the requester, and only an approved request (the screen offers cancel only then).
    tbLockOwnRequest($ticketId, (string)$empCode, ['A'], 'cancel');

    executeQry("UPDATE EPT_BCS_TRVLTKT_REQUEST SET STATUS = 'X', CHG_ON = SYSDATE, CHG_BY = :chg_by WHERE ID = :id", '', '',
        [':id' => $ticketId, ':chg_by' => (string)$empCode]);

    $tickdets = plainRec(singRec("
        SELECT a.*, " . masterDataLabelSql(MASTER_TRAVEL_MODE, 'a.TRVL_MODE') . " TRVLMODE,
               TO_CHAR(a.TTNT_DEPR_TIME, 'hh24:mi') TTNT_DEPR_TIME, TO_CHAR(a.TTNT_ARVL_TIME, 'hh24:mi') TTNT_ARVL_TIME,
               ddmonyyyy(a.TRVL_DATE) DT
          FROM EPT_BCS_TRVLTKT_REQUEST a
         WHERE a.ID = :id", [':id' => $ticketId]));

    $booked = ($tickdets['TRVL_TKT_ID'] ?? '') != '';
    if ($booked) {
        // Ticket already issued: the travel desk gets a cancellation task (347).
        $t2 = plainRec(singRec("SELECT * FROM EPT_BCS_USER_TASKS WHERE TASK_ID = '347' AND TRAN_CODE = :id", [':id' => $ticketId]));
        executeQry("
            INSERT INTO EPT_BCS_USER_TASKS (ID, TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, AUTH_BY, AUTH_ON, REMARKS,
                TRAN_CODE, REF_TASK_ID, TASK_TYPE, UDF_1, TRAN_DESC, SITE_CODE, EMP_CODE_FOR, CHG_ON, UDF_2, TASK_GRP_DESC, IP_ADDR)
            VALUES (NULL, '347', SYSDATE, :created_by, SYSDATE + 2, 'O', NULL, NULL, NULL,
                :tran_code, NULL, 'A', NULL, :tran_desc, :site_code, :emp_code_for, SYSDATE, NULL, :grp_desc, NULL)", '', '', [
            ':created_by'   => (string)$empCode,
            ':tran_code'    => $ticketId,
            ':tran_desc'    => 'Ticket Cancellation Request From ' . $tickdets['TRVL_FROM_LOC'] . ' To ' . $tickdets['TRVL_TO_LOC'] . ' Dated ' . $tickdets['TRVL_DATE'],
            ':site_code'    => (string)($t2['SITE_CODE'] ?? ''),
            ':emp_code_for' => (string)($t2['EMP_CODE_FOR'] ?? ''),
            ':grp_desc'     => (string)($t2['TASK_GRP_DESC'] ?? ''),
        ]);
    } else {
        // Only a task still open: a closed one keeps the authoriser's remark.
        executeQry("UPDATE EPT_USER_TASKS SET STATUS = 'C', REMARKS = 'Auto Closed , Cancelled Ticket'
                     WHERE TRAN_CODE = :id AND TASK_ID = 346 AND STATUS = 'O'", '', '', [':id' => $ticketId]);
    }

    if (!empty($tickdets['EMP_CODE'])) {
        // Manager of the employee on the ticket (the request only sends ID).
        $name = singRec("SELECT EPT_hr_get_emp_mgr(:emp_code, SYSDATE) EMP_CODE FROM DUAL", [':emp_code' => (string)$tickdets['EMP_CODE']]);
        $manager = !empty($name['EMP_CODE']) ? $name['EMP_CODE'] : findParentOrgEmp($tickdets['EMP_CODE']);

        $empemail = singRec("SELECT EMAIL_ID_OFF FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :emp_code", [':emp_code' => (string)$tickdets['EMP_CODE']]);
        $manageremail = singRec("SELECT EMAIL_ID_OFF FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :emp_code", [':emp_code' => (string)$manager]);
        $managerEmail = (string)($manageremail['EMAIL_ID_OFF'] ?? '');

        if (!isMailSkipped($managerEmail)) {
            $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
            $mailBody = 'Hi<br><br>The Following Ticket has been <b style="color:red">CANCELLED</b>.<br><br>'
                . '<b>Employee :</b> ' . $h(getEmpInfoByCode($tickdets['EMP_CODE'])) . '<br>'
                . '<b>Travel Date :</b> ' . $h($tickdets['DT']) . '<br>'
                . '<b>From & Departure Time :</b> ' . $h($tickdets['TRVL_FROM_LOC']) . ' & ' . $h($tickdets['TTNT_DEPR_TIME']) . '<br>'
                . '<b>To & Arrival Time :</b> ' . $h($tickdets['TRVL_TO_LOC']) . ' & ' . $h($tickdets['TTNT_ARVL_TIME']) . '<br>'
                . '<b>Mode :</b> ' . $h($tickdets['TRVLMODE']) . '<br>'
                . '<b>Via :</b> ' . $h($tickdets['TRVL_FT_NAME']) . ' - ' . $h($tickdets['TRVL_FT_NO']) . '<br>'
                . '<b>Cancelled By :</b> ' . $h(getEmpInfoByCode($tickdets['REQ_BY'])) . '<br><br>'
                . '<br>Regards<br>Admin';

            queueEportalMail(
                'Ticket Cancellation : ' . getEmpInfoByCode($tickdets['EMP_CODE']) . ' dated ' . $tickdets['TRVL_DATE'],
                $mailBody,
                $empemail['EMAIL_ID_OFF'] ?? '',
                'attendance@sdlindia.com,' . $managerEmail,
                'Ticket Booking',
                (string)$empCode
            );
        }
    }

    if (!endQry("Ticket has been cancelled!")) {
        apiResponse(false, "Unable to cancel the ticket.", null, 500);
    }

    // Not booked yet: the travel desk must not book it, so its booking task (347) is closed.
    if (!$booked && !tbCloseTravelDeskTask($ticketId)) {
        apiResponse(true, "Ticket cancelled. The travel desk task could not be closed; please tell the travel desk.");
    }
    apiResponse(true, "Ticket cancelled successfully");
}

apiResponse(false, "Invalid action.", null, 400);
