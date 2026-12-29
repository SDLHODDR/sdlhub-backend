<?php
/*
 * Reports > Telephone Extension List: active employees and their extension (BCS_EMPLOYEE.TEL_EXTN).
 * Request:  GET                                    the filters:
 *                                                  { departments: [{value, label}], employees: [{value, label, depts: [id, ...]}] }
 *           GET ?show=1[&department=ID,ID,...][&employee=CODE]
 *                                                  the list: [{ empCode, empName, extension, dept }], by name
 *           GET ?show=1&pdf=1[&...]              the same list as a PDF file
 * With departments (one or more, comma separated) and / or an employee: everyone who matches,
 * also without an extension.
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

/**
 * The list as a PDF in the printed extension list's format (A4 portrait): "SHREE DHOOTAPAPESHWAR
 * LIMITED / Extension List", then the departments as blue headings with their employees, in two
 * columns of Employee Name | Extension. A department is not split across columns when it fits in
 * one; the rows shrink (down to a readable minimum) so that the list fits on one page, and only a
 * list too long even then goes on to more pages.
 * $rows: [{ empName, extension, dept }], already in name order.
 */
function telExtPdf(array $rows, string $subtitle): string
{
    require_once __DIR__ . "/../../../vendor/autoload.php";

    // Departments in name order ("Others" for employees without one, last), employees inside by name.
    $groups = [];
    foreach ($rows as $row) {
        $groups[$row['dept'] !== '' ? $row['dept'] : 'Others'][] = $row;
    }
    uksort($groups, fn($a, $b) => ($a === 'Others') <=> ($b === 'Others') ?: strcasecmp($a, $b));

    // Lines of each department block: heading + employees + one empty line after it.
    $blocks = [];
    foreach ($groups as $dept => $emps) {
        $lines = [['type' => 'dept', 'text' => $dept]];
        foreach ($emps as $e) {
            $lines[] = ['type' => 'emp', 'text' => $e['empName'], 'ext' => $e['extension'] !== '' ? $e['extension'] : '-'];
        }
        $lines[] = ['type' => 'gap'];
        $blocks[] = $lines;
    }

    $marginX = 12;
    $gapX = 8;                                   // between the two columns
    $colW = (210 - 2 * $marginX - $gapX) / 2;    // 91 mm
    $nameW = round($colW * 0.7, 1);
    $extW = $colW - $nameW;
    $top = 30;                                   // first line (below the title and the column headings)
    $bottom = 297 - 14;                          // above the footer
    $maxH = 5.0;
    $minH = 3.6;

    // Lines per column so that the blocks fill two columns. $keep: a block that fits in a column is
    // moved whole to the next column; otherwise it continues there under a "(contd.)" heading.
    $fill = function (int $perCol, bool $keep) use ($blocks): array {
        $cols = [[]];
        foreach ($blocks as $lines) {
            $left = $perCol - count(end($cols));
            if ($keep && count($lines) > $left && count($lines) <= $perCol && count(end($cols)) > 0) {
                $cols[] = [];
            }
            foreach ($lines as $line) {
                if (count(end($cols)) >= $perCol) {
                    $cols[] = [];
                    if ($line['type'] === 'gap') continue; // no empty line at the top of a column
                    if ($line['type'] === 'emp') {
                        $cols[array_key_last($cols)][] = ['type' => 'dept', 'text' => $lines[0]['text'] . ' (contd.)'];
                    }
                }
                $cols[array_key_last($cols)][] = $line;
            }
        }
        return $cols;
    };
    // The fewest lines per column that fit everything in two columns (one page): whole departments
    // first, else departments continued; a list too long even at the smallest line goes on to more pages.
    $total = array_sum(array_map('count', $blocks));
    $perColMax = (int)floor(($bottom - $top) / $minH);
    $columns = null;
    $perCol = $perColMax;
    foreach ([true, false] as $keep) {
        for ($n = max(1, (int)ceil($total / 2)); $n <= $perColMax; $n++) {
            if (count($cols = $fill($n, $keep)) <= 2) {
                [$columns, $perCol] = [$cols, $n];
                break 2;
            }
        }
    }
    $columns ??= $fill($perColMax, false);
    $lineH = max($minH, min($maxH, ($bottom - $top) / $perCol));
    $fontSize = round($lineH * 1.9, 1);          // 3.6 mm -> 6.8 pt, 5 mm -> 9.5 pt

    $pdf = new class ('P', 'mm', 'A4', true, 'UTF-8') extends TCPDF {
        public string $subtitle = '';

        public function __construct(...$args)
        {
            parent::__construct(...$args);
            $this->tcpdflink = false; // no "Powered by TCPDF" line
        }

        public function Header(): void
        {
            $this->SetY(9);
            $this->SetFont('helvetica', 'B', 13);
            $this->Cell(0, 6, 'SHREE DHOOTAPAPESHWAR LIMITED', 0, 1, 'L');
            $this->SetFont('helvetica', 'B', 9);
            $this->Cell(90, 5, 'Extension List', 0, 0, 'L');
            $this->SetFont('helvetica', '', 8);
            $this->Cell(0, 5, $this->subtitle, 0, 1, 'R', false, '', 1);
        }

        public function Footer(): void
        {
            $this->SetY(-11);
            $this->SetFont('helvetica', '', 7);
            $this->Cell(93, 4, 'Printed on ' . (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('d-M-Y H:i'), 0, 0, 'L');
            $this->Cell(93, 4, 'Page ' . $this->PageNo() . ' of ' . trim($this->getAliasNbPages()), 0, 0, 'R');
        }
    };
    $pdf->subtitle = $subtitle;
    $pdf->SetTitle('Telephone Extension List');
    $pdf->SetMargins($marginX, $top, $marginX);
    $pdf->SetAutoPageBreak(false);
    $pdf->setCellPaddings(1, 0, 1, 0);
    $pdf->SetLineWidth(0.2);

    $blue = [31, 106, 196];
    foreach ($columns as $i => $lines) {
        $side = $i % 2;
        if ($side === 0) {
            $pdf->AddPage();
        }
        $x = $marginX + $side * ($colW + $gapX);

        // Column headings
        $pdf->SetXY($x, $top - $lineH - 1);
        $pdf->SetFont('helvetica', 'B', $fontSize);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Cell($nameW, $lineH + 1, 'Employee Name', 1, 0, 'L');
        $pdf->Cell($extW, $lineH + 1, 'Extension', 1, 0, 'C');

        $y = $top;
        foreach ($lines as $line) {
            $pdf->SetXY($x, $y);
            if ($line['type'] === 'dept') {
                $pdf->SetFont('helvetica', 'B', $fontSize + 1);
                $pdf->SetTextColor(...$blue);
                $pdf->Cell($nameW, $lineH, $line['text'], 'LTR', 0, 'L', false, '', 1);
                $pdf->Cell($extW, $lineH, '', 'LTR', 0);
            } elseif ($line['type'] === 'emp') {
                $pdf->SetFont('helvetica', 'B', $fontSize);
                $pdf->SetTextColor(0, 0, 0);
                $pdf->Cell($nameW, $lineH, $line['text'], 1, 0, 'L', false, '', 1);
                $pdf->Cell($extW, $lineH, $line['ext'], 1, 0, 'C', false, '', 1);
            } else {
                $pdf->Cell($nameW, $lineH, '', 1, 0);
                $pdf->Cell($extW, $lineH, '', 1, 0);
            }
            $y += $lineH;
        }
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
        $employee = $employee === 'ALL' ? '' : $employee;
        $deptIds = $department === '' || in_array('ALL', explode(',', $department), true)
            ? [] : array_values(array_unique(array_map('trim', explode(',', $department))));
        foreach ($deptIds as $id) {
            if (!ctype_digit($id)) {
                apiResponse(false, "Invalid department selected.", null, 400);
            }
        }

        $where = "E.STATUS = 'A'";
        $binds = [];
        $deptIn = '';      // the chosen departments, for the filter and for each row's department
        $deptBinds = [];
        if ($deptIds) {
            foreach ($deptIds as $i => $id) {
                $deptBinds[":p_dept{$i}"] = $id;
            }
            $deptIn = " AND O.DEPT_ID IN (" . implode(', ', array_keys($deptBinds)) . ")";
            $where .= " AND EXISTS (SELECT 1 FROM EPT_HR_EMP_OFFICE_DET O
                                     WHERE O.EMP_CODE = E.EMP_CODE AND " . TEL_EXT_CURRENT . $deptIn . ")";
            $binds += $deptBinds;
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
            'dept'      => trim((string)($r['DEPT_DESC'] ?? '')),
        ], telExtRows(
            "SELECT E.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS EMP_NAME, TRIM(E.TEL_EXTN) AS TEL_EXTN,
                    (SELECT MIN(TRIM(D.DEPT_DESC)) FROM EPT_HR_EMP_OFFICE_DET O
                       JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = O.DEPT_ID
                      WHERE O.EMP_CODE = E.EMP_CODE AND " . TEL_EXT_CURRENT . $deptIn . ") AS DEPT_DESC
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
            if ($deptIds) {
                $names = array_map(fn($r) => trim((string)$r['DEPT_DESC']), telExtRows(
                    "SELECT DEPT_DESC FROM EPT_HR_DEPARTMENT O WHERE 1 = 1" . $deptIn . " ORDER BY DEPT_DESC",
                    $deptBinds
                ));
                $subtitle = (count($names) > 1 ? 'Departments: ' : 'Department: ') . implode(', ', $names);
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
