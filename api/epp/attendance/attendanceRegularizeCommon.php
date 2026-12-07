<?php
/*
 * Admin > Attendance > Attendance Regularize (old attendance_regularize.php and
 * attendance_sv.php?processReglData): marks a payroll group's employees present (full day)
 * for a date range in one go, as "Month Attendance Regularization", or removes it.
 * Helpers shared by getAttendanceRegularize.php and processAttendanceRegularize.php.
 */

require_once __DIR__ . "/attendancePopupCommon.php";

const EPP_AR_REMARK = 'Month Attendance Regularization';
const EPP_AR_REMARKS = ['Month Attendance Regularization', 'WFH']; // made by this screen (WFH: older runs)
const EPP_AR_MAX_DAYS = 62;

/** Payroll groups of the employees working at the site (as the old page): [{value, label}]. */
function eppArGroups(string $site, string $to): array
{
    if ($site === '' || $to === '') {
        return [];
    }
    return eppItemOpts(multiRec(
        "SELECT DISTINCT E.PROC_GROUP AS V, P.PGRP_DESC AS D
           FROM BCS_EMPLOYEE E JOIN BCS_PAYROLL_GROUPS P ON P.PGRP_CODE = E.PROC_GROUP
          WHERE E.WORK_SITE = :p_site
            AND (E.STATUS = 'A' OR LAST_DAY(TO_DATE(:p_to, 'YYYY-MM-DD')) <= LAST_DAY(E.RELIEVE_DATE))
          ORDER BY 1",
        [':p_site' => $site, ':p_to' => $to]
    ));
}

/**
 * Employees of the group working at the site for the whole range (joined by the from date,
 * not relieved before the end of the to date's month): [{code, name, done}], done = already
 * regularized by this screen on a day of the range.
 */
function eppArEmployees(string $site, string $group, string $fr, string $to): array
{
    $rows = multiRec(
        "SELECT E.EMP_CODE, TRIM(REGEXP_REPLACE(E.EMP_FNAME || ' ' || E.EMP_MNAME || ' ' || E.EMP_LNAME, ' +', ' ')) AS NM,
                (SELECT COUNT(*) FROM BCS_ATTD_REGULARIZE R
                  WHERE R.EMP_CODE = E.EMP_CODE AND R.REMARKS IN ('Month Attendance Regularization', 'WFH')
                    AND R.ATTD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')) AS DONE
           FROM BCS_EMPLOYEE E
          WHERE E.WORK_SITE = :p_site AND E.STATUS = 'A' AND E.PROC_GROUP = :p_grp
            AND E.DATE_JOIN <= TO_DATE(:p_fr, 'YYYY-MM-DD')
            AND NVL(E.RELIEVE_DATE, DATE '3000-01-01') >= LAST_DAY(TO_DATE(:p_to, 'YYYY-MM-DD'))
          ORDER BY E.EMP_CODE",
        [':p_site' => $site, ':p_grp' => $group, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: [];
    return array_map(fn($r) => [
        'code' => trim((string)$r['EMP_CODE']),
        'name' => trim((string)$r['NM']),
        'done' => (int)$r['DONE'] > 0,
    ], $rows);
}

/** Checks site / group / dates of a request; returns [site, group, fr, to] or answers 400. */
function eppArFilters(string $empCode, array $in, bool $needGroup): array
{
    $site = trim((string)($in['site'] ?? ''));
    $group = trim((string)($in['group'] ?? ''));
    $fr = eppAttDate($in['fr'] ?? '');
    $to = eppAttDate($in['to'] ?? '');
    $errors = [];
    if ($fr === '') {
        $errors['fr'] = "Please select the from date.";
    }
    if ($to === '') {
        $errors['to'] = "Please select the to date.";
    } elseif ($fr !== '' && $to < $fr) {
        $errors['to'] = "To date can't be before the from date.";
    } elseif ($fr !== '' && count(eppDaDates($fr, $to)) > EPP_AR_MAX_DAYS) {
        $errors['to'] = "At most " . EPP_AR_MAX_DAYS . " days at a time.";
    }
    if ($site === '') {
        $errors['site'] = "Please select the site.";
    } elseif (!eppAttHasSite($empCode, $site)) {
        $errors['site'] = "Please select one of your sites.";
    }
    if ($needGroup && $group === '') {
        $errors['group'] = "Please select the process group.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    return [$site, $group, $fr, $to];
}
