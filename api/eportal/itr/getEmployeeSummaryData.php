<?php

// Never print PHP warnings into the response: an HTML warning before the JSON
// breaks it, and the IT Return page then shows only "Unable to fetch employee summary."
// Errors are logged (logOracleError) instead.
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/itrTaxRules.php";

function getEmployeeSummaryData(
    $empCode,
    $financialYear = ''
)
{   

    try {

        if (empty($empCode)) {
            return [
                "success" => false,
                "message" => "Employee Code Missing"
            ];
        }

        $empCode = trim($empCode);

        /* =====================================================
        GET EMPLOYEE ID
        ===================================================== */

        $empId = singRec("
            SELECT ID
            FROM EPT_BCS_EMPLOYEE
            WHERE EMP_CODE = :emp_code
        ", [':emp_code' => $empCode])['ID'] ?? null;

        if (!$empId) {

            return [
                "success" => false,
                "message" => "Profile Not Found"
            ];

        }

        /* =====================================================
        CURRENT FY
        ===================================================== */

        $bcs_acct_period = singRec("
            SELECT A.*, TO_CHAR(A.FR_DATE, 'YYYY-MM-DD') AS FY_START, TO_CHAR(A.TO_DATE, 'YYYY-MM-DD') AS FY_END
            FROM EPT_BCS_ACCT_PERIOD A
            WHERE SYSDATE BETWEEN FR_DATE AND TO_DATE 
        "); //CODE = '25-26'

        if (empty($bcs_acct_period)) {

            return [
                "success" => false,
                "message" => "Financial Year Not Found"
            ];
        }

        $fy      = $bcs_acct_period['CODE'] ?? '';
        $finYear = $bcs_acct_period['DESCR'] ?? '';

        if (!empty($financialYear)) {

            $selectedFy = singRec("
                SELECT A.*, TO_CHAR(A.FR_DATE, 'YYYY-MM-DD') AS FY_START, TO_CHAR(A.TO_DATE, 'YYYY-MM-DD') AS FY_END
                FROM EPT_BCS_ACCT_PERIOD A
                WHERE DESCR = :fin_year_in
                OR CODE = :fin_year_in
            ", [':fin_year_in' => $financialYear]);

            if (empty($selectedFy)) {
                return [
                    "success" => false,
                    "message" => "Invalid Financial Year"
                ];
            }

            $fy      = $selectedFy['CODE'];
            $finYear = $selectedFy['DESCR'];
            $bcs_acct_period = $selectedFy;
        }

        $fyStart = $bcs_acct_period['FY_START'];
        $fyEnd   = $bcs_acct_period['FY_END'];

        $cmpArr = [
            '1' => 'SHREE DHOOTAPAPESHWAR LIMITED',
            '2' => 'SOLUMIKS HERBACEUTICALS LIMITED',
            '6' => 'Om Pharmaceuticals Limited'
        ];

        /* =====================================================
        EMPLOYEE DETAILS
        ===================================================== */

        $employee = plainRec(singRec("
            SELECT
                HEI.EMP_CODE,
                HEI.FNAME,
                HEI.MNAME,
                HEI.LNAME,
                TO_CHAR(TO_DATE(HEI.DOB), 'dd-Mon-yyyy') AS DOB,
                TO_CHAR(TO_DATE(HEI.DOB), 'YYYY-MM-DD') AS DOB_ISO,
                HEI.GENDER,
                HBI.PAN_NO,
                HR_GET_DESIGN_NAME(HOD.DESI_ID) AS DESIG_NAME,
                HEI.COMP_ID AS COMPANY
            FROM EPT_HR_EMPLOYEE_INFO HEI

            INNER JOIN EPT_HR_EMP_OFFICE_DET HOD
                ON HOD.EMP_CODE = HEI.EMP_CODE

            INNER JOIN EPT_HR_EMP_BASIC_INFO HBI
                ON HBI.EMP_CODE = HEI.EMP_CODE

            WHERE HEI.EMP_CODE = :emp_code
        ", [':emp_code' => $empCode]));

        if (empty($employee)) {
            return [
                "success" => false,
                "message" => "Employee Details Not Found"
            ];
        }

        /* =====================================================
        REGIME AND RULES
        ===================================================== */

        // Latest row. ROWNUM, not FETCH FIRST: the database is Oracle 11g.
        $emp_regime = singRec("
            SELECT * FROM (
                SELECT *
                FROM EPT_BCS_ITAX_EMP_REGIME
                WHERE EMP_ID = :emp_id
                AND FY = :fin_year
                ORDER BY ID DESC
            ) WHERE ROWNUM = 1
        ", [':emp_id' => $empId, ':fin_year' => $finYear]);

        $regime = ($emp_regime['REGIME'] ?? 'N') === 'O' ? 'O' : 'N';
        $rules = itrRules($fy, $regime);
        $ageCategory = itrAgeCategory($employee['DOB_ISO'] ?? null, $fyEnd);

        $emp_name = trim(preg_replace('/\s+/', ' ',
            ($employee['FNAME'] ?? '') . ' ' .
            ($employee['MNAME'] ?? '') . ' ' .
            ($employee['LNAME'] ?? '')
        ));

        /* =====================================================
        SALARY (EPP payroll, BCS_ALLW_DEDN_ITAX)
        ===================================================== */

        $emp_ad_arr = [];
        foreach (multiRec("
            SELECT AD_CODE, SUM(AMOUNT) AS AMOUNT
            FROM EPT_BCS_ALLW_DEDN_ITAX
            WHERE EMP_CODE = :emp_code
            AND FIN_YEAR = :fin_year
            GROUP BY AD_CODE
        ", [':emp_code' => $empCode, ':fin_year' => $finYear]) as $row) {
            $emp_ad_arr[$row['AD_CODE']] = (float)$row['AMOUNT'];
        }

        $gross_salary = 0.0;
        foreach ($emp_ad_arr as $amount) {
            if ($amount > 0) $gross_salary += $amount;
        }

        $basicSalary = (float)($emp_ad_arr['BAS'] ?? 0);
        $hraAmount   = (float)($emp_ad_arr['HRA'] ?? 0);
        $ptaxPaid    = abs((float)($emp_ad_arr['PTAX'] ?? 0));
        // Employee PF deducted from salary (80C), as the old ePortal filled it in.
        $payrollPf   = abs((float)($emp_ad_arr['PF'] ?? 0)) + abs((float)($emp_ad_arr['VOLPF'] ?? 0));

        /* =====================================================
        PREVIOUS EMPLOYER (FORM 12B), counted when that job
        ended inside this financial year
        ===================================================== */

        // Latest row. ROWNUM, not FETCH FIRST: the database is Oracle 11g.
        $form12b = singRec("
            SELECT * FROM (
                SELECT NAME_PREVEMP, TOTAL_5_6_7, AMOUNT_DEDUCTED_LI_PF, TOTAL_TAX_DEDUCTED
                FROM EPT_BCS_ITAX_12B
                WHERE EMP_ID = :emp_id
                AND TO_PREVEMP BETWEEN TO_DATE(:fy_start, 'YYYY-MM-DD') AND TO_DATE(:fy_end, 'YYYY-MM-DD')
                ORDER BY ID DESC
            ) WHERE ROWNUM = 1
        ", [':emp_id' => $empId, ':fy_start' => $fyStart, ':fy_end' => $fyEnd]);

        $prevSalary  = (float)($form12b['TOTAL_5_6_7'] ?? 0);
        $prevLiPf    = (float)($form12b['AMOUNT_DEDUCTED_LI_PF'] ?? 0);
        $prevTds     = (float)($form12b['TOTAL_TAX_DEDUCTED'] ?? 0);

        $totalSalary = $gross_salary + $prevSalary;

        // Standard deduction (and professional tax) can't be more than the salary.
        $standardDeduction = min($rules['standard_deduction'], $totalSalary);
        $professionalTax   = $regime === 'O' ? min($ptaxPaid, $rules['professional_tax_max']) : 0.0;

        /* =====================================================
        CHAPTER VI-A / SECTION 10 DEDUCTIONS (old regime)
        ===================================================== */

        $deductionRows = multiRec("
            SELECT
                TRIM(C.SUB_SECTION) AS SUB_SECTION,
                A.ITAX_ID,
                A.ITAX_DESC,
                C.LIMIT,
                NVL(B.AMOUNT, 0) AS AMOUNT,
                B.ATTACHMENTS
            FROM EPT_BCS_ITAX_HEADS A
            INNER JOIN EPT_BCS_ITAX_SETUP C
                ON A.ITAX_ID = C.HEAD
            LEFT JOIN EPT_BCS_ITAX_DEDUCTIONS B
                ON A.ITAX_ID = B.HEAD_ID
                AND B.EMP_ID = :emp_id
                AND B.FY = :fin_year
            WHERE UPPER(TRIM(C.SUB_SECTION)) NOT IN ('OTHER INCOME', 'OTHER SECTIONS')
            ORDER BY 1, A.ITAX_DESC
        ", [':emp_id' => $empId, ':fin_year' => $finYear]);

        $sections = [];
        foreach ($deductionRows as $record) {
            $name = $record['SUB_SECTION'];
            $amount = (float)($record['AMOUNT'] ?? 0);
            $description = $record['ITAX_DESC'];

            // PF deducted from salary replaces the PF head.
            if ((int)$record['ITAX_ID'] === 91 && $payrollPf > 0) {
                $amount = $payrollPf;
                $description .= ' (deducted from salary)';
            }

            if ($amount <= 0) continue;

            $sections[$name]['section_name'] = $name;
            $sections[$name]['records'][] = [
                "head_id"        => $record['ITAX_ID'],
                "description"    => $description,
                "limit"          => (float)($record['LIMIT'] ?? 0),
                "entered_amount" => $amount,
                "final_amount"   => $amount,
                "attachment"     => $record['ATTACHMENTS'] ?? ''
            ];
        }

        // LIC / PF the previous employer deducted (Form 12B) also counts under 80C.
        if ($prevLiPf > 0) {
            $name = 'SECTION 80C, 80CCC, 80CCD';
            $sections[$name]['section_name'] = $name;
            $sections[$name]['records'][] = [
                "head_id"        => 0,
                "description"    => "LIC / PF deducted by previous employer (Form 12B)",
                "limit"          => 0,
                "entered_amount" => $prevLiPf,
                "final_amount"   => $prevLiPf,
                "attachment"     => ''
            ];
        }

        $groupedSections = itrApplyDeductionLimits(array_values($sections));

        $totalDeductions = 0.0;
        if ($regime === 'O') {
            foreach ($groupedSections as $section) {
                $totalDeductions += (float)$section['total'];
            }
        }

        /* =====================================================
        HOUSE PROPERTY (SECTION 24) AND OTHER INCOME
        Heads: 95 housing loan interest, 96 rent received,
               109 municipal tax, 110 other income
        ===================================================== */

        $otherIncomeHeads = [];
        foreach (multiRec("
            SELECT A.ITAX_ID, A.ITAX_DESC, NVL(B.AMOUNT, 0) AS AMOUNT, B.AGREEMENT_ATTACH
            FROM EPT_BCS_ITAX_HEADS A
            LEFT JOIN EPT_BCS_ITAX_OTHER_INCOME B
                ON A.ITAX_ID = B.HEAD_ID
                AND B.EMP_ID = :emp_id
                AND B.FY = :fin_year
            WHERE A.ITAX_ID IN (
                SELECT HEAD FROM EPT_BCS_ITAX_SETUP WHERE SUB_SECTION = 'OTHER INCOME'
            )
        ", [':emp_id' => $empId, ':fin_year' => $finYear]) as $row) {
            $otherIncomeHeads[(int)$row['ITAX_ID']] = $row;
        }

        $headAmount = fn($id) => max(0, (float)($otherIncomeHeads[$id]['AMOUNT'] ?? 0));
        $headDesc = fn($id, $default) => trim($otherIncomeHeads[$id]['ITAX_DESC'] ?? $default);

        $rentReceived = $headAmount(96);
        $municipalTax = $headAmount(109);
        $loanInterest = $headAmount(95);
        $otherIncome  = $headAmount(110);

        $houseProperty = itrHouseProperty($rentReceived, $municipalTax, $loanInterest, $regime, $rules);
        $total_other_income = $houseProperty['income'] + $otherIncome;

        // Lines for the preview; "(-)" lines are type DEDUCTION.
        $formatted_other_income = [];
        $addLine = function ($id, $description, $amount, $type) use (&$formatted_other_income, $otherIncomeHeads) {
            if ($amount == 0) return;
            $formatted_other_income[] = [
                "head_id"     => $id,
                "description" => $description,
                "amount"      => round(abs($amount), 2),
                "type"        => $type,
                "attachment"  => $otherIncomeHeads[$id]['AGREEMENT_ATTACH'] ?? ''
            ];
        };

        if ($rentReceived > 0) {
            $addLine(96, $headDesc(96, 'Rent received'), $rentReceived, "INCOME");
            $addLine(109, $headDesc(109, 'Municipal tax'), min($municipalTax, $rentReceived), "DEDUCTION");
            $addLine(0, "Standard deduction 30% (section 24(a))", $houseProperty['standard_deduction'], "DEDUCTION");
        }
        $addLine(95, $headDesc(95, 'Interest on housing loan') . ($rentReceived > 0 ? '' : ' (self-occupied)'),
            $houseProperty['interest_allowed'], "DEDUCTION");

        // A loss above the legal limit, or not allowed in the new regime, is shown as added back.
        $linesTotal = 0.0;
        foreach ($formatted_other_income as $line) {
            $linesTotal += $line['type'] === 'DEDUCTION' ? -$line['amount'] : $line['amount'];
        }
        $adjustment = round($houseProperty['income'] - $linesTotal, 2);
        if ($adjustment > 0) {
            $addLine(0, $regime === 'O'
                ? "House property loss above Rs 2,00,000 (not allowed)"
                : "House property loss / interest not allowed in the new regime", $adjustment, "INCOME");
        }

        $addLine(110, $headDesc(110, 'Other income'), $otherIncome, "INCOME");

        /* =====================================================
        HRA EXEMPTION (old regime), month-wise per rent period
        ===================================================== */

        $exemptions = multiRec("
            SELECT ID, MONTHLY_RENT, ANNUAL_RENT, CITY, LANDLORD_PAN, FROM_MONTH, TO_MONTH
            FROM EPT_BCS_ITAX_EXEMPTION
            WHERE EMP_ID = :emp_id
            AND FY = :fy
            ORDER BY ID
        ", [':emp_id' => $empId, ':fy' => $fy]);

        $empExemptions = [];
        $rentPeriods = [];
        $metroRent = 0.0;
        $nonMetroRent = 0.0;

        foreach ($exemptions as $row) {
            $isMetro = strcasecmp(trim($row['CITY'] ?? ''), 'Metro') === 0;
            $rent = (float)($row['ANNUAL_RENT'] ?? 0);
            if ($isMetro) $metroRent += $rent; else $nonMetroRent += $rent;

            // FROM_MONTH / TO_MONTH are stored as text ("YYYY-MM-DD").
            $toIso = fn($v) => ($v && strtotime($v)) ? date('Y-m-d', strtotime($v)) : '';

            $rentPeriods[] = [
                'from'  => $toIso($row['FROM_MONTH'] ?? ''),
                'to'    => $toIso($row['TO_MONTH'] ?? ''),
                'rent'  => $rent,
                'metro' => $isMetro,
            ];

            $empExemptions[] = [
                "monthly_rent" => $row['MONTHLY_RENT'] ?? 0,
                "annual_rent"  => $row['ANNUAL_RENT'] ?? 0,
                "city"         => $row['CITY'] ?? '',
                "landlord_pan" => $row['LANDLORD_PAN'] ?? '',
                "from_month"   => $row['FROM_MONTH'] ?? '',
                "to_month"     => $row['TO_MONTH'] ?? ''
            ];
        }

        $finalhradeduction = $regime === 'O'
            ? itrHraExemption($rentPeriods, $basicSalary, $hraAmount, $fyStart, $fyEnd)
            : 0.0;

        /* =====================================================
        TAXABLE INCOME AND TAX
        ===================================================== */

        $net_taxable_income = $totalSalary + $total_other_income - $standardDeduction;

        if ($regime === 'O') {
            $net_taxable_income -= $finalhradeduction + $professionalTax + $totalDeductions;
        }

        $net_taxable_income = max(0, $net_taxable_income);

        $tax = itrComputeTax($net_taxable_income, $rules, $regime === 'O' ? $ageCategory : '');

        $net_taxable_income = $tax['taxable_income'];
        $final_income_tax   = $tax['tax_after_rebate'] + $tax['surcharge'];
        $education_cess     = $tax['cess'];
        $total_tax_payable  = $tax['total'];

        /* =====================================================
        RESPONSE
        ===================================================== */

        $response = [

                "employee_code"       => $employee['EMP_CODE'] ?? '',
                "employee_name"       => $emp_name,
                "employee_company"    => $cmpArr[$employee['COMPANY']] ?? "-",
                "designation"         => $employee['DESIG_NAME'] ?? '',
                "pan_no"              => $employee['PAN_NO'] ?? '',
                "dob"                 => $employee['DOB'] ?? '',
                "gender"              => ($employee['GENDER'] ?? '') == "1" ? "Male" : "Female",
                "age_category"        => $ageCategory,

                "gross_salary"        => round($gross_salary, 2),
                "previous_employer"   => $form12b['NAME_PREVEMP'] ?? '',
                "previous_salary"     => round($prevSalary, 2),
                "previous_tds"        => round($prevTds, 2),
                "professional_tax"    => round($professionalTax, 2),

                "regime"              => $regime,
                "standard_deduction"  => round($standardDeduction, 2),
                "financial_year"      => $finYear,
                "rules_year"          => $rules['fy'],
                "rules_assumed"       => $rules['assumed'],

                "deduction_sections"  => $groupedSections,
                "total_deductions"    => round($totalDeductions, 2),
                "other_income"        => $formatted_other_income,
                "other_income_total"  => round($total_other_income, 2),
                "house_property"      => $houseProperty,

                "exemptions"          => $empExemptions,

                "hra_deduction"       => round($finalhradeduction, 2),
                "net_taxable_income"  => round($net_taxable_income, 2),

                "slab_tax"            => $tax['slab_tax'],
                "rebate_87a"          => $tax['rebate'],
                "surcharge"           => $tax['surcharge'],
                "surcharge_rate"      => $tax['surcharge_rate'],
                // Tax after rebate, including surcharge (cess shown separately).
                "income_tax"          => round($final_income_tax, 2),
                "education_cess"      => round($education_cess, 2),
                "total_tax_payable"   => round($total_tax_payable, 2),

                "basic_salary"        => round($basicSalary, 2),
                "hra_amount"          => round($hraAmount, 2),
                "metro_rent"          => round($metroRent, 2),
                "non_metro_rent"      => round($nonMetroRent, 2)
        ];  

        $response['generated_on'] = date('d-M-Y H:i:s');
        
        return [
            "success" => true,
            "data" => $response
        ];

    } catch (Throwable $e) {

        // Log the real error; users get a plain message, not the database text.
        if (function_exists("logOracleError")) {
            logOracleError($e);
        }

        return [
            "success" => false,
            "message" => "Unable to prepare the employee summary."
        ];
    }
}