<?php
/*
 * Task progress per day of one month of the logged-in employee's timesheet,
 * for colouring the Daily Timesheet calendar.
 * Request:  { "month": "YYYY-MM" }
 * Response: { month, days: { "YYYY-MM-DD": { total, completed, state } } }
 *   state  "done"    every task of the day is Completed
 *          "none"    no task is Completed (In Progress / On Hold)
 *          "partial" some tasks are Completed
 * Days without tasks are left out.
 */

require_once __DIR__ . "/tsCommon.php";

try {
    $month = trim((string)($data['month'] ?? ''));
    $first = DateTime::createFromFormat('!Y-m', $month);
    if (!$first || $first->format('Y-m') !== $month) {
        apiResponse(false, "Please select a valid month.", null, 400);
    }

    $rows = multiRec(
        "SELECT TO_CHAR(H.TS_DATE, 'YYYY-MM-DD') AS TS_DAY,
                COUNT(*) AS TOTAL,
                SUM(CASE WHEN T.TASK_STATUS = '" . TS_TASK_COMPLETED . "' THEN 1 ELSE 0 END) AS COMPLETED
           FROM EPT_TIMESHEET H
           JOIN EPT_TIMESHEET_TASK T ON T.TS_ID = H.ID
          WHERE H.EMP_CODE = :EMP_CODE
            AND H.TS_DATE >= TO_DATE(:FROM_DAY, 'YYYY-MM-DD')
            AND H.TS_DATE <  ADD_MONTHS(TO_DATE(:FROM_DAY2, 'YYYY-MM-DD'), 1)
          GROUP BY TO_CHAR(H.TS_DATE, 'YYYY-MM-DD')",
        [
            ':EMP_CODE'  => $empCode,
            ':FROM_DAY'  => $first->format('Y-m-d'),
            ':FROM_DAY2' => $first->format('Y-m-d'),
        ]
    );

    $days = [];
    foreach ($rows as $row) {
        $total = (int)$row['TOTAL'];
        $completed = (int)$row['COMPLETED'];
        $days[$row['TS_DAY']] = [
            "total"     => $total,
            "completed" => $completed,
            "state"     => $completed === $total ? "done" : ($completed === 0 ? "none" : "partial"),
        ];
    }

    apiResponse(true, "Timesheet month loaded.", [
        "month" => $month,
        "days"  => (object)$days,
    ]);
} catch (Throwable $e) {
    tsFail($e, "Unable to load the timesheet month.");
}
