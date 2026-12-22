<?php
/*
 * Statutory Calendar: the user's entries, one entry, an entry's due items, or a task.
 * Request:  GET                -> { company, site, list, options, sizes }
 *           GET ?id=           -> { entry: { id, items, values }, options }
 *           GET ?log=<id>      -> { title, items }
 *           GET ?task=<taskId> -> { task, item, entry }   (also for users who have only the task)
 */

require_once __DIR__ . "/payCalCommon.php";

try {
    $access = eppPcalAccess($empCode);
    if (isset($_GET['task'])) {
        $t = eppPcalTask(trim((string)$_GET['task']), $empCode);
        unset($t['task']['taskTypeId']);
        apiResponse(true, "Loaded.", $t);
    }
    if ($access !== 'edit') {
        apiResponse(false, "You don't have access to " . EPP_PCAL_SCREEN . ".", null, 403);
    }
    [$site, $fin] = eppAcSite();
    if (isset($_GET['id']) || isset($_GET['log'])) {
        $entry = eppPcalEntry(trim((string)($_GET['id'] ?? $_GET['log'])), $empCode);
        if (!$entry) {
            apiResponse(false, "This entry doesn't exist or isn't yours to see.", null, 404);
        }
        if (isset($_GET['log'])) {
            apiResponse(true, "Loaded.", ['title' => $entry['values']['TITLE'], 'items' => eppPcalItems($entry['id'])]);
        }
        $v = $entry['values'];
        apiResponse(true, "Loaded.", [
            'entry'   => $entry,
            'options' => eppPcalOptions($fin, array_merge([$v['TASK_FROM_EMP'], $v['TASK_TO_EMP']], $v['VIEWERS'])),
        ]);
    }
    apiResponse(true, "Loaded.", [
        'company' => $fin,
        'site'    => $site,
        'list'    => eppPcalList($empCode),
        'options' => eppPcalOptions($fin),
        'sizes'   => eppPcalSizes(),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "getPayCal", "Unable to load the statutory calendar.");
}
