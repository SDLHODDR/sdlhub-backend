<?php
/*
 * File Label: the user's sites and departments, and the files of one site + department.
 * Request:  GET [?site=&dept=]         (default: the EPP site and the user's first department)
 *           GET ?det=<associate file>   (opened from its "file_label" task: that file only)
 * Response: { canEdit, sites, depts, site, dept, types, files: [{ id, fileNo, name, site, dept, deptName,
 *             status, canEdit, canDelete, canNew, canClose, nextSeq, lastClose,
 *             dets: [{ id, seq, fileNo, type, openDate, closeDate, retDate, remarks, status, statusText,
 *                      transferTo, canSend, canDelete, canClose }] }] }
 */

require_once __DIR__ . "/fileLabelCommon.php";

try {
    $access = eppFlbAccess($empCode);
    $types = array_map(fn($t) => ['value' => $t, 'label' => $t], EPP_FLB_TYPES);

    // From the task: the associate file's file, read-only.
    $det = trim((string)($_GET['det'] ?? ''));
    if ($det !== '') {
        $rows = ctype_digit($det) ? multiRec("SELECT FILE_ID FROM BCS_FILE_DET WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $det]) : [];
        if (!$rows) {
            apiResponse(false, "This associate file no longer exists.", null, 404);
        }
        apiResponse(true, "OK", [
            'canEdit' => false, 'sites' => [], 'depts' => [], 'site' => '', 'dept' => '', 'types' => $types,
            'files'   => eppFlbFiles($empCode, '', '', (string)$rows[0]['FILE_ID']),
        ]);
    }

    $sites = eppFlbSites($empCode);
    $depts = eppFlbDepts($empCode);
    $site = eppFlbPick(trim((string)($_GET['site'] ?? '')), $sites)
        ?: eppFlbPick((string)($_SESSION['epp_context']['site'] ?? ''), $sites)
        ?: (string)($sites[0]['value'] ?? '');
    $dept = eppFlbPick(trim((string)($_GET['dept'] ?? '')), $depts) ?: (string)($depts[0]['value'] ?? '');

    apiResponse(true, "OK", [
        'canEdit' => $access === 'edit',
        'sites'   => $sites,
        'depts'   => $depts,
        'site'    => $site,
        'dept'    => $dept,
        'types'   => $types,
        'files'   => $site !== '' && $dept !== '' ? eppFlbFiles($empCode, $site, $dept) : [],
    ]);
} catch (Throwable $e) {
    error_log("getFileLabel: " . $e->getMessage());
    apiResponse(false, "Unable to load the files. Please try again.", null, 500);
}
