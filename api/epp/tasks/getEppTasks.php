<?php
/*
 * GET: the header's task popup for the chosen EPP company and year - authorization tasks,
 * rejected tasks and my transactions, each by module and task type with counts.
 */

require_once __DIR__ . "/eppTaskCommon.php";

try {
    $data = [];
    foreach (EPP_TASK_KINDS as $kind) {
        $modules = eppTaskSummary($kind, $empCode, $eppContext);
        $data[$kind] = [
            'total'   => array_sum(array_column($modules, 'total')),
            'modules' => $modules,
        ];
    }
    apiResponse(true, "", $data);
} catch (Throwable $e) {
    apiResponse(false, "Unable to load EPP tasks.", null, 500, ['exception' => $e->getMessage()]);
}
