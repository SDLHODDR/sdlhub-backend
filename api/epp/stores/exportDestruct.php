<?php
/*
 * Destruction Stock: a destruction's lines as an Excel file (the old page's Export to Excel).
 * Request:  GET ?id=<TRAN_ID>[&task=1]
 * Response: <TRAN_ID>.xlsx, or the usual JSON error
 */

require_once __DIR__ . "/destructCommon.php";
require_once __DIR__ . "/../../../vendor/autoload.php";

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

try {
    eppSdsAccess($empCode);
    $site = eppTaskSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';
    $loaded = $id !== '' ? eppSdsLoad($id) : null;
    if (!$loaded || (!$fromTask && $loaded['adj']['site'] !== $site)) {
        apiResponse(false, "Destruction {$id} wasn't found for the chosen company.", null, 404);
    }
    $adj = $loaded['adj'];
    $dmy = fn($iso) => $iso === '' ? '' : DateTime::createFromFormat('!Y-m-d', $iso)->format('d-M-Y');

    $book = new Spreadsheet();
    $sheet = $book->getActiveSheet();
    $sheet->setTitle('Destruction');
    $sheet->fromArray([
        ['Destruction Stock', $adj['tranId']],
        ['Date', $dmy($adj['tranDate'])],
        ['Item Series', $adj['itemSerName']],
        ['Remark', $adj['remarks']],
        ['Status', $adj['statusText']],
        [],
        ['Item Code', 'Description', 'Lot No', 'Bin No', 'Balance', 'Quantity', 'Actual Qty', 'Unit', 'Rate', 'MRP',
         'Amount', 'MRP Value', 'Mfg Date', 'Exp Date', 'Reason'],
    ], null, 'A1', true);
    $sheet->getStyle('A1:A5')->getFont()->setBold(true);
    $sheet->getStyle('A7:O7')->getFont()->setBold(true);

    $row = 8;
    $tot = 0.0;
    $totMrp = 0.0;
    $num = fn($v) => $v === '' ? null : (float)$v;
    foreach ($loaded['lines'] as $l) {
        $sheet->fromArray([
            $l['itemCode'], $l['descr'], $l['lot'], $l['bin'], $num($l['balance']), $num($l['quantity']), $num($l['actQty']),
            $l['unit'], $num($l['rate']), $num($l['mrp']), $num($l['amount']), $num($l['mrpAmount']),
            $dmy($l['mfgDate']), $dmy($l['expDate']), $l['reason'],
        ], null, "A{$row}", true);
        // Codes and lots stay text (leading zeros).
        foreach (['A' => $l['itemCode'], 'C' => $l['lot'], 'D' => $l['bin']] as $col => $v) {
            $sheet->setCellValueExplicit("{$col}{$row}", $v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
        $tot += (float)$l['amount'];
        $totMrp += (float)$l['mrpAmount'];
        $row++;
    }
    $sheet->setCellValue("J{$row}", 'Total');
    $sheet->setCellValue("K{$row}", round($tot, 2));
    $sheet->setCellValue("L{$row}", round($totMrp, 2));
    $sheet->getStyle("J{$row}:L{$row}")->getFont()->setBold(true);
    $sheet->getStyle("E8:G{$row}")->getNumberFormat()->setFormatCode('0.000');
    $sheet->getStyle("I8:L{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
    foreach (range('A', 'O') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    $file = preg_replace('/[^A-Za-z0-9_-]/', '_', $adj['tranId']) . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('Cache-Control: max-age=0');
    (new Xlsx($book))->save('php://output');
    exit;
} catch (Throwable $e) {
    error_log("exportDestruct: " . $e->getMessage());
    apiResponse(false, "Unable to export the destruction. Please try again.", null, 500);
}
