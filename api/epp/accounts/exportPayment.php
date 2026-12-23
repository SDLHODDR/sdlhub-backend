<?php
/*
 * Accounts > Lists/Reports > Payment: every row of the search as an Excel file (old reports/export_account.php).
 * Request:  GET ?type&code&from&to[&search&cols[]&sortField&sortOrder]   (the page's filters)
 * Response: the .xlsx file; errors as JSON.
 */

require_once __DIR__ . "/payListCommon.php";
require_once __DIR__ . "/../../../vendor/autoload.php";

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

try {
    eppPylAccess($empCode);
    $rows = eppPylAll($_GET);
    $party = trim((string)($_GET['code'] ?? ''));
    foreach (eppPylParties(trim((string)($_GET['type'] ?? ''))) as $o) {
        if ($o['value'] === $party) {
            $party = $o['label'];
        }
    }
    $book = new Spreadsheet();
    $sheet = $book->getActiveSheet();
    $sheet->setTitle('Payments');
    $sheet->setCellValue('A1', "Payment Voucher: {$party}");
    $show = fn($d) => date('d-M-Y', strtotime(eppPylDate((string)$d)));
    $sheet->setCellValue('A2', 'From ' . $show($_GET['from'] ?? '') . ' to ' . $show($_GET['to'] ?? '')
        . (count($rows) >= EPP_PYL_EXPORT_MAX ? ' (first ' . EPP_PYL_EXPORT_MAX . ' rows)' : ''));
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
    $col = 1;
    foreach (EPP_PYL_COLS as $k => [, $kind, $head]) {
        $sheet->setCellValue([$col, 4], $head);
        $sheet->getColumnDimensionByColumn($col)->setAutoSize(true);
        $col++;
    }
    $sheet->getStyle('A4:J4')->getFont()->setBold(true);
    $r = 5;
    foreach ($rows as $row) {
        $col = 1;
        foreach (EPP_PYL_COLS as $k => [, $kind]) {
            $v = $row[$k];
            $sheet->setCellValue([$col, $r], $kind === 'num' && $v !== '' ? (float)$v : $v);
            $col++;
        }
        $r++;
    }
    $sheet->getStyle("D5:E{$r}")->getNumberFormat()->setFormatCode('#,##0.00');
    $sheet->freezePane('A5');
    $file = preg_replace('/[^A-Za-z0-9._-]/', '_', 'Payments_' . trim((string)($_GET['code'] ?? ''))) . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('X-Content-Type-Options: nosniff');
    (new Xlsx($book))->save('php://output');
    exit;
} catch (Throwable $e) {
    error_log("exportPayment: " . $e->getMessage());
    apiResponse(false, "Unable to export the payments. Please try again.", null, 500);
}
