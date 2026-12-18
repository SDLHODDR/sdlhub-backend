<?php

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/../../config/path.php"; // also loads env.php; profileImageUrl()
require_once __DIR__ . "/../../config/profileMask.php";
require_once __DIR__ . "/../../config/hrMasters.php";

header('Content-Type: application/json');

try {

    /* =====================================================
       SESSION VALIDATION
    ===================================================== */

    $empCode = $_SESSION['emp_code'] ?? '';

    if (empty($empCode)) {
        apiResponse(false, "Unauthorized access", null, 401);
        return;
    }

    /* =====================================================
       FAMILY UPDATE WINDOW CHECK
    ===================================================== */

    $canManageFamily = false;

    $familyUpdateParam = singRec("
        SELECT SYS_VAL
        FROM EPT_SYS_PARAM
        WHERE SYS_LBL = 'FAMILY_UPDATE_RANGE'
    ");

    if (!empty($familyUpdateParam['SYS_VAL'])) {

        $dates = explode(',', $familyUpdateParam['SYS_VAL']);

        if (count($dates) === 2) {

            $from = strtotime(trim($dates[0]));
            $to   = strtotime(trim($dates[1]));
            $today = strtotime(date('Y-m-d'));

            if ($from && $to && $today >= $from && $today <= $to) {
                $canManageFamily = true;
            }
        }
    }

    /* =====================================================
       EMPLOYEE DETAILS
    ===================================================== */

    $empInfo = singRec("
        SELECT
            EPT_GET_DEPT_NAME(HR_GET_DEPTCODE_ID(be.DEPT_CODE)) DEPT_NAME,
            HR_GET_DESIGN_NAME(be.DESIGNATION) DESIG_NAME,
            HR_GET_DIVISION_NAME(be.DIVISION) DIVISION_NAME,
            HR_GET_EMP_NAME(MGR.MGR_CODE) REPORT_TO_NAME,
            MGR.MGR_CODE REPORT_TO,
            HEI.ID,
            HEI.DOJ,
            HEI.FNAME,
            HEI.MNAME,
            HEI.LNAME,
            HEI.CELL,
            HEI.COM_EMAIL,
            HEI.PER_EMAIL,
            TO_CHAR(TO_DATE(HEI.DOB),'dd-Mon-yyyy') DOB,
            HEI.GENDER,
            HEI.EMP_CODE,
            HEI.CITY,
            HEI.STATE,
            HEI.ADDRESS,
            HEI.PINCODE,
            HEI.PERMNT_PINCODE,
            HEI.PERMNT_CITY,
            HEI.PERMNT_STATE,
            HEI.PERMNT_ADDRESS,
            be.M_STATUS,
            HEI.BLOOD_GRP,
            be.BLOOD_GRP EPP_BLOOD_GRP,
            TO_CHAR(TO_DATE(HEI.DOJ),'dd-Mon-yyyy') DOJ,
            TO_CHAR(TO_DATE(be.DATE_CONF),'dd-Mon-yyyy') DATE_CONF,
            TRUNC(MONTHS_BETWEEN(SYSDATE, HEI.DOJ)/12)||' Years '||
            MOD(TRUNC(MONTHS_BETWEEN(SYSDATE, HEI.DOJ)),12)||' Months' EXPERIENCE,
            bas.SHFT_LABEL,
            be.GRADE,
            be.UAN_NO,
            be.ESIC_NO,
            be.IT_NO,
            be.AADHAR_NO,
            be.BANK_NAME,
            be.BANK_ACCT,
            be.AC_BRANCH_NAME,
            be.AC_IFSC_NO,
            be.WORK_SITE,
            HEI.TITLE,
            be.BANK_NOMINEE 
        FROM EPT_BCS_EMPLOYEE be
        INNER JOIN EPT_BCS_ATTD_SHIFT bas
            ON be.WORK_SHIFT = bas.SHFT_CODE
        INNER JOIN EPT_HR_EMPLOYEE_INFO HEI
            ON HEI.EMP_CODE = be.EMP_CODE
        -- Reporting manager: from the HRMS organogram. Only when HRMS has none, the
        -- EPP one (REPORT_TO, not kept up to date), if that person is still active.
        LEFT JOIN (
            SELECT E.EMP_CODE,
                   NVL(HR_GET_EMP_MGR(E.EMP_CODE, SYSDATE),
                       CASE WHEN M.EMP_CODE <> E.EMP_CODE THEN M.EMP_CODE END) MGR_CODE
            FROM EPT_BCS_EMPLOYEE E
            LEFT JOIN EPT_BCS_EMPLOYEE M
                ON M.EMP_CODE = E.REPORT_TO
                AND M.STATUS = 'A'
            WHERE E.EMP_CODE = :emp_code2
        ) MGR
            ON MGR.EMP_CODE = be.EMP_CODE
        WHERE HEI.EMP_CODE = :emp_code
        AND NVL(HEI.STATUS,'A') <> 'd'
    ", [':emp_code' => $empCode, ':emp_code2' => $empCode]);

    /* =====================================================
       MARITAL STATUS / BLOOD GROUP NAMES
       Stored as ids (HR_MARITAL, HR_BGROUP). EPP keeps the blood group as text
       ("B+"); it is used when HRMS has none.
    ===================================================== */

    $hrmsConn = db_hrms();
    $maritalStatuses = hrMaritalStatuses($hrmsConn);
    $bloodGroups = hrMaster($hrmsConn, 'blood');

    $empInfo['M_STATUS_NAME'] = $maritalStatuses[(string)($empInfo['M_STATUS'] ?? '')] ?? '';
    $empInfo['BLOOD_GRP_NAME'] = $bloodGroups[(string)($empInfo['BLOOD_GRP'] ?? '')]
        ?? trim((string)($empInfo['EPP_BLOOD_GRP'] ?? ''));
    unset($empInfo['EPP_BLOOD_GRP']);

    /* State names: HR_EMPLOYEE_INFO keeps the GST state code ("27"). The list is also
       the State dropdown of the address form, so a new address saves a code too. */
    $states = hrMaster($hrmsConn, 'state');
    $stateName = static fn($code) => $states[trim((string)$code)] ?? trim((string)$code);
    $empInfo['STATE_NAME'] = $stateName($empInfo['STATE'] ?? '');
    $empInfo['PERMNT_STATE_NAME'] = $stateName($empInfo['PERMNT_STATE'] ?? '');
    $empInfo['STATE_OPTIONS'] = array_map(
        static fn($code, $label) => ['value' => (string)$code, 'label' => ucwords(strtolower($label))],
        array_keys($states), array_values($states)
    );

    /* =====================================================
       PROFILE IMAGE
    ===================================================== */

    $empInfo['PROFILE_IMAGE'] = profileImageUrl($empCode);

    /* =====================================================
       FAMILY DETAILS
    ===================================================== */

    $spouse = singRec("
        SELECT ID, FM_NAME, FM_RELATION,
               -- age from DOB (the stored AGE column is not kept up to date)
               NVL(TO_CHAR(TRUNC(MONTHS_BETWEEN(TRUNC(SYSDATE), TRUNC(DOB)) / 12)), TO_CHAR(AGE)) AGE,
               TO_CHAR(DOB,'dd-Mon-yyyy') DOB,
               AADHAAR, FM_DEP
        FROM EPT_HR_EMP_FAMILY_INFO
        WHERE EMP_CODE = :emp_code
        AND FM_RELATION IN ('Wife','Husband')
        AND NVL(STATUS,'A') <> 'd'
    ", [':emp_code' => $empCode]);

    $children = multiRec("
        SELECT ID, FM_NAME, FM_RELATION,
               -- age from DOB (the stored AGE column is not kept up to date)
               NVL(TO_CHAR(TRUNC(MONTHS_BETWEEN(TRUNC(SYSDATE), TRUNC(DOB)) / 12)), TO_CHAR(AGE)) AGE,
               TO_CHAR(DOB,'dd-Mon-yyyy') DOB,
               AADHAAR, FM_DEP
        FROM EPT_HR_EMP_FAMILY_INFO
        WHERE EMP_CODE = :emp_code
        AND FM_RELATION IN ('Son','Daughter')
        AND NVL(STATUS,'A') <> 'd'
    ", [':emp_code' => $empCode]);

    $father = singRec("
        SELECT ID, FM_NAME, FM_RELATION,
               -- age from DOB (the stored AGE column is not kept up to date)
               NVL(TO_CHAR(TRUNC(MONTHS_BETWEEN(TRUNC(SYSDATE), TRUNC(DOB)) / 12)), TO_CHAR(AGE)) AGE,
               TO_CHAR(DOB,'dd-Mon-yyyy') DOB,
               AADHAAR, FM_DEP
        FROM EPT_HR_EMP_FAMILY_INFO
        WHERE EMP_CODE = :emp_code
        AND FM_RELATION='Father'
        AND NVL(STATUS,'A') <> 'd'
    ", [':emp_code' => $empCode]);

    $mother = singRec("
        SELECT ID, FM_NAME, FM_RELATION,
               -- age from DOB (the stored AGE column is not kept up to date)
               NVL(TO_CHAR(TRUNC(MONTHS_BETWEEN(TRUNC(SYSDATE), TRUNC(DOB)) / 12)), TO_CHAR(AGE)) AGE,
               TO_CHAR(DOB,'dd-Mon-yyyy') DOB,
               AADHAAR, FM_DEP
        FROM EPT_HR_EMP_FAMILY_INFO
        WHERE EMP_CODE = :emp_code
        AND FM_RELATION='Mother'
        AND NVL(STATUS,'A') <> 'd'
    ", [':emp_code' => $empCode]);

    /* =====================================================
       SUCCESS RESPONSE
    ===================================================== */

    /* =====================================================
       MASK KEY DATA UNTIL THE EMAIL OTP IS VERIFIED
    ===================================================== */

    $revealUntil = profileRevealUntil();
    $masked = $revealUntil === 0;

    if ($masked) {
        $empInfo  = maskEmployeeRow($empInfo);
        $spouse   = maskFamilyRow($spouse);
        $father   = maskFamilyRow($father);
        $mother   = maskFamilyRow($mother);
        $children = array_map('maskFamilyRow', $children ?: []);
    }

    apiResponse(true, "Employee profile fetched successfully", [
        "masked" => $masked,
        "reveal_seconds_left" => $masked ? 0 : $revealUntil - time(),
        "employee" => $empInfo,
        "spouse" => $spouse,
        "children" => $children,
        "father" => $father,
        "mother" => $mother,
        // for the Marital Status dropdown of the contact form
        "marital_statuses" => array_map(
            fn($id, $label) => ["value" => (string)$id, "label" => $label],
            array_keys($maritalStatuses),
            $maritalStatuses
        ),
        "permissions" => [
            "can_manage_family" => $canManageFamily
        ]
    ]);

} catch (Throwable $e) {

    logOracleError($e);

    apiResponse(false, "Unable to fetch employee profile.", null, 500);
}
