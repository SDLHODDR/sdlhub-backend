<?php
/*
 * Indent: the pickers and one indent.
 * Request:  GET [?ind=<IND_NO>][&task=1]   (task=1: opened from its "indent" task)
 * Response: { canEdit, site, newDate, itemSers, indents, sizes, indent|null, lines }
 *   indent: { indNo, site, indDate, itemSer, itemSerName, remarks, dept, requestedBy, status, statusText }
 *   lines:  [{ id, itemCode, descr, unit, quantity, priority, priorityText, suppCode, suppName, packCode,
 *              reqDate, instruction, remarks }]
 */

require_once __DIR__ . "/indentCommon.php";

try {
    $access = eppIndAccess($empCode);
    $site = eppTaskSite();
    $indNo = mb_strtoupper(trim((string)($_GET['ind'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';

    $loaded = null;
    if ($indNo !== '') {
        $loaded = eppIndLoad($indNo);
        // From the screen only the chosen company's indents; the task shows its own.
        if (!$loaded || (!$fromTask && $loaded['indent']['site'] !== $site)) {
            apiResponse(false, "Indent {$indNo} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to Indent.", null, 403);
    }

    apiResponse(true, "OK", [
        'canEdit'  => $access === 'edit' && !$fromTask && $site !== '',
        'site'     => $site,
        'newDate'  => eppIndNewDate(),
        'itemSers' => $site !== '' ? eppIndItemSeries($site) : [],
        'indents'  => !$fromTask && $site !== '' ? eppIndList($site) : [],
        'sizes'    => ['remarks' => EPP_IND_REMARKS_MAX, 'lineText' => EPP_IND_LINE_TEXT_MAX],
        'indent'   => $loaded['indent'] ?? null,
        'lines'    => $loaded['lines'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getIndent: " . $e->getMessage());
    apiResponse(false, "Unable to load the indent. Please try again.", null, 500);
}
