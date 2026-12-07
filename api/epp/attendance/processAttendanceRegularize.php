<?php
/*
 * Attendance Regularize: Process / Delete (old attendance_sv.php?processReglData).
 * Request:  POST { site, group, fr, to, emps: ["00276", ...], action: "A" (process) | "D" (delete) }
 * Response: { message, data: {added, removed, skipped} }
 *
 * In one transaction, for each chosen employee (locked) and each day of the range, as before:
 *  - holidays of the employee's holiday table, days with authorized leave starting that day,
 *    days with a tour starting that day, and days outside joining / relieving are left alone;
 *  - a regularization made by this screen ("Month Attendance Regularization" or "WFH") is
 *    removed with its attendance row; a day with any other regularization is left alone;
 *  - Process then adds a full-day regularization (type P) and a present attendance row.
 * Changed from the old page: a removed day's attendance row is kept (only unlinked) when it
 * has punches, and Process skips a day that already has an attendance row (the old page's
 * insert failed on it). The range is limited to 62 days.
 */

require_once __DIR__ . "/attendanceRegularizeCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppAttAccess($empCode, 'regularize');
[$site, $group, $fr, $to] = eppArFilters($empCode, $data, true);
$action = (string)($data['action'] ?? '');
if (!in_array($action, ['A', 'D'], true)) {
    apiResponse(false, "Invalid request.", null, 400);
}
$chosen = array_values(array_unique(array_map(fn($x) => trim((string)$x), (array)($data['emps'] ?? []))));
if (!$chosen) {
    apiResponse(false, "Please select at least one employee.", null, 400, ['emps' => "Please select at least one employee."]);
}
$allowed = array_column(eppArEmployees($site, $group, $fr, $to), 'code');
$bad = array_diff($chosen, $allowed);
if ($bad) {
    apiResponse(false, "Employee " . reset($bad) . " isn't in this group for these dates. Please reload.", null, 400);
}
$by = mb_substr(mb_strtoupper($empCode), 0, 10);
$dates = eppDaDates($fr, $to);
$range = fn($emp) => [':p_emp' => $emp, ':p_fr' => $fr, ':p_to' => $to];
$col = fn($rows, $k) => array_map(fn($r) => (string)$r[$k], $rows ?: []);

$added = 0;
$removed = 0;
$skipped = 0;

