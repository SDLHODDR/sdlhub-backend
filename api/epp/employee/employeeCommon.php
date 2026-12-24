<?php
/*
 * EPP > System > Employee Master > Employee (old employee.php).
 *
 * Basic Info: the employee as HR keeps it (BCS_EMPLOYEE with the HRMS names, addresses and
 * reporting), read-only. Other Info: the EPP settings of the employee (sites, salary / expense
 * accounts, payroll group, shift, holidays, task authorizers ...), changed here. No approval for
 * these changes (as before).
 *
 * The "employee" task (raised when HR adds an employee) asks for the Other Info to be filled;
 * it is closed (not authorized / rejected) once IBCA site, salary account, cost centre and
 * payroll group are saved.
 *
 * Access: users with the Employee screen (employee.php) may view and change; users whose
 * profiles hold the employee task may view, and change the employee of a task they may close.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_EMP_TASK = 'employee';
const EPP_EMP_TABLES = ['BCS_EMPLOYEE'];
const EPP_EMP_COFF = ['N' => 'NOT APPLICABLE', 'C' => 'COMP-OFF', 'O' => 'OVER TIME'];
const EPP_EMP_FPF = ['N' => 'NOT APPLICABLE', 'Y' => 'APPLICABLE'];
const EPP_EMP_YES_NO = ['Y' => 'Yes', 'N' => 'No'];

/** Other Info fields: name => [label, type, required, options key]. */
const EPP_EMP_OTHER = [
    'EMP_SITE' => ['Employee Site', 'select', false, 'sites'],
    'PAY_SITE' => ['Payment Site', 'select', false, 'sites'],
    'WORK_SITE' => ['Work Site', 'select', false, 'sites'],
    'SITE_CODE_IBCA' => ['IBCA Site', 'select', true, 'sites'],
    'SITE_CODE_PAYMENT' => ['Salary Site', 'select', true, 'sites'],
    'CADRE' => ['Cadre', 'select', false, 'cadres'],
    'ACCT_CODE_SAL' => ['Salary A/c', 'select', true, 'accounts'],
    'CCTR_CODE_SAL' => ['Cost Center', 'select', true, 'cctrs'],
    'ACCT_CODE_EXP' => ['Expense A/c', 'select', false, 'accounts'],
    'ACCT_CODE_EXP_CR' => ['Expense Cr A/c', 'select', false, 'accounts'],
    'PROC_GROUP' => ['Payroll Group', 'select', true, 'payrollGroups'],
    'WORK_SHIFT' => ['Work Shift', 'select', false, 'shifts'],
    'HOL_TBLNO' => ['Holiday Calendar', 'select', false, 'holidays'],
    'COFF_OT_FLAG' => ['Extra Hours', 'select', false, 'extraHours'],
    'SHORT_NAME' => ['Cheque Name', 'text', true, null],
    'WITH_HELD_FPF' => ['FPF Applicability', 'select', false, 'fpf'],
    'TEL_EXTN' => ['Telephone Extension', 'text', false, null], // also ePortal's Telephone Extension List
    'EMP_CODE_ATTD' => ['Attendance', 'select', false, 'employees'],
    'EMP_CODE_PAYROLL' => ['Payroll', 'select', false, 'employees'],
    'QC_ASSIGNEE' => ['QC Assignee', 'select', false, 'employees'],
    'EMP_CODE_ATTD_MAIL' => ['Attendance Mail', 'select', false, 'employees'],
];

/** Saved before the employee task can be closed (as the old Close Task button). */
const EPP_EMP_CLOSE_NEEDS = ['SITE_CODE_IBCA', 'ACCT_CODE_SAL', 'CCTR_CODE_SAL', 'PROC_GROUP'];

/** 'edit' (has the Employee screen) or 'view' (holds the employee task); 403 otherwise. */
function eppEmpAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, 'employee.php', EPP_EMP_TASK, 'employees', $needEdit);
}

