<?php
/*
 * Outdoor Duty Report as an Excel file. Request: the same filters as gp_report.php.
 */

require_once __DIR__ . "/gp_report_common.php";
require_once __DIR__ . "/../../../vendor/autoload.php";

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

try {
    gpReportRequireAccess((string)$empCode);
    $f = gpReportFilters($data);
    $today = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $rows = array_map(fn($r) => gpReportRowOut($r, $today), gpReportRows((string)$empCode, $f));

    $postText = ['submitted' => 'Submitted', 'due' => 'Not submitted', 'waiting' => 'Duty ahead', 'none' => '-'];
    $reviewText = ['read' => 'Read', 'pending' => 'Not read yet', 'none' => '-'];

    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Outdoor Duty Report');
    $headers = ['Duty Date', 'Employee Name', 'Out Type', 'Purpose', 'Status', 'Approved / Rejected By', 'On', 'Approver Remarks',
                'Post Meeting Remarks', 'Remarks Status', 'Attachments', 'Read by Manager', 'Read On'];
    $lastCol = 'M';
    $sheet->fromArray($headers, null, 'A1');
    $sheet->getStyle("A1:{$lastCol}1")->getFont()->setBold(true);
    $sheet->getStyle("A1:{$lastCol}1")->getFill()->setFillType('solid')->getStartColor()->setRGB('FFE0B2');
    $sheet->freezePane('A2');

    $line = 2;
    foreach ($rows as $r) {
        $values = [
            date('d-M-Y', strtotime($r['date'])), $r['empName'], $r['outTypeText'], $r['purpose'], $r['statusText'],
            $r['authBy'], $r['authOn'], $r['authRemarks'], $r['postText'], $postText[$r['postState']] ?? '',
            $r['files'] ?: '', $reviewText[$r['reviewState']] ?? '', $r['readOn'],
        ];
        foreach ($values as $i => $value) {
            // Stored as text so "=..." typed in remarks is not run as a formula.
            $sheet->setCellValueExplicit([$i + 1, $line], (string)$value, DataType::TYPE_STRING);
        }
        $line++;
    }
    foreach (['A' => 12, 'B' => 24, 'C' => 16, 'D' => 40, 'E' => 14, 'F' => 22, 'G' => 17, 'H' => 30, 'I' => 60, 'J' => 15, 'K' => 11, 'L' => 15, 'M' => 17] as $col => $w) {
        $sheet->getColumnDimension($col)->setWidth($w);
    }
    $sheet->getStyle("D2:{$lastCol}" . max(2, $line - 1))->getAlignment()->setWrapText(true)->setVertical('top');
    $sheet->getStyle("A2:C" . max(2, $line - 1))->getAlignment()->setVertical('top');

    $name = "Outdoor_Duty_Report_{$f['from']}_to_{$f['to']}.xlsx";
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: private, no-store');
    (new Xlsx($spreadsheet))->save('php://output');
    exit;
} catch (Throwable $e) {
    error_log("gp_report_export: " . $e->getMessage());
    header('Content-Type: application/json');
    apiResponse(false, "Unable to export the outdoor duty report.", null, 500);
}
