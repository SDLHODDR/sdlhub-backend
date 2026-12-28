<?php
/*
 * Authorizes or rejects an EPP task (the old screens' Authorize / Reject buttons).
 * Request:  POST { id, decision: "C" (authorize) | "X" (reject), remarks }   (remarks required to reject)
 *           extra: what a screen also asks for when authorizing (Work Order: release date, alternates chosen; Work Order Issue: confirm date; Work Order (Contract): release date)
 * Response: the task, reloaded (as getEppTask.php)
 *
 * Authorizing sets the record Active again (from pending); rejecting leaves it pending (vendor
 * masters: back to New) for the maker to correct and send again (which reopens the task).
 */

require_once __DIR__ . "/../common/eppHead.php";
require_once __DIR__ . "/../common/eppTaskFlow.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $id = trim((string)($data['id'] ?? ''));
    $decision = strtoupper(trim((string)($data['decision'] ?? '')));
    $remarks = trim(preg_replace('/\s+/u', ' ', (string)($data['remarks'] ?? '')));

    if (!in_array($decision, ['C', 'X'], true)) {
        apiResponse(false, "Invalid decision.", null, 400);
    }
    if ($decision === 'X' && $remarks === '') {
        apiResponse(false, "Please enter the reason for rejecting.", null, 400, ['remarks' => "Please enter the reason for rejecting."]);
    }
    if (mb_strlen($remarks) > 200) {
        apiResponse(false, "Remarks can be at most 200 characters.", null, 400, ['remarks' => "Remarks can be at most 200 characters."]);
    }

    // The employee task is only closed (as the old Close Task), once its Other Info is filled.
    $loaded = eppTaskLoad($id, $empCode);
    // Vouchers are authorized (and posted) in the old EPP for now.
    if ($loaded && in_array($loaded['group'], EPP_TASK_OLD_EPP_ONLY, true)) {
        apiResponse(false, "Please authorize this voucher in the old EPP; it is posted from there.", null, 400);
    }
    // Receipts, misc and other receipts too (chosen with the user, 2026-12-25): the old EPP posts them (and turns proformas
    // into invoices, recovers employee loans).
    if ($loaded && in_array($loaded['group'], ['receipt', 'misc_receipt', 'other_receipt', 'misc_cr_note_rcp', 'misc_dr_note_rcp', 'recp_dishnr'], true)) {
        apiResponse(false, "Please authorize this receipt in the old EPP; it is posted from there.", null, 400);
    }
    if ($loaded && $loaded['group'] === 'employee') {
        require_once __DIR__ . "/../employee/employeeCommon.php";
        if ($decision !== 'C') {
            apiResponse(false, "This task can only be closed.", null, 400);
        }
        $missing = eppEmpCloseMissing($loaded['tranCode']);
        if ($missing) {
            apiResponse(false, "Please save the employee's " . implode(', ', $missing) . " before closing the task.", null, 400);
        }
    }

    // Enquiry: only while pending, from the enquiry's company (its quotations are numbered there).
    if ($loaded && $loaded['group'] === 'enquiry') {
        require_once __DIR__ . "/../purchase/enquiryCommon.php";
        eppEnqCheckDecide($loaded['tranCode']);
    }
    // Purchase Order: only while pending, from the order's company.
    if ($loaded && $loaded['group'] === 'purc_order') {
        require_once __DIR__ . "/../purchase/poCommon.php";
        eppPoCheckDecide($loaded['tranCode']);
    }
    // PO Amendment: only while pending, from the order's company, and (to authorize) with the order still open.
    if ($loaded && $loaded['group'] === 'po_amnd') {
        require_once __DIR__ . "/../purchase/poAmdCommon.php";
        eppPamCheckDecide($loaded['tranCode'], $decision);
    }
    // Purchase Receipt: only while pending, from the receipt's company, and (to authorize) with the order still open.
    if ($loaded && $loaded['group'] === 'po_receipt') {
        require_once __DIR__ . "/../purchase/prcCommon.php";
        eppPrcCheckDecide($loaded['tranCode'], $decision);
    }
    // Purchase Return: only while pending, from the return's company; a QC-failed return can't be rejected.
    if ($loaded && $loaded['group'] === 'po_return') {
        require_once __DIR__ . "/../purchase/pretCommon.php";
        eppPrtCheckDecide($loaded['tranCode'], $decision);
    }
    // GRN Return: only while pending, from the return's company.
    if ($loaded && $loaded['group'] === 'grn_return') {
        require_once __DIR__ . "/../purchase/grnRetCommon.php";
        eppGrtCheckDecide($loaded['tranCode']);
    }

    // Indent: only while pending, from the indent's company.
    if ($loaded && $loaded['group'] === 'indent') {
        require_once __DIR__ . "/../stores/indentCommon.php";
        eppIndCheckDecide($loaded['tranCode']);
    }
    // Consumption Order: only while pending, from the order's company.
    if ($loaded && $loaded['group'] === 'co_auth') {
        require_once __DIR__ . "/../stores/consOrderCommon.php";
        eppCoCheckDecide($loaded['tranCode']);
    }
    // Adjustment Issue: only while pending, from the adjustment's company.
    if ($loaded && $loaded['group'] === 'ai_conf') {
        require_once __DIR__ . "/../stores/adjIssueCommon.php";
        eppAdiCheckDecide($loaded['tranCode']);
    }
    // Adjustment Receipt: only while pending, from the adjustment's company.
    if ($loaded && $loaded['group'] === 'ar_conf') {
        require_once __DIR__ . "/../stores/adjIssueCommon.php";
        eppAdiCheckDecide($loaded['tranCode'], 'R');
    }
    // Destruction Stock: only while pending, from the destruction's company.
    if ($loaded && $loaded['group'] === 'stock_destruction') {
        require_once __DIR__ . "/../stores/destructCommon.php";
        eppSdsCheckDecide($loaded['tranCode']);
    }
    // Stock Transfer - Site: only while pending, from the transfer's site.
    if ($loaded && $loaded['group'] === 'stock_transfer') {
        require_once __DIR__ . "/../stores/stockTrfCommon.php";
        eppStfCheckDecide($loaded['tranCode']);
    }
    // Consumption Return: only while pending, from the return's company.
    if ($loaded && $loaded['group'] === 'co_isret_conf') {
        require_once __DIR__ . "/../stores/consReturnCommon.php";
        eppCrtCheckDecide($loaded['tranCode']);
    }
    // Material Gatepass (P-Ret): only while pending, from the gatepass's company.
    if ($loaded && $loaded['group'] === 'mat_gpass') {
        require_once __DIR__ . "/../stores/matGpassCommon.php";
        eppMgpCheckDecide($loaded['tranCode']);
    }
    // Dis-Integration: only while pending, from its company.
    if ($loaded && $loaded['group'] === 'dis_int_rcp') {
        require_once __DIR__ . "/../stores/disIntCommon.php";
        eppDinCheckDecide($loaded['tranCode']);
    }
    // QC Table: only while pending.
    if ($loaded && $loaded['group'] === 'qc_table') {
        require_once __DIR__ . "/../qa/qcTableCommon.php";
        eppQctCheckDecide($loaded['tranCode']);
    }
    // Sales Order: only while pending, from the order's company; authorizing needs enough PDC.
    if ($loaded && $loaded['group'] === 'soposo') {
        require_once __DIR__ . "/../sales/soCommon.php";
        eppSoCheckDecide($loaded['tranCode'], $decision);
    }
    // Sales Forecast: only while pending, from the forecast's company.
    if ($loaded && $loaded['group'] === 'sf') {
        require_once __DIR__ . "/../sales/forecastCommon.php";
        eppSfCheckDecide($loaded['tranCode']);
    }
    // SO Despatch: only while pending, from the despatch's company; authorizing needs the sale order still open.
    if ($loaded && $loaded['group'] === 'sales_despatch') {
        require_once __DIR__ . "/../sales/despCommon.php";
        eppSdpCheckDecide($loaded['tranCode'], $decision);
    }
    // Sale Return: only while pending, from the return's company.
    if ($loaded && $loaded['group'] === 'sale_return') {
        require_once __DIR__ . "/../sales/sretCommon.php";
        eppSrtCheckDecide($loaded['tranCode']);
    }
    // SO Amendment: only while pending, from the order's company; authorizing needs the order open and every line still valid.
    if ($loaded && $loaded['group'] === 'so_amd') {
        require_once __DIR__ . "/../sales/soAmdCommon.php";
        eppSamCheckDecide($loaded['tranCode'], $decision);
    }
    // Scheme: only while pending.
    if ($loaded && $loaded['group'] === 'scheme') {
        require_once __DIR__ . "/../sales/schemeCommon.php";
        eppSchCheckDecide($loaded['tranCode']);
    }
    // QC Specification: only while pending.
    if ($loaded && $loaded['group'] === 'quality_spec') {
        require_once __DIR__ . "/../qa/qualitySpecCommon.php";
        eppQspCheckDecide($loaded['tranCode']);
    }
    // Interim Test Master: only while pending.
    if ($loaded && $loaded['group'] === 'intrm_test_mst') {
        require_once __DIR__ . "/../production/itMasterCommon.php";
        eppImtCheckDecide($loaded['tranCode']);
    }
    // BOM: only while pending, from its company.
    if ($loaded && $loaded['group'] === 'bom') {
        require_once __DIR__ . "/../production/bomCommon.php";
        eppBomCheckDecide($loaded['tranCode']);
    }
    // Work Order: only while pending, from its company; authorizing needs the release date (and takes the alternates chosen).
    if ($loaded && $loaded['group'] === 'pnd_wo') {
        require_once __DIR__ . "/../production/workOrderCommon.php";
        $woChecked = eppWoCheckDecide($loaded['tranCode'], $decision, is_array($data['extra'] ?? null) ? $data['extra'] : []);
    }
    // Work Order Issue: "iss_wo" closes by itself once the operation is issued; "mat_wo" only while pending, with the confirm date.
    if ($loaded && $loaded['group'] === 'iss_wo') {
        apiResponse(false, "Please issue the materials from the Work Order Issue page; this task closes once they are issued.", null, 400);
    }
    if ($loaded && $loaded['group'] === 'mat_wo') {
        require_once __DIR__ . "/../production/woIssueCommon.php";
        $wiChecked = eppWiCheckDecide($loaded['tranCode'], $decision, is_array($data['extra'] ?? null) ? $data['extra'] : []);
    }
    // Work Order (Contract): only while pending, from its company; authorizing needs the release date.
    if ($loaded && $loaded['group'] === 'wo_subcontract') {
        require_once __DIR__ . "/../production/woContractCommon.php";
        $scChecked = eppScCheckDecide($loaded['tranCode'], $decision, is_array($data['extra'] ?? null) ? $data['extra'] : []);
    }
    // Interim Test: "intrm_test_release" (Production) and "intrm_test" (QC) close when sent from the page; "intrm_test_conf" only while pending.
    if ($loaded && in_array($loaded['group'], ['intrm_test_release', 'intrm_test'], true)) {
        apiResponse(false, "Please send it from the Interim Test page; this task closes once it is sent.", null, 400);
    }
    if ($loaded && $loaded['group'] === 'intrm_test_conf') {
        require_once __DIR__ . "/../production/interimTestCommon.php";
        $itChecked = eppItCheckDecide($loaded['tranCode']);
    }
    // QC Order: "qc_order" (QC) closes when sent from the page; "qc_conf" only while pending, from its company.
    if ($loaded && $loaded['group'] === 'qc_order') {
        apiResponse(false, "Please send it from the QC Order page; this task closes once it is sent.", null, 400);
    }
    if ($loaded && $loaded['group'] === 'qc_conf') {
        require_once __DIR__ . "/../qa/qcOrderCommon.php";
        $qcoChecked = eppQcoCheckDecide($loaded['tranCode'], $decision);
    }
    // Calibration / Maintenance Test: only while pending, from the instrument's company.
    $itsType = ['qc_instr_cal_test' => 'C', 'qc_instr_maint_test' => 'M'][$loaded['group'] ?? ''] ?? null;
    if ($loaded && $itsType !== null) {
        require_once __DIR__ . "/../qa/instrumentTestCommon.php";
        eppItsCheckDecide(eppItsType($itsType), $loaded['tranCode']);
    }
    // Adhoc Issue Request: only while pending, from its company.
    if ($loaded && $loaded['group'] === 'adhoc_req') {
        require_once __DIR__ . "/../production/adhocReqCommon.php";
        $arChecked = eppArCheckDecide($loaded['tranCode']);
    }
    // Work Order Receipt: "rec_wo" and "conf_rec_wo" close from the receipt page (Send / Partial or Final Receipt).
    if ($loaded && in_array($loaded['group'], ['rec_wo', 'conf_rec_wo'], true)) {
        apiResponse(false, "Please use the Work Order Receipt page; this task closes from there.", null, 400);
    }
    // WO Issue Return: only while pending, from its company.
    if ($loaded && $loaded['group'] === 'mat_wo_ret') {
        require_once __DIR__ . "/../production/woIssueReturnCommon.php";
        $wrChecked = eppWrCheckDecide($loaded['tranCode'], $decision);
    }
    // Allocation Order: issued from its own page (Confirm Issue / Close Order); here only Reject, before anything is issued.
    if ($loaded && $loaded['group'] === 'item_issue') {
        require_once __DIR__ . "/../stores/allocOrderCommon.php";
        eppAloCheckDecide($loaded['tranCode'], $decision);
    }

    // Payroll Voucher Reversal: authorizing needs the voucher still unpaid.
    if ($loaded && $loaded['group'] === 'misc_voucher_rev') {
        require_once __DIR__ . "/../payrollRev/payrollRevCommon.php";
        eppPvrCheckDecide($loaded['tranCode'], $decision);
    }

    // Claims: only at the task's step; Release needs the store employee, Close Task the credit note(s).
    $clmChecked = null;
    if ($loaded && in_array($loaded['group'], ['stk_claim', 'stk_claim_item', 'stk_claim_item_conf', 'stk_claim_cr_note'], true)) {
        require_once __DIR__ . "/../sales/claimCommon.php";
        $clmChecked = eppClmCheckDecide($loaded, $decision, is_array($data['extra'] ?? null) ? $data['extra'] : []);
        if ($remarks === '') {
            apiResponse(false, "Please enter the remarks.", null, 400, ['remarks' => "Please enter the remarks."]);
        }
    }

    // Add Asset: "add_asset" closes when sent from the page; "add_asset_conf" only while the GRN's rows are sent.
    if ($loaded && $loaded['group'] === 'add_asset') {
        apiResponse(false, "Please send it from the Add Asset page; this task closes once it is sent.", null, 400);
    }
    if ($loaded && $loaded['group'] === 'add_asset_conf') {
        require_once __DIR__ . "/../accounts/assetAddCommon.php";
        eppAadCheckDecide($loaded['tranCode']);
    }
    // Asset Register: only while sent.
    if ($loaded && $loaded['group'] === 'asset_register') {
        require_once __DIR__ . "/../accounts/assetRegCommon.php";
        eppAsrCheckDecide($loaded['tranCode']);
    }

    // Dr/Cr Note List: a sale return's credit note, only authorized (with the customer's debit note), at its company.
    $dcnChecked = null;
    if ($loaded && $loaded['group'] === 'so_cr_note') {
        require_once __DIR__ . "/../accounts/drcrNoteCommon.php";
        $dcnChecked = eppDcnCheckDecide($loaded, $decision, is_array($data['extra'] ?? null) ? $data['extra'] : []);
    }

    eppTaskDecide($id, $decision, $remarks, $empCode);
    // Add Asset: authorizing makes the assets; rejecting sends the rows back to the add_asset task.
    if ($loaded && $loaded['group'] === 'add_asset_conf') {
        eppAadDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Asset Register: authorizing sets the asset Active; rejecting sets it back to Not Authorized.
    if ($loaded && $loaded['group'] === 'asset_register') {
        eppAsrDecided($loaded['tranCode'], $decision);
    }
    // Salary Structure: confirms the employee's in-process rows, or sets them back to un-authorized.
    if ($loaded && $loaded['group'] === 'emp_ad') {
        require_once __DIR__ . "/../payroll/salaryCommon.php";
        eppSalDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Loans: authorizing makes the advance payment voucher and sets the loan Active; rejecting sets it back.
    if ($loaded && $loaded['group'] === 'loans') {
        require_once __DIR__ . "/../payroll/loanCommon.php";
        eppLoanDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Monthly AD: confirms the employee's in-process rows, or sets them back to un-authorized.
    if ($loaded && $loaded['group'] === 'month_ad') {
        require_once __DIR__ . "/../payroll/monthlyAdCommon.php";
        eppMoaDecided($loaded['tranCode'], $decision, $empCode);
    }
    // File Label: authorizing opens the associate file; rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'file_label') {
        require_once __DIR__ . "/../fileBin/fileLabelCommon.php";
        eppFlbDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Enquiry: authorizing makes a quotation (and its task) per supplier; rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'enquiry') {
        eppEnqDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Purchase Order: authorizing opens it (and makes the sister site's sale order); rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'purc_order') {
        eppPoDecided($loaded['tranCode'], $decision, $empCode);
    }
    // PO Amendment: authorizing writes the new quantity / rate / tax to the order; rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'po_amnd') {
        eppPamDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Purchase Receipt: authorizing posts the GRN, updates the order and puts the stock in (or QC / bin tasks);
    // rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'po_receipt') {
        eppPrcDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Purchase Return: authorizing moves the stock to rejected, makes the debit note and posts it; rejecting sets it back.
    if ($loaded && $loaded['group'] === 'po_return') {
        eppPrtDecided($loaded['tranCode'], $decision, $empCode);
    }
    // GRN Return: authorizing moves the stock to rejected and reverses the GRN (grn_rcptoret); rejecting sets it back.
    if ($loaded && $loaded['group'] === 'grn_return') {
        eppGrtDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Indent: authorizing opens it (confirmed); rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'indent') {
        eppIndDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Consumption Order: authorizing confirms it and raises the "co_issue" task; rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'co_auth') {
        eppCoDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Adjustment Issue: authorizing issues the stock (upd_stock_bal); rejecting releases the allocation, back to New.
    if ($loaded && $loaded['group'] === 'ai_conf') {
        eppAdiDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Adjustment Receipt: authorizing receives the stock (upd_stock_bal_recp); rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'ar_conf') {
        eppAdrDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Destruction Stock: authorizing moves the stock to the loss location (trf_item_stock) and posts the accounts.
    if ($loaded && $loaded['group'] === 'stock_destruction') {
        eppSdsDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Stock Transfer - Site: authorizing moves the stock to the site to and posts the accounts; rejecting releases it.
    if ($loaded && $loaded['group'] === 'stock_transfer') {
        eppStfDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Consumption Return: authorizing posts the accounts and receives the stock; rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'co_isret_conf') {
        eppCrtDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Material Gatepass (P-Ret): authorizing issues the rejected stock and marks it sent back; rejecting releases it.
    if ($loaded && $loaded['group'] === 'mat_gpass') {
        eppMgpDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Dis-Integration: authorizing issues the lots used and receives the new lot; rejecting releases them.
    if ($loaded && $loaded['group'] === 'dis_int_rcp') {
        eppDinDecided($loaded['tranCode'], $decision, $empCode);
    }
    // QC Table: authorizing sets it Authorized; rejecting sets it back to not sent.
    if ($loaded && $loaded['group'] === 'qc_table') {
        eppQctDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Sales Order: authorizing opens it, adds it to S4 and makes the SO-PO-SO orders; rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'soposo') {
        eppSoDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Sales Forecast: authorizing sets it Authorized (Production Plan / MRP read it); rejecting sets it back to not sent.
    if ($loaded && $loaded['group'] === 'sf') {
        eppSfDecided($loaded['tranCode'], $decision, $empCode);
    }
    // SO Despatch: authorizing makes the invoice (stock issued, accounts posted, e-invoice / amendment tasks; for an order
    // made from a purchase order also the goods receipt, voucher and despatch at the other company); rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'sales_despatch') {
        eppSdpDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Sale Return: authorizing takes the stock back and makes the credit note (with its task), the S-RET posting, the cash
    // discount debit note and the S4 total; rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'sale_return') {
        eppSrtDecided($loaded['tranCode'], $decision, $empCode, $loaded['id']);
    }
    // SO Amendment: authorizing sets the order lines' new quantity / scheme / tax environment, their chargeable and free
    // rows, S4, and the SO-PO-SO purchase order and second sale order; rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'so_amd') {
        eppSamDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Scheme: authorizing sets it Authorized and confirmed (sales orders offer it); rejecting sets it back to not sent.
    if ($loaded && $loaded['group'] === 'scheme') {
        eppSchDecided($loaded['tranCode'], $decision);
    }
    // QC Specification: authorizing sets it Authorized; rejecting sets it back to not sent.
    if ($loaded && $loaded['group'] === 'quality_spec') {
        eppQspDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Interim Test Master: authorizing sets it Authorized; rejecting sets it back to not sent.
    if ($loaded && $loaded['group'] === 'intrm_test_mst') {
        eppImtDecided($loaded['tranCode'], $decision, $empCode);
    }
    // BOM: authorizing confirms it for production; rejecting sets it back to not sent.
    if ($loaded && $loaded['group'] === 'bom') {
        eppBomDecided($loaded['tranCode'], $decision, $empCode);
    }
    // Work Order: authorizing releases it (issue tasks per operation, WIP stock, BMR and QC tasks); rejecting closes it.
    if ($loaded && $loaded['group'] === 'pnd_wo') {
        eppWoDecided($loaded['tranCode'], $decision, $remarks, $loaded, $woChecked, $empCode);
    }
    // Work Order Issue: authorizing posts and issues the stock, then the tasks that follow; rejecting releases it, back to New.
    if ($loaded && $loaded['group'] === 'mat_wo') {
        eppWiDecided($loaded['tranCode'], $decision, $loaded, $wiChecked, $empCode);
    }
    // Work Order (Contract): authorizing makes its work order (type S, released, issue tasks, WIP stock); rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'wo_subcontract') {
        eppScDecided($loaded['tranCode'], $decision, $loaded, $scChecked, $empCode);
    }
    // Interim Test: authorizing sets it Authorized; rejecting sends it back to QC (the "intrm_test" task, for the one who sent it).
    if ($loaded && $loaded['group'] === 'intrm_test_conf') {
        eppItDecided($itChecked, $decision, $remarks, $loaded, $empCode);
    }
    // QC Order: authorizing moves the stock (or raises the bin allocation), returns a GRN's failed quantity, posts the samples
    // and completes it; rejecting sends it back to QC (the "qc_order" task, for the one who sent it).
    if ($loaded && $loaded['group'] === 'qc_conf') {
        eppQcoDecided($qcoChecked, $decision, $remarks, $loaded, $empCode);
    }
    // Calibration / Maintenance Test: authorizing sets it Authorized (verified by the user); rejecting sets it back to not sent.
    if ($loaded && $itsType !== null) {
        eppItsDecided(eppItsType($itsType), $loaded['tranCode'], $decision, $empCode);
    }
    // Adhoc Issue Request: authorizing raises an "adhoc_iss_wo" task per operation; rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'adhoc_req') {
        eppArDecided($arChecked, $decision, $loaded, $empCode);
    }
    // WO Issue Return: authorizing posts it and receives the stock; rejecting sets it back to New.
    if ($loaded && $loaded['group'] === 'mat_wo_ret') {
        eppWrDecided($loaded['tranCode'], $decision, $wrChecked, $empCode);
    }
    // Allocation Order: rejecting drops its allocations and sets it back to New.
    if ($loaded && $loaded['group'] === 'item_issue') {
        eppAloDecided($loaded['tranCode'], $decision);
    }
    // Payroll Voucher Reversal: authorizing reverses the voucher (and queues balance_correction); both mark the request.
    if ($loaded && $loaded['group'] === 'misc_voucher_rev') {
        eppPvrDecided($loaded['tranCode'], $loaded['id'], $decision, $remarks, $empCode);
    }
    // Claims: the claim moves to its next step (store verification, store confirmation, HO confirmation, credit note).
    if ($clmChecked !== null) {
        eppClmDecided($clmChecked, $decision, $loaded, $empCode);
    }
    // Dr/Cr Note List: on to the next approver, or (the last one) the credit note's postings.
    if ($dcnChecked !== null) {
        eppDcnDecided($loaded, $dcnChecked, $empCode);
    }
    oci_commit($sql___func___con);

    $task = eppTaskLoad($id, $empCode);
    unset($task['taskTypeId']);
    $done = ($loaded['group'] ?? '') === 'employee' ? "Task closed." : "Authorized successfully.";
    if ($clmChecked !== null) {
        apiResponse(true, eppClmDoneText($clmChecked['step'], $decision), $task);
    }
    apiResponse(true, $decision === 'C' ? $done : "Rejected.", $task);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("decideEppTask: " . $e->getMessage());
    apiResponse(false, "Unable to save the decision. Please try again.", null, 500);
}
