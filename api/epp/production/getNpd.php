<?php
/*
 * NPD: the page's choices and every NPD, or one NPD.
 * Request:  GET              -> { site, finents, employees, sizes, list }          (the NPD page)
 *           GET ?viewer=1    -> { list, maxComment }                              (NPD Viewer: published NPDs the user views)
 *           GET ?id=<ID>     -> the NPD (eppNpdRecord)                             (also its owners and viewers, from a task)
 */

require_once __DIR__ . "/npdCommon.php";

try {
    $menuUser = eppNpdMenuUser($empCode);
    $id = trim((string)($_GET['id'] ?? ''));
    if ($id !== '') {
        $record = eppNpdRecord($id, $empCode, $menuUser);
        if (!$record) {
            apiResponse(false, "This NPD doesn't exist or isn't yours to see.", null, 404);
        }
        apiResponse(true, "OK", $record);
    }
    if (!empty($_GET['viewer'])) {
        eppItemAccess($empCode, EPP_NPD_VIEW_PROC, EPP_NPD_VIEW_SCREEN);
        apiResponse(true, "OK", [
            'list'       => eppNpdList($empCode),
            'maxComment' => eppNpdMax('BCS_NPD_ACTVT_TRAN_CMNT', 'CMNT_DESC', 1000),
        ]);
    }
    if (!$menuUser) {
        apiResponse(false, "You don't have access to " . EPP_NPD_SCREEN . ".", null, 403);
    }
    apiResponse(true, "OK", [
        'site'      => eppTaskSite(),
        'finents'   => eppNpdFinents(),
        'employees' => eppNpdEmployees(),
        'sizes'     => [
            'label' => eppNpdMax('BCS_NPD_SETUP', 'PROD_LABEL', 100), 'descr' => eppNpdMax('BCS_NPD_SETUP', 'PROD_DESCR', 500),
            'stageLabel' => eppNpdMax('BCS_NPD_STAGES', 'STAG_LABEL', 100), 'stageDescr' => eppNpdMax('BCS_NPD_STAGES', 'STAG_DESC', 500),
            'actLabel' => eppNpdMax('BCS_NPD_ACTVT', 'ACTVT_LABEL', 100), 'actDescr' => eppNpdMax('BCS_NPD_ACTVT', 'ACTVT_DESC', 500),
        ],
        'list'      => eppNpdList(),
    ]);
} catch (Throwable $e) {
    error_log("getNpd: " . $e->getMessage());
    apiResponse(false, "Unable to load the NPDs.", null, 500);
}