try {
    foreach ($chosen as $emp) {
        eppApLockEmployee($emp);
        $e = multiRec(
            "SELECT WORK_SHIFT, HOL_TBLNO, TO_CHAR(DATE_JOIN, 'YYYY-MM-DD') AS DOJ,
                    TO_CHAR(NVL(RELIEVE_DATE, DATE '3000-01-01'), 'YYYY-MM-DD') AS RLDT
               FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_emp",
            [':p_emp' => $emp]
        )[0];
        $holidays = $col(multiRec(
            "SELECT TO_CHAR(HOL_DATE, 'YYYY-MM-DD') AS D FROM BCS_HOLIDAYS
              WHERE HOL_GRP = :p_hol AND STATUS = 'A' AND HOL_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')",
            [':p_hol' => (string)($e['HOL_TBLNO'] ?? ''), ':p_fr' => $fr, ':p_to' => $to]
        ), 'D');
        $leaves = $col(multiRec(
            "SELECT TO_CHAR(LVE_DATE_FR, 'YYYY-MM-DD') AS D FROM BCS_EMP_LEAVES
              WHERE EMP_CODE = :p_emp AND STATUS = 'A' AND LVE_DATE_FR BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')",
            $range($emp)
        ), 'D');
        $tours = $col(multiRec(
            "SELECT TO_CHAR(FROM_DATE, 'YYYY-MM-DD') AS D FROM BCS_ATTD_REGULARIZE_TOUR
              WHERE EMP_CODE = :p_emp AND FROM_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')",
            $range($emp)
        ), 'D');
        $regs = [];
        foreach (multiRec(
            "SELECT ID, REMARKS, TO_CHAR(ATTD_DATE, 'YYYY-MM-DD') AS D FROM BCS_ATTD_REGULARIZE
              WHERE EMP_CODE = :p_emp AND ATTD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD') ORDER BY ID",
            $range($emp)
        ) ?: [] as $r) {
            $regs[$r['D']][] = $r;
        }
        $attd = [];
        foreach (multiRec(
            "SELECT TO_CHAR(ATTD_DATE, 'YYYY-MM-DD') AS D, CASE WHEN IN_TIME IS NULL AND OUT_TIME IS NULL THEN 0 ELSE 1 END AS PUNCH
               FROM BCS_ATTD_REG WHERE EMP_CODE = :p_emp AND ATTD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')",
            $range($emp)
        ) ?: [] as $r) {
            $attd[$r['D']] = (int)$r['PUNCH'] === 1;
        }

        foreach ($dates as $d) {
            if (in_array($d, $holidays, true) || in_array($d, $leaves, true) || in_array($d, $tours, true)) {
                $skipped++;
                continue;
            }
            $dayRegs = $regs[$d] ?? [];
            if ($dayRegs) {
                $mine = array_filter($dayRegs, fn($r) => in_array(trim((string)$r['REMARKS']), EPP_AR_REMARKS, true));
                if (count($mine) !== count($dayRegs)) {
                    $skipped++;   // another regularization (outdoor, permission ...) stays
                    continue;
                }
                foreach ($mine as $r) {
                    $b = [':p_id' => (string)$r['ID']];
                    eppItemExec("DELETE FROM BCS_ATTD_REGULARIZE WHERE ID = TO_NUMBER(:p_id)", $b);
                }
                $b = [':p_emp' => $emp, ':p_dt' => $d];
                if (eppItemExec(
                    "DELETE FROM BCS_ATTD_REG WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')
                        AND IN_TIME IS NULL AND OUT_TIME IS NULL",
                    $b
                ) > 0) {
                    unset($attd[$d]);
                } else {
                    $b = [':p_emp' => $emp, ':p_dt' => $d];
                    eppItemExec("UPDATE BCS_ATTD_REG SET REG_ID = NULL WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')", $b);
                }
                $removed++;
            }
            if ($action !== 'A') {
                continue;
            }
            if ($d < (string)$e['DOJ'] || $d > (string)$e['RLDT'] || isset($attd[$d])) {
                $skipped++;
                continue;
            }

            $ib = [':p_emp' => $emp, ':p_dt' => $d, ':p_rem' => EPP_AR_REMARK, ':p_by' => $by, ':p_new' => ''];
            $stmt = oci_parse(
                $sql___func___con,
                "INSERT INTO BCS_ATTD_REGULARIZE (ID, EMP_CODE, ATTD_DATE, REG_TYPE, ATTD_TYPE, REMARKS, STATUS, CHG_ON, CHG_BY)
                 VALUES (NULL, :p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), 'P', 'F', :p_rem, 'A', SYSDATE, :p_by)
                 RETURNING ID INTO :p_new"
            );
            foreach ($ib as $k => $v) {
                oci_bind_by_name($stmt, $k, $ib[$k], $k === ':p_new' ? 20 : -1);
            }
            if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
                $m = oci_error($stmt)['message'] ?? 'insert failed';
                oci_free_statement($stmt);
                throw new RuntimeException($m);
            }
            oci_free_statement($stmt);

            $ab = [
                ':p_emp' => $emp, ':p_dt' => $d, ':p_shift' => (string)($e['WORK_SHIFT'] ?? ''),
                ':p_by' => mb_substr($by, 0, 15), ':p_rid' => (string)$ib[':p_new'],
            ];
            eppItemExec(
                "INSERT INTO BCS_ATTD_REG (EMP_CODE, ATTD_DATE, SHIFT, STATUS, WORK_DAYS, CHG_ON, CHG_BY, REG_ID)
                 VALUES (:p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_shift, 'P', 1, SYSDATE, :p_by, TO_NUMBER(:p_rid))",
                $ab
            );
            $added++;
        }
    }
    oci_commit($sql___func___con);
    $msg = $action === 'A'
        ? "Processed: {$added} day(s) regularized" . ($removed ? ", {$removed} redone" : "") . ($skipped ? ", {$skipped} left alone" : "") . "."
        : "Deleted: {$removed} day(s) of regularization removed.";
    apiResponse(true, $msg, ['added' => $added, 'removed' => $removed, 'skipped' => $skipped]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("processAttendanceRegularize: " . $e->getMessage());
    apiResponse(false, "Unable to process. Nothing was changed.", null, 500);
}
