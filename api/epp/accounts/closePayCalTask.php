<?php
/*
 * Statutory Calendar task: closes it with what was done (old pay_calendar_sv.php?closeTask /
 * ?closeTaskPay).
 * Request:  POST multipart { task (BCS_USER_TASKS.ID), action,
 *             "pay_cal" task:          action close | forward (Payment type only),
 *                                      REF_DATE (YYYY-MM-DD), REF_NO, AMOUNT (Payment type), REMARKS, DOC (file, optional)
 *             "pay_cal_payment" task:  action pay, TRAN_DATE (YYYY-MM-DD), TRAN_ID }
 * Response: { task, item, entry } reloaded.
 * The task is closed (C) as by Authorize; the due item gets status C (closed / paid) or P
 * (forwarded): then a "pay_cal_payment" task is raised for it, referring to this one.
 */

require_once __DIR__ . "/payCalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppPcalAccess($empCode);

$stored = [];
try {
    $taskId = trim((string)($_POST['task'] ?? ''));
    $t = eppPcalTask($taskId, $empCode);
    $task = $t['task'];
    $item = $t['item'];
    if ($task['status'] !== 'O') {
        apiResponse(false, "This task is already closed.", null, 409);
    }
    if (!$task['canDecide']) {
        apiResponse(false, "You can't close this task.", null, 403);
    }
    $action = strtolower(trim((string)($_POST['action'] ?? '')));
    $isPayment = $task['group'] === EPP_PCAL_PAY_TASK;
    $sizes = eppPcalSizes()['BCS_PAY_CAL_TASK'] ?? [];
    $by = eppAcBy($empCode, $sizes['CHG_BY'] ?? 10);
    $errors = [];

    if ($isPayment) {
        if ($action !== 'pay' || $item['status'] !== 'P') {
            apiResponse(false, "This due item isn't waiting for its payment. Please reload.", null, 409);
        }
        $date = eppTsDate($_POST['TRAN_DATE'] ?? '');
        if ($date === '' || $date === false) {
            $errors['TRAN_DATE'] = "Please select the payment date.";
        }
        $payNo = eppTsText($errors, 'TRAN_ID', $_POST['TRAN_ID'] ?? '', 'payment no', $sizes['TRAN_ID'] ?? 10);
        eppTsErrors($errors);

        eppTaskDecide($taskId, 'C', '', $empCode);
        $b = [':p_no' => $payNo, ':p_dt' => $date, ':p_by' => $by, ':p_id' => $item['id']];
        $done = eppItemExec(
            "UPDATE BCS_PAY_CAL_TASK SET TRAN_ID = :p_no, TRAN_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), STATUS = 'C', CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'P'",
            $b
        );
        $message = "Payment saved and task closed.";
    } else {
        if (!in_array($action, ['close', 'forward'], true) || $item['status'] !== 'O') {
            apiResponse(false, "This due item is already done. Please reload.", null, 409);
        }
        $payType = $t['entry']['type'] === 'P';
        if ($action === 'forward' && !$payType) {
            apiResponse(false, "Only a Payment entry can be forwarded for payment.", null, 400);
        }
        $refDate = eppTsDate($_POST['REF_DATE'] ?? '');
        if ($refDate === '' || $refDate === false) {
            $errors['REF_DATE'] = "Please select the reference date.";
        }
        $refNo = eppTsText($errors, 'REF_NO', $_POST['REF_NO'] ?? '', 'reference no', $sizes['REF_NO'] ?? 50);
        $amount = trim((string)($_POST['AMOUNT'] ?? ''));
        if ($amount === '' && $payType) {
            $errors['AMOUNT'] = "Please enter the amount.";
        } elseif ($amount !== '' && ($err = eppItemNumError($amount, $sizes['AMOUNT'] ?? [15, 2], 'amount'))) {
            $errors['AMOUNT'] = $err;
        } elseif ($amount !== '' && (float)$amount < 0) {
            $errors['AMOUNT'] = "Amount can't be negative.";
        }
        $remarks = eppTsText($errors, 'REMARKS', $_POST['REMARKS'] ?? '', 'remarks', $sizes['REMARKS'] ?? 500);
        $files = $errors ? [] : eppUploadFiles('DOC', EPP_UPLOAD_DOCS, 1);
        eppTsErrors($errors);

        eppTaskDecide($taskId, 'C', '', $empCode);
        $doc = null;
        if ($files) {
            $doc = eppUploadStore($files[0], 'statutory_calendar', $item['id'] . '__');
            $stored[] = $doc;
        }
        $b = [
            ':p_no' => $refNo, ':p_dt' => $refDate, ':p_amt' => $amount, ':p_rem' => $remarks, ':p_st' => $action === 'forward' ? 'P' : 'C',
            ':p_by' => $by, ':p_id' => $item['id'],
        ];
        $docSql = '';
        if ($doc !== null) {
            $b[':p_doc'] = $doc;
            $docSql = ', DOC_URL = :p_doc';
        }
        $amt = eppItemNumSql(':p_amt');
        $done = eppItemExec(
            "UPDATE BCS_PAY_CAL_TASK SET REF_NO = :p_no, REF_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), AMOUNT = {$amt}, REMARKS = :p_rem,
                    STATUS = :p_st, CHG_ON = SYSDATE, CHG_BY = :p_by{$docSql}
              WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'O'",
            $b
        );
        $message = "Task closed.";
        if ($done === 1 && $action === 'forward') {
            $newTask = eppTaskRaise(EPP_PCAL_PAY_TASK, $item['id'], $t['entry']['title'], $empCode);
            if ($newTask === null) {
                throw new RuntimeException("Task type " . EPP_PCAL_PAY_TASK . " is not set up.");
            }
            $grp = trim((string)(multiRec("SELECT TASK_GRP_DESC FROM BCS_USER_TASKS WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $taskId])[0]['TASK_GRP_DESC'] ?? ''));
            $b = [':p_ref' => $taskId, ':p_grp' => $grp !== '' ? $grp : $t['entry']['group'], ':p_id' => $newTask];
            eppItemExec("UPDATE BCS_USER_TASKS SET REF_TASK_ID = TO_NUMBER(:p_ref), TASK_GRP_DESC = :p_grp WHERE ID = TO_NUMBER(:p_id)", $b);
            $message = "Task closed and forwarded for payment.";
        }
    }
    if ($done !== 1) {
        eppTsRollback();
        eppUploadDelete($stored);
        apiResponse(false, "This due item was just changed by someone else. Please reload.", null, 409);
    }
    eppTsCommit();

    $reloaded = eppPcalTask($taskId, $empCode);
    unset($reloaded['task']['taskTypeId']);
    apiResponse(true, $message, $reloaded);
} catch (Throwable $e) {
    eppUploadDelete($stored);
    eppAcFail($e, "closePayCalTask", "Unable to close the task. Please try again.");
}