/** The select lists of Other Info. */
function eppEmpOptions(): array
{
    return [
        'sites'         => eppVndOpts(multiRec("SELECT SITE_CODE AS V, NVL(DESCR, SH_DESCR) AS D FROM BCS_SITE WHERE STATUS = 'A' ORDER BY SITE_CODE")),
        'cadres'        => eppVndOpts(multiRec("SELECT CADRE_CODE AS V, SH_DESCR AS D FROM BCS_CADRE WHERE STATUS = 'A' ORDER BY CADRE_CODE")),
        'accounts'      => eppVndOpts(multiRec("SELECT ACCT_CODE AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY ACCT_CODE")),
        'cctrs'         => eppVndOpts(multiRec("SELECT CCTR_CODE AS V, DESCR AS D FROM BCS_COSTCTR WHERE STATUS = 'A' ORDER BY CCTR_CODE")),
        'payrollGroups' => eppVndOpts(multiRec("SELECT PGRP_CODE AS V, PGRP_DESC AS D FROM BCS_PAYROLL_GROUPS ORDER BY PGRP_CODE")),
        'shifts'        => eppVndOpts(multiRec("SELECT SHFT_CODE AS V, SHFT_LABEL AS D FROM BCS_ATTD_SHIFT ORDER BY FIN_ENTITY, SHFT_LABEL"), true),
        'holidays'      => eppVndOpts(multiRec("SELECT GROUP_CODE AS V, GROUP_DESC AS D FROM BCS_HOLIDAY_GROUP ORDER BY GROUP_CODE")),
        'extraHours'    => eppVndFixed(EPP_EMP_COFF),
        'fpf'           => eppVndFixed(EPP_EMP_FPF),
        'employees'     => eppVndOpts(multiRec(
            "SELECT EMP_CODE AS V, TRIM(EMP_FNAME || ' ' || EMP_LNAME) AS D FROM BCS_EMPLOYEE WHERE STATUS = 'A' ORDER BY EMP_FNAME, EMP_LNAME"
        )),
    ];
}

/** Employees for the picker: [{code, label, status}]. */
function eppEmpList(): array
{
    return array_map(fn($r) => [
        'code'   => trim((string)$r['EMP_CODE']),
        'label'  => trim((string)$r['EMP_CODE']) . ' - ' . trim(preg_replace('/\s+/', ' ', (string)$r['NAME'])),
        'status' => trim((string)$r['STATUS']),
    ], multiRec("SELECT EMP_CODE, EMP_FNAME || ' ' || EMP_MNAME || ' ' || EMP_LNAME AS NAME, STATUS FROM BCS_EMPLOYEE ORDER BY EMP_CODE") ?: []);
}

/** First column of the first row of a lookup, or '' (a lookup that fails shows blank, as before). */
function eppEmpLookup(string $sql, array $binds): string
{
    try {
        $rows = multiRec($sql, $binds);
        return $rows ? trim((string)reset($rows[0])) : '';
    } catch (Throwable $e) {
        error_log("eppEmpLookup: " . $e->getMessage());
        return '';
    }
}

/** HRMS name of an employee ("Firstname Lastname"), as the old page. */
function eppEmpHrName(string $code): string
{
    if ($code === '') {
        return '';
    }
    $name = eppEmpLookup("SELECT FNAME || ' ' || LNAME AS N FROM hrmslive.HR_EMPLOYEE_INFO WHERE EMP_CODE = :p_code", [':p_code' => $code]);
    return ucwords(strtolower(trim($name)));
}

/** Whom the employee reports to: the head of the parent of their current organogram position. */
function eppEmpReportsTo(string $code): string
{
    try {
        $office = multiRec(
            "SELECT ORG_ID, ORG_LOC_ID FROM (SELECT ORG_ID, ORG_LOC_ID FROM hrmslive.HR_EMP_OFFICE_DET
               WHERE EMP_CODE = :p_code ORDER BY EFFEC_TO DESC) WHERE ROWNUM = 1",
            [':p_code' => $code]
        )[0] ?? null;
        if (!$office) {
            return '';
        }
        $parent = multiRec(
            "SELECT PARENT_ORGID, PARENT_LOCID FROM hrmslive.HR_ORG_LOC_PARENT
              WHERE ORG_ID = :p_org AND ORG_LOC_ID = :p_loc AND SYSDATE BETWEEN EFFEC_FROM AND NVL(EFFEC_TO, DATE '3000-03-01')",
            [':p_org' => $office['ORG_ID'], ':p_loc' => $office['ORG_LOC_ID']]
        )[0] ?? null;
        if (!$parent) {
            return '';
        }
        $head = eppEmpLookup(
            "SELECT HO.EMP_CODE FROM hrmslive.HR_EMPLOYEE_INFO HO JOIN hrmslive.HR_EMP_OFFICE_DET HD ON HD.EMP_CODE = HO.EMP_CODE
              WHERE HD.ORG_ID = :p_org AND HD.ORG_LOC_ID = :p_loc AND HO.STATUS = 'A'
                AND SYSDATE BETWEEN HD.EFFEC_FROM AND NVL(HD.EFFEC_TO, DATE '3000-03-01')",
            [':p_org' => $parent['PARENT_ORGID'], ':p_loc' => $parent['PARENT_LOCID']]
        );
        return eppEmpHrName($head);
    } catch (Throwable $e) {
        error_log("eppEmpReportsTo: " . $e->getMessage());
        return '';
    }
}

/**
 * One employee; null when not found:
 * { code, status, changedOn, changedBy, openTask, name, info: {Basic Info, display values}, basic: {Other Info} }
 */
