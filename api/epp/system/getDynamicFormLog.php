<?php
/*
 * Dynamic Form: the Change History of one table (BCS_INLINE_LOG), as the Editable screen's
 * (getDataEditableLog.php), checked against the Dynamic Form screen's access.
 *   Request:  POST { table }
 *   Response: { rows: [{ id, table, column, rowKey, oldValue, newValue, by, byName, on }], limited }
 * Only one table's history: the all-tables Change Log stays on the Editable screen.
 */

const EPP_DE_ACCESS_PROC = 'dynamic_form.php';
const EPP_DE_ACCESS_TITLE = 'Dynamic Form';

if (trim((string)(json_decode(file_get_contents('php://input'), true)['table'] ?? '')) === '') {
    require_once __DIR__ . "/../common/eppHead.php";
    apiResponse(false, "Please pick a table.", null, 400);
}

require __DIR__ . "/getDataEditableLog.php";
