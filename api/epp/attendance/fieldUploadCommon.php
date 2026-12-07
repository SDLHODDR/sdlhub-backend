<?php
/*
 * Admin > Attendance > Field Upload (old attendance.php, "Field Attendance"): field staff
 * attendance kept in TeamSDL (SFM_EPP_ATTD) for a month and division is brought into EPP
 * (BCS_SFM_ATTD), shown by employee, and processed into attendance by the database job
 * PROCESS_FIELD_ATTENDANCE. Helpers shared by the fieldUpload endpoints.
 */

require_once __DIR__ . "/dailyAttendanceCommon.php";

/** Divisions of the field force (fixed list of the old page): id => name. */
const EPP_FU_DIVISIONS = [
    1 => 'SDL-Vikram', 2 => 'SDL-Vikrant', 3 => 'SDL-India', 4 => 'SDL-Srilanka', 7 => 'SDL Nepal',
    8 => 'SDL-Vistaar', 9 => 'SDLIndia-VR', 10 => 'SDLIndia-VT', 5 => 'SHL-India', 6 => 'SHL-Srilanka',
    11 => 'SDL-Vismay', 12 => 'SDLIndia-VTVI', 13 => 'SHL_Nepal', 19 => 'SDLIndia_AS',
];

/** Division options: [{value, label}] (sorted by name). */
function eppFuDivisions(): array
{
    $out = [];
    foreach (EPP_FU_DIVISIONS as $id => $name) {
        $out[] = ['value' => (string)$id, 'label' => $name];
    }
    usort($out, fn($a, $b) => strcasecmp($a['label'], $b['label']));
    return $out;
}

/** Checks month / division; returns [prd, divsn, fr, to] or answers 400. */
function eppFuFilters(array $in): array
{
    $prd = trim((string)($in['prd'] ?? ''));
    $divsn = trim((string)($in['divsn'] ?? ''));
    $range = preg_match('/^\d{6}$/', $prd) ? eppDaMonthRange($prd) : null;
    $errors = [];
    if (!$range) {
        $errors['prd'] = "Please select the month.";
    }
    if (!ctype_digit($divsn) || !isset(EPP_FU_DIVISIONS[(int)$divsn])) {
        $errors['divsn'] = "Please select the division.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    // Calendar month (the old page used the month's first and last day).
    $fr = substr($prd, 0, 4) . '-' . substr($prd, 4, 2) . '-01';
    return [$prd, $divsn, $fr, date('Y-m-t', strtotime($fr))];
}

/** The month's field attendance in EPP, by employee: [{emp, name, rows: [{date, inTime, outTime, status}]}]. */
function eppFuRows(string $divsn, string $fr, string $to): array
{
    $rows = multiRec(
        "SELECT A.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS NM, TO_CHAR(A.ATTD_DATE, 'YYYY-MM-DD') AS DT,
                A.IN_TIME, A.OUT_TIME, A.STATUS
           FROM BCS_SFM_ATTD A JOIN BCS_EMPLOYEE E ON E.EMP_CODE = A.EMP_CODE
          WHERE A.ATTD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
            AND A.DIVSN_ID = TO_NUMBER(:p_div)
          ORDER BY A.EMP_CODE, A.ATTD_DATE",
        [':p_fr' => $fr, ':p_to' => $to, ':p_div' => $divsn]
    ) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $emp = trim((string)$r['EMP_CODE']);
        if (!isset($out[$emp])) {
            $out[$emp] = ['emp' => $emp, 'name' => trim((string)$r['NM']), 'rows' => []];
        }
        $out[$emp]['rows'][] = [
            'date' => $r['DT'], 'inTime' => trim((string)($r['IN_TIME'] ?? '')),
            'outTime' => trim((string)($r['OUT_TIME'] ?? '')), 'status' => trim((string)($r['STATUS'] ?? '')),
        ];
    }
    return array_values($out);
}
