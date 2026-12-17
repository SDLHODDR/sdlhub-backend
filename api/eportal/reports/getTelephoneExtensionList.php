<?php
/*
 * Reports > Telephone Extension List: active employees and their extension (BCS_EMPLOYEE.TEL_EXTN).
 * Request:  GET                                    the filters:
 *                                                  { departments: [{value, label}], employees: [{value, label, depts: [id, ...]}] }
 *           GET ?show=1[&department=ID][&employee=CODE]
 *                                                  the list: [{ empCode, empName, extension }], by name
 *           GET ?show=1&pdf=1[&...]              the same list as a PDF file
 * With a department and / or an employee: everyone who matches, also without an extension.
 * Either filter can be ALL: every active employee (of the other filter, when that is chosen).
 * Without a filter: only the employees who have an extension.
 * The department is the employee's current one (EPT_HR_EMP_OFFICE_DET).
 */

require_once __DIR__ . "/../masters/mastersCommon.php"; // session, DB, $empCode, menu access check

header("Content-Type: application/json");

/** Rows of a query. Throws when it fails (multiRec() would return an empty list, shown as "no records"). */
function telExtRows(string $sql, array $binds = []): array
{
    global $sql___func___con;

    $stmt = $sql___func___con ? oci_parse($sql___func___con, $sql) : false;
    if (!$stmt) {
        throw new RuntimeException("Unable to prepare the telephone extension query.");
    }
    oci_set_prefetch($stmt, 1000);
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name]);
    }
    if (!@oci_execute($stmt)) {
        throw new RuntimeException(oci_error($stmt)['message'] ?? "The telephone extension query failed.");
    }
    $rows = [];
    while ($row = oci_fetch_assoc($stmt)) {
        $rows[] = $row;
    }
    oci_free_statement($stmt);
    return $rows;
}

/** The list as a PDF (A4; title, filter and column headings on every page). */
function telExtPdf(array $rows, string $subtitle): string
{
    require_once __DIR__ . "/../../../vendor/autoload.php";

    $pdf = new class ('P', 'mm', 'A4', true, 'UTF-8') extends TCPDF {
        public const WIDTHS = [20, 120, 46]; // mm, the page width between the margins
        public string $subtitle = '';

        public function __construct(...$args)
        {
            parent::__construct(...$args);
            $this->tcpdflink = false; // no "Powered by TCPDF" line
        }

        public function Header(): void
        {
            $this->SetY(10);
            $this->SetFont('helvetica', 'B', 14);
            $this->Cell(0, 7, 'Telephone Extension List', 0, 1, 'C');
            $this->SetFont('helvetica', '', 9);
            $this->Cell(0, 5, $this->subtitle, 0, 1, 'C', false, '', 1); // 1: squeezed when too long
            $this->SetY(25);
            $this->SetFont('helvetica', 'B', 10);
            $this->SetFillColor(230, 230, 230);
            $this->setCellPaddings(1, 0, 1, 0); // in line with the rows below
            $this->Cell(self::WIDTHS[0], 7, 'Sr. No.', 1, 0, 'C', true);
            $this->Cell(self::WIDTHS[1], 7, 'Employee Name', 1, 0, 'L', true);
            $this->Cell(self::WIDTHS[2], 7, 'Extension No.', 1, 1, 'C', true);
        }

        public function Footer(): void
        {
            $this->SetY(-12);
            $this->SetFont('helvetica', '', 8);
            $this->Cell(93, 5, 'Printed on ' . (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('d-M-Y H:i'), 0, 0, 'L');
            $this->Cell(93, 5, 'Page ' . $this->PageNo() . ' of ' . trim($this->getAliasNbPages()), 0, 0, 'R');
        }
    };
    $pdf->subtitle = $subtitle;
    $pdf->SetTitle('Telephone Extension List');
    $pdf->SetMargins(12, 32, 12);
    $pdf->SetAutoPageBreak(true, 16);
    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 10);
    foreach ($rows as $i => $row) {
        $extension = $row['extension'] !== '' ? $row['extension'] : '-';
        $pdf->Cell($pdf::WIDTHS[0], 6.5, (string)($i + 1), 1, 0, 'C');
        $pdf->Cell($pdf::WIDTHS[1], 6.5, $row['empName'], 1, 0, 'L', false, '', 1);
        $pdf->Cell($pdf::WIDTHS[2], 6.5, $extension, 1, 1, 'C', false, '', 1);
    }
    return $pdf->Output('', 'S');
}