function eppEmpGet(string $code): ?array
{
    $rows = multiRec(
        "SELECT EMP_CODE, EMP_FNAME, EMP_MNAME, EMP_LNAME, TITLE_ID, EMP_TYPE, DESIGNATION, DEPT_CODE, GRADE,
                STATE_CODE_DOMICILE, NATIONALITY, SEX, M_STATUS, RELIGION, STAN_CODE, ORG_ID, CITIZEN, PROBATION,
                DIVISION, BLOOD_GRP, MOBILE_NO, TEL_NO_EMERG, AADHAR_NO, IT_NO, EMAIL_ID_OFF, EMAIL_ID_PER,
                BANK_CODE, BANK_NAME, AC_BRANCH_NAME, AC_IFSC_NO, BANK_ACCT, BANK_NOMINEE, CUR_TEL1, PER_TEL,
                FPF_NO, PF_NO, PF_NOMINEE, APPRAISER, ESIC_NO, UAN_NO, MEMBER_ID, MAIDEN_NAME, PROBATION_PRD,
                JOINED_AS, EMP_JD_ID, RETIRE_AGE, STATUS, CHG_BY, TO_CHAR(CHG_ON, 'DD-Mon-YYYY') AS CHG_ON_TXT,
                ddmonyyyy(BIRTH_DATE) AS BIRTH_DATE, ddmonyyyy(DATE_JOIN) AS DATE_JOIN, ddmonyyyy(DATE_CONF) AS DATE_CONF,
                ddmonyyyy(RELIEVE_DATE) AS RELIEVE_DATE, ddmonyyyy(GRATUITY_DATE) AS GRATUITY_DATE, "
            . implode(', ', array_keys(EPP_EMP_OTHER)) . "
           FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_code",
        [':p_code' => $code]
    );
    if (empty($rows)) {
        return null;
    }
    $r = array_map(fn($v) => trim((string)($v ?? '')), $rows[0]);
    $empCode = $r['EMP_CODE'];
    $look = fn(string $sql, string $value) => $value === '' ? '' : eppEmpLookup($sql, [':p_v' => $value]);

    $addr = [];
    try {
        $addr = multiRec(
            "SELECT ADDRESS, CITY, STATE, PINCODE, PERMNT_ADDRESS, PERMNT_CITY, PERMNT_STATE, PERMNT_PINCODE
               FROM hrmslive.HR_EMPLOYEE_INFO WHERE EMP_CODE = :p_code",
            [':p_code' => $empCode]
        )[0] ?? [];
    } catch (Throwable $e) {
        error_log("eppEmpGet address: " . $e->getMessage());
    }
    $addr = array_map(fn($v) => trim((string)($v ?? '')), $addr ?: []);
    $state = fn(string $v) => $look("SELECT GSTAT_DESC FROM BCS_GST_STATES WHERE GSTAT_CODE = :p_v", $v);

    $title = $look("SELECT TITLE_DESC FROM BCS_TITLE WHERE TITLE_ID = :p_v", $r['TITLE_ID']);
    $name = trim(preg_replace('/\s+/', ' ', "{$title} {$r['EMP_FNAME']} {$r['EMP_MNAME']} {$r['EMP_LNAME']}"));

    $info = [
        'BIRTH_DATE'    => $r['BIRTH_DATE'],
        'GENDER'        => $look("SELECT GEND_DESC FROM hrmslive.HR_GENDER WHERE GEND_ID = :p_v", $r['SEX']),
        'NATIONALITY'   => $look("SELECT NATN_DESC FROM hrmslive.HR_NATIONALITY WHERE NATN_ID = :p_v", $r['NATIONALITY']),
        'RELIGION'      => $look("SELECT RELI_DESC FROM BCS_RELIGION WHERE RELI_ID = :p_v", $r['RELIGION']),
        'BLOOD_GRP'     => $r['BLOOD_GRP'],
        'M_STATUS'      => $look("SELECT MARI_DESC FROM hrmslive.HR_MARITAL WHERE MARI_ID = :p_v", $r['M_STATUS']),
        'CITIZEN'       => EPP_EMP_YES_NO[$r['CITIZEN']] ?? $r['CITIZEN'],
        'EMP_TYPE'      => $look("SELECT EMP_TYPE FROM hrmslive.HR_EMP_TYPE WHERE ETYPE_ID = :p_v", $r['EMP_TYPE']),
        'MOBILE_NO'     => $r['MOBILE_NO'],
        'TEL_NO_EMERG'  => $r['TEL_NO_EMERG'],
        'AADHAR_NO'     => $r['AADHAR_NO'],
        'IT_NO'         => $r['IT_NO'],
        'EMAIL_ID_OFF'  => $r['EMAIL_ID_OFF'],
        'EMAIL_ID_PER'  => $r['EMAIL_ID_PER'],
        'BANK_CODE'     => $r['BANK_CODE'],
        'BANK_NAME'     => $r['BANK_NAME'],
        'AC_BRANCH_NAME' => $r['AC_BRANCH_NAME'],
        'AC_IFSC_NO'    => $r['AC_IFSC_NO'],
        'BANK_ACCT'     => $r['BANK_ACCT'],
        'BANK_NOMINEE'  => $r['BANK_NOMINEE'],
        'CUR_ADDRESS'   => $addr['ADDRESS'] ?? '',
        'CUR_CITY'      => $addr['CITY'] ?? '',
        'CUR_STATE'     => $state($addr['STATE'] ?? ''),
        'CUR_PIN'       => $addr['PINCODE'] ?? '',
        'CUR_TEL'       => $r['CUR_TEL1'],
        'PER_ADDRESS'   => $addr['PERMNT_ADDRESS'] ?? '',
        'PER_CITY'      => $addr['PERMNT_CITY'] ?? '',
        'PER_STATE'     => $state($addr['PERMNT_STATE'] ?? ''),
        'PER_PIN'       => $addr['PERMNT_PINCODE'] ?? '',
        'PER_TEL'       => $r['PER_TEL'],
        'DIVISION'      => $r['DIVISION'],
        'DEPARTMENT'    => $look("SELECT DEPT_DESC FROM hrmslive.HR_DEPARTMENT WHERE DEPT_CODE = :p_v", $r['DEPT_CODE']),
        'DESIGNATION'   => $look("SELECT DESI_DESC FROM hrmslive.HR_DESIGNATION WHERE DESI_ID = :p_v", $r['DESIGNATION']),
        'GRADE'         => $look("SELECT DESCR FROM BCS_GRADE WHERE GRADE_CODE = :p_v", $r['GRADE']),
        'DOMICILE'      => $look("SELECT DESCR FROM BCS_STATE WHERE STATE_CODE = :p_v", $r['STATE_CODE_DOMICILE']),
        'FPF_NO'        => $r['FPF_NO'],
        'PF_NO'         => $r['PF_NO'],
        'PF_NOMINEE'    => $r['PF_NOMINEE'],
        'APPRAISER'     => $r['APPRAISER'],
        'STATION'       => $look("SELECT DESCR FROM BCS_STATION WHERE STAN_CODE = :p_v", $r['STAN_CODE']),
        'ESIC_NO'       => $r['ESIC_NO'],
        'UAN_NO'        => $r['UAN_NO'],
        'MEMBER_ID'     => $r['MEMBER_ID'],
        'REPORT_TO'     => eppEmpReportsTo($empCode),
        'MAIDEN_NAME'   => $r['MAIDEN_NAME'],
        'ORGANOGRAM'    => $look("SELECT LABEL FROM hrmslive.HR_ORGANOGRAM WHERE ID = :p_v", $r['ORG_ID']),
        'PROBATION'     => EPP_EMP_YES_NO[$r['PROBATION']] ?? $r['PROBATION'],
        'PROBATION_PRD' => $r['PROBATION_PRD'],
        'DATE_CONF'     => $r['DATE_CONF'],
        'JOINED_AS'     => $r['JOINED_AS'],
        'DATE_JOIN'     => $r['DATE_JOIN'],
        'EMP_JD_ID'     => $r['EMP_JD_ID'],
        'RELIEVE_DATE'  => $r['RELIEVE_DATE'],
        'GRATUITY_DATE' => $r['GRATUITY_DATE'],
        'RETIRE_AGE'    => $r['RETIRE_AGE'],
    ];

    $basic = [];
    foreach (array_keys(EPP_EMP_OTHER) as $c) {
        $basic[$c] = $r[$c];
    }
    // Cheque name: the full name until one is saved, as before.
    if ($basic['SHORT_NAME'] === '') {
        $basic['SHORT_NAME'] = trim(preg_replace('/\s+/', ' ', "{$r['EMP_FNAME']} {$r['EMP_MNAME']} {$r['EMP_LNAME']}"));
    }

    return [
        'code'      => $empCode,
        'status'    => $r['STATUS'],
        'changedOn' => $r['CHG_ON_TXT'],
        'changedBy' => $r['CHG_BY'],
        'openTask'  => eppVndOpenTask(EPP_EMP_TASK, $empCode),
        'name'      => $name,
        'info'      => $info,
        'basic'     => $basic,
    ];
}

/** Other Info fields still missing before the employee's task can be closed (labels). */
function eppEmpCloseMissing(string $code): array
{
    $rows = multiRec(
        "SELECT " . implode(', ', EPP_EMP_CLOSE_NEEDS) . " FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_code",
        [':p_code' => $code]
    );
    $missing = [];
    foreach (EPP_EMP_CLOSE_NEEDS as $col) {
        if (trim((string)($rows[0][$col] ?? '')) === '') {
            $missing[] = EPP_EMP_OTHER[$col][0];
        }
    }
    return $missing;
}
