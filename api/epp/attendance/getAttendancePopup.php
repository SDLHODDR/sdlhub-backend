<?php
/*
 * Data for an attendance popup.
 * Request:  GET ?screen=day|emp|fieldleave&kind=leave|regl|tour|balance&emp=00276&date=2026-12-04[&code=CL]
 * Response:
 *   leave:   { employee, leave: {id, code, fr, to, days, dayType, remarks, status} | null, codes, dayTypes,
 *              balance (of the leave's code) }
 *   balance: { balance: {balance, unapproved, net, min, max, system} }  (code on date)
 *   regl:    { employee, regl: {id, fr, to, regType, attdType, remarks} | null, gpass: {id, remarks} | null,
 *              regTypes, dayTypes, otFlag, hasPunch }
 *   tour:    { employee, tour: {id, fr, to, remarks, status} | null, gpassRemarks }
 */

require_once __DIR__ . "/attendancePopupCommon.php";

$screen = eppAttPopupScreen($empCode, $_GET);
$kind = (string)($_GET['kind'] ?? '');
$date = eppAttDate($_GET['date'] ?? '');
if (!in_array($kind, ['leave', 'regl', 'tour', 'balance'], true) || $date === '') {
    apiResponse(false, "Invalid request.", null, 400);
}
$employee = eppDaEditableEmployee($empCode, trim((string)($_GET['emp'] ?? '')), $screen === 'fieldleave');
$emp = $employee['code'];
$kb = [':p_emp' => $emp, ':p_dt' => $date];

try {
    if ($kind === 'balance') {
        apiResponse(true, "OK", ['balance' => eppApLeaveBalance($emp, $date, trim((string)($_GET['code'] ?? '')))]);
    }

    if ($kind === 'leave') {
        $r = multiRec(
            "SELECT ID, LVE_CODE, STATUS, NO_DAYS, REMARKS, TO_CHAR(LVE_DATE_FR, 'YYYY-MM-DD') AS FR, TO_CHAR(LVE_DATE_TO, 'YYYY-MM-DD') AS TOD
               FROM BCS_EMP_LEAVES WHERE EMP_CODE = :p_emp AND LVE_DATE_FR = TO_DATE(:p_dt, 'YYYY-MM-DD') ORDER BY ID",
            $kb
        );
        $leave = null;
        if (!empty($r)) {
            $x = $r[0];
            $n = (float)($x['NO_DAYS'] ?? 1);
            $leave = [
                'id' => (string)$x['ID'], 'code' => trim((string)$x['LVE_CODE']), 'fr' => $x['FR'], 'to' => $x['TOD'],
                'days' => eppAttDays($n ?: 1), 'dayType' => ($n - floor($n)) == 0.5 ? 'H' : 'F',
                'remarks' => trim((string)($x['REMARKS'] ?? '')), 'status' => trim((string)($x['STATUS'] ?? '')),
            ];
        }
        apiResponse(true, "OK", [
            'employee' => $employee,
            'leave'    => $leave,
            'codes'    => eppApLeaveCodes($emp),
            'dayTypes' => EPP_AP_DAY_TYPES,
            'balance'  => eppApLeaveBalance($emp, $leave['fr'] ?? $date, $leave['code'] ?? ''),
            'remarksMax' => eppApRemarksMax(),
            // Approved (not authorized) leave from the day on: Save authorizes those up to the Upto Date.
            'pending'  => array_values(array_map(
                fn($l) => ['fr' => $l['FR'], 'to' => $l['TOD'], 'days' => (float)$l['NO_DAYS'] ?: 1.0],
                array_filter(
                    eppApLeavesIn($emp, $date, date('Y-m-d', strtotime($date . ' +366 days'))),
                    fn($l) => trim((string)$l['STATUS']) === 'N'
                )
            )),
        ]);
    }

    if ($kind === 'regl') {
        $r = multiRec(
            "SELECT ID, REG_TYPE, ATTD_TYPE, REMARKS, TO_CHAR(TIME_FR, 'YYYY-MM-DD') AS FR, TO_CHAR(TIME_TO, 'YYYY-MM-DD') AS TOD
               FROM BCS_ATTD_REGULARIZE WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD') ORDER BY ID",
            $kb
        );
        $g = multiRec(
            "SELECT ID, REMARKS FROM EPORTAL.EPT_EMPLOYEE_GPASS
              WHERE EMP_CODE = :p_emp AND GPASS_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD') AND STATUS IN ('T', 'A', 'X') ORDER BY ID",
            $kb
        );
        $p = multiRec(
            "SELECT TO_CHAR(IN_TIME, 'HH24:MI') AS IN_TIME FROM BCS_ATTD_REG WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')",
            $kb
        );
        apiResponse(true, "OK", [
            'employee' => $employee,
            'regl'     => empty($r) ? null : [
                'id' => (string)$r[0]['ID'], 'fr' => $r[0]['FR'] ?: $date, 'to' => $r[0]['TOD'] ?: $date,
                'regType' => trim((string)$r[0]['REG_TYPE']), 'attdType' => trim((string)$r[0]['ATTD_TYPE']),
                'remarks' => trim((string)($r[0]['REMARKS'] ?? '')),
            ],
            'gpass'    => empty($g) ? null : ['id' => (string)$g[0]['ID'], 'remarks' => trim((string)($g[0]['REMARKS'] ?? ''))],
            'regTypes' => array_map(fn($x) => ['value' => trim((string)$x['REG_CODE']), 'label' => trim((string)$x['REG_DESC'])],
                multiRec("SELECT REG_CODE, REG_DESC FROM BCS_ATTD_REG_TYPE ORDER BY REG_ID") ?: []),
            'dayTypes' => EPP_AP_REG_DAY_TYPES,
            'otFlag'   => $employee['otFlag'],
            'hasPunch' => !empty($p) && (string)$p[0]['IN_TIME'] !== '',
        ]);
    }

    // tour
    $r = multiRec(
        "SELECT ID, REMARKS, STATUS, TO_CHAR(FROM_DATE, 'YYYY-MM-DD') AS FR, TO_CHAR(TO_DATE, 'YYYY-MM-DD') AS TOD
           FROM BCS_ATTD_REGULARIZE_TOUR
          WHERE EMP_CODE = :p_emp AND TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN FROM_DATE AND TO_DATE ORDER BY ID",
        $kb
    );
    $g = multiRec(
        "SELECT REMARKS FROM EPORTAL.EPT_EMPLOYEE_GPASS
          WHERE EMP_CODE = :p_emp AND GPASS_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD') AND STATUS = 'A' AND OUT_TYPE = 'TO' ORDER BY ID",
        $kb
    );
    apiResponse(true, "OK", [
        'employee'     => $employee,
        'tour'         => empty($r) ? null : [
            'id' => (string)$r[0]['ID'], 'fr' => $r[0]['FR'], 'to' => $r[0]['TOD'],
            'remarks' => trim((string)($r[0]['REMARKS'] ?? '')), 'status' => trim((string)($r[0]['STATUS'] ?? '')),
        ],
        'gpassRemarks' => trim((string)($g[0]['REMARKS'] ?? '')),
    ]);
} catch (Throwable $e) {
    error_log("getAttendancePopup: " . $e->getMessage());
    apiResponse(false, "Unable to load. Please try again.", null, 500);
}