const TEL_EXT_CURRENT = "SYSDATE BETWEEN O.EFFEC_FROM AND NVL(O.EFFEC_TO, DATE '3000-01-01')";

try {
    mastersRequireMenu('eportal/telephone-extension-list', $empCode);

    /* ---------- the list ---------- */

    if (($_GET['show'] ?? '') === '1') {
        $department = trim((string)($_GET['department'] ?? ''));
        $employee = trim((string)($_GET['employee'] ?? ''));
        $everyone = $department !== '' || $employee !== ''; // also those without an extension
        $department = $department === 'ALL' ? '' : $department;
        $employee = $employee === 'ALL' ? '' : $employee;
        if ($department !== '' && !ctype_digit($department)) {
            apiResponse(false, "Invalid department selected.", null, 400);
        }

        $where = "E.STATUS = 'A'";
        $binds = [];
        if ($department !== '') {
            $where .= " AND EXISTS (SELECT 1 FROM EPT_HR_EMP_OFFICE_DET O
                                     WHERE O.EMP_CODE = E.EMP_CODE AND O.DEPT_ID = :p_dept AND " . TEL_EXT_CURRENT . ")";
            $binds[':p_dept'] = $department;
        }
        if ($employee !== '') {
            $where .= " AND E.EMP_CODE = :p_emp";
            $binds[':p_emp'] = $employee;
        }
        if (!$everyone) {
            $where .= " AND TRIM(E.TEL_EXTN) IS NOT NULL";
        }

        $rows = array_map(fn($r) => [
            'empCode'   => trim((string)$r['EMP_CODE']),
            'empName'   => (string)$r['EMP_NAME'],
            'extension' => (string)($r['TEL_EXTN'] ?? ''),
        ], telExtRows(
            "SELECT E.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS EMP_NAME, TRIM(E.TEL_EXTN) AS TEL_EXTN
               FROM EPT_BCS_EMPLOYEE E
              WHERE {$where}
              ORDER BY UPPER(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME)), E.EMP_CODE",
            $binds
        ));

        if (($_GET['pdf'] ?? '') === '1') {
            if (!$rows) {
                apiResponse(false, "No employees found to export.", null, 404);
            }
            $subtitle = $everyone ? 'All Departments' : 'Employees with an extension';
            if ($department !== '') {
                $name = telExtRows("SELECT DEPT_DESC FROM EPT_HR_DEPARTMENT WHERE DEPT_ID = :p_dept", [':p_dept' => $department]);
                $subtitle = 'Department: ' . trim((string)($name[0]['DEPT_DESC'] ?? $department));
            } elseif ($employee !== '') {
                $subtitle = 'Employee: ' . $employee;
            }
            $content = telExtPdf($rows, $subtitle);
            header("Content-Type: application/pdf");
            header('Content-Disposition: attachment; filename="Telephone_Extension_List.pdf"');
            header("Cache-Control: private, no-store");
            echo $content;
            exit;
        }
        apiResponse(true, "Telephone extensions loaded.", $rows);
    }

    /* ---------- the filters ---------- */

    $departments = array_map(fn($r) => [
        'value' => (string)$r['DEPT_ID'],
        'label' => $r['DEPT_ID'] . ' - ' . trim((string)$r['DEPT_DESC']),
    ], telExtRows("SELECT DEPT_ID, DEPT_DESC FROM EPT_HR_DEPARTMENT ORDER BY DEPT_DESC"));

    // One row per current department of the employee (none: one row without a department).
    $employees = [];
    foreach (telExtRows(
        "SELECT E.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS EMP_NAME, O.DEPT_ID
           FROM EPT_BCS_EMPLOYEE E
           LEFT JOIN EPT_HR_EMP_OFFICE_DET O ON O.EMP_CODE = E.EMP_CODE AND " . TEL_EXT_CURRENT . "
          WHERE E.STATUS = 'A'
          ORDER BY UPPER(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME)), E.EMP_CODE"
    ) as $r) {
        $code = trim((string)$r['EMP_CODE']);
        $employees[$code] ??= ['value' => $code, 'label' => $code . ' - ' . $r['EMP_NAME'], 'depts' => []];
        $dept = (string)($r['DEPT_ID'] ?? '');
        if ($dept !== '' && !in_array($dept, $employees[$code]['depts'], true)) {
            $employees[$code]['depts'][] = $dept;
        }
    }

    apiResponse(true, "Filters loaded.", ['departments' => $departments, 'employees' => array_values($employees)]);
} catch (Throwable $e) {
    logOracleError($e);
    apiResponse(false, "Unable to load the telephone extension list.", null, 500);
}
