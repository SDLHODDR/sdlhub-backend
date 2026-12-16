<?php
/*
 * Maintenance > Masters: the lists of the single master table EPT_MASTER_DATA
 * (left panel = the categories, right panel = the rows of one category).
 *
 * GET                                      -> every list with its rows:
 *      [{ key, title, nameMax, coded, rows: [{ id, name, displayValue, displayOrder, status, nameLock }] }]
 * POST { action: 'save', category, id?, name, displayValue, displayOrder, status }  -> add (no id) or edit
 * POST { action: 'delete', category, id }  -> delete (refused while the row is in use)
 *
 * Save and delete answer with the same lists, so the page needs no second request. All lists come
 * in one query: the database is remote (about 0.25 s per round trip, 2 s to connect).
 *
 * coded: the records store the row's NAME (MASTER_CODE_LISTS in masterData.php), so the name
 * cannot be changed while a record uses it, and is limited to the size of that column.
 * nameLock: 'used' (a record holds the name) or 'fixed' (the system needs it): the form shows
 * the name read-only; '' = it can be changed. The save checks it again.
 *
 * The lists themselves are rows of the same table (CATEGORY = 'CATEGORY'), so a new one
 * needs no change here.
 */
require_once __DIR__ . "/mastersCommon.php";
require_once __DIR__ . "/../common/masterData.php";
header('Content-Type: application/json');

/* Column sizes of EPT_MASTER_DATA (characters). */
const MASTER_NAME_MAX = 50;
const MASTER_DISPLAY_MAX = 100;
const MASTER_ORDER_MAX = 99999;

/** Every active list with its rows, in display order. Stops with 403 without access to the page. */
function masterLists(string $empCode): array
{
    [$access, $binds] = mastersMenuCondition('eportal/masters', $empCode);
    // Whether a record already holds the row's name, for the lists whose name is stored.
    $used = '';
    foreach (MASTER_CODE_LISTS as $category => $list) {
        $used .= " WHEN m.CATEGORY = '$category' AND EXISTS (SELECT 1 FROM {$list['table']} t WHERE t.{$list['column']} = m.NAME) THEN 'Y'";
    }
    $all = multiRec("
        SELECT ID, NAME, DISPLAY_VALUE, DISPLAY_ORDER, STATUS, CATEGORY, CASE $used ELSE 'N' END AS IS_USED
          FROM EPT_MASTER_DATA m
         WHERE $access
         ORDER BY DISPLAY_ORDER, UPPER(DISPLAY_VALUE)
    ", $binds) ?: [];
    if (!$all) {
        mastersRequireMenu('eportal/masters', $empCode);   // no rows: no access, or an empty table
    }

    $rows = [];
    foreach ($all as $r) {
        $rows[$r['CATEGORY']][] = [
            'id'           => (int)$r['ID'],
            'name'         => $r['NAME'],
            'displayValue' => $r['DISPLAY_VALUE'],
            'displayOrder' => (int)$r['DISPLAY_ORDER'],
            'status'       => $r['STATUS'],
            'nameLock'     => in_array($r['NAME'], MASTER_CODE_LISTS[$r['CATEGORY']]['fixed'] ?? [], true)
                ? 'fixed' : ($r['IS_USED'] === 'Y' ? 'used' : ''),
        ];
    }

    $lists = [];
    foreach ($rows[MASTER_CATEGORY] ?? [] as $c) {
        if ($c['status'] !== 'A') {
            continue;
        }
        $lists[] = [
            'key'     => $c['name'],
            'title'   => $c['displayValue'],
            'nameMax' => MASTER_CODE_LISTS[$c['name']]['max'] ?? MASTER_NAME_MAX,
            'coded'   => isset(MASTER_CODE_LISTS[$c['name']]),
            'rows'    => $rows[$c['name']] ?? [],
        ];
    }
    return $lists;
}

/** Where a row is used, as text for the message ("" = not used). */
function masterRowUsedBy(string $category, int $id): string
{
    if ($category === MASTER_CONF_ROOM_FACILITY) {
        // ROOM_FACILITY holds facility IDs, comma separated.
        $rooms = multiRec("
            SELECT ROOM_LABEL
              FROM EPT_CONF_ROOMS
             WHERE INSTR(',' || REPLACE(ROOM_FACILITY, ' ', '') || ',', ',' || :id || ',') > 0
             ORDER BY ROOM_LABEL
        ", [':id' => (string)$id]);
        return implode(', ', array_map(fn($r) => html_entity_decode((string)$r['ROOM_LABEL'], ENT_QUOTES, 'UTF-8'), $rooms ?: []));
    }

    $list = MASTER_CODE_LISTS[$category] ?? null;
    if ($list) {
        $used = singRec("
            SELECT COUNT(*) AS N FROM {$list['table']}
             WHERE {$list['column']} = (SELECT NAME FROM EPT_MASTER_DATA WHERE ID = :id)
        ", [':id' => (string)$id]);
        $n = (int)($used['N'] ?? 0);
        return $n ? "$n {$list['record']}" . ($n === 1 ? '' : 's') : '';
    }

    $column = [MASTER_PROJECT => 'PROJECT_ID', MASTER_TIMESHEET_CATEGORY => 'CATEGORY_ID'][$category] ?? '';
    if ($column !== '') {
        $used = singRec("SELECT COUNT(*) AS N FROM EPT_TIMESHEET_TASK WHERE $column = :id", [':id' => (string)$id]);
        $n = (int)($used['N'] ?? 0);
        return $n ? "$n timesheet " . ($n === 1 ? "task" : "tasks") : '';
    }
    return '';
}

try {
    $lists = masterLists($empCode);   // also checks the access to the page, for GET and POST

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        apiResponse(true, "Masters loaded.", $lists);
    }

    /* ---------------- POST ---------------- */
    $category = (string)($data['category'] ?? '');
    $rows     = array_column($lists, 'rows', 'key')[$category] ?? null;
    if ($rows === null) {
        apiResponse(false, "Unknown master.", null, 400);
    }

    $action = (string)($data['action'] ?? '');
    $idRaw  = trim((string)($data['id'] ?? ''));
    $id     = ctype_digit($idRaw) ? (int)$idRaw : 0;

    $oldName = '';
    if ($id) {
        $names = array_column($rows, 'name', 'id');
        if (!isset($names[$id])) {
            apiResponse(false, "This entry no longer exists. Please refresh.", null, 404);
        }
        $oldName = $names[$id];
    }
    $isFixed = $id && in_array($oldName, MASTER_CODE_LISTS[$category]['fixed'] ?? [], true);

    if ($action === 'delete') {
        if (!$id) {
            apiResponse(false, "Select the entry to delete.", null, 400);
        }
        if ($isFixed) {
            apiResponse(false, "Cannot delete: the system needs this entry.", null, 409);
        }
        $usedBy = masterRowUsedBy($category, $id);
        if ($usedBy !== '') {
            apiResponse(false, "Cannot delete: it is used by $usedBy. Set it to Inactive instead.", null, 409);
        }
        startQry();
        executeQry("DELETE FROM EPT_MASTER_DATA WHERE ID = :id AND CATEGORY = :cat", '', '', [':id' => (string)$id, ':cat' => $category]);
        if (!endQry()) {
            apiResponse(false, "Unable to delete. Please try again.", null, 500);
        }
        apiResponse(true, "Deleted successfully.", masterLists($empCode));
    }

    if ($action !== 'save') {
        apiResponse(false, "Invalid request.", null, 400);
    }

    $clean    = fn($v) => trim((string)preg_replace('/\s+/u', ' ', (string)$v));
    $name     = $clean($data['name'] ?? '');
    $display  = $clean($data['displayValue'] ?? '');
    $orderRaw = trim((string)($data['displayOrder'] ?? ''));
    $status   = (string)($data['status'] ?? '');

    $errors = [];
    if ($name === '') $errors['name'] = "Enter the name.";
    elseif (mb_strlen($name) > MASTER_NAME_MAX) $errors['name'] = "Name can be at most " . MASTER_NAME_MAX . " characters.";
    elseif (isset(MASTER_CODE_LISTS[$category])) {
        // Stored in the records: must fit their column (bytes), and stays as it is once used.
        $max = MASTER_CODE_LISTS[$category]['max'];
        if (strlen($name) > $max) {
            $errors['name'] = "Name can be at most $max " . ($max === 1 ? "character" : "characters") . " in this list.";
        } elseif ($isFixed && $oldName !== $name) {
            $errors['name'] = "Cannot change the name: the system needs it. Change the display value instead.";
        } elseif ($id && $oldName !== $name) {
            $usedBy = masterRowUsedBy($category, $id);
            if ($usedBy !== '') {
                $errors['name'] = "Cannot change the name: it is used by $usedBy. Change the display value instead.";
            }
        }
    }
    if ($display === '') $errors['displayValue'] = "Enter the display value.";
    elseif (mb_strlen($display) > MASTER_DISPLAY_MAX) $errors['displayValue'] = "Display value can be at most " . MASTER_DISPLAY_MAX . " characters.";
    if ($orderRaw === '') $errors['displayOrder'] = "Enter the display order.";
    elseif (!ctype_digit($orderRaw) || (int)$orderRaw > MASTER_ORDER_MAX) $errors['displayOrder'] = "Enter a whole number from 0 to " . MASTER_ORDER_MAX . ".";
    if (!in_array($status, ['A', 'I'], true)) $errors['status'] = "Select the status.";
    elseif ($isFixed && $status !== 'A') $errors['status'] = "The system needs this entry, so it must stay Active.";

    // The same name or display value (case ignored) must not be twice in one list.
    foreach ($rows as $r) {
        if ($r['id'] === $id) continue;
        if (!isset($errors['name']) && mb_strtolower($r['name']) === mb_strtolower($name)) {
            $errors['name'] = "\"$name\" already exists.";
        }
        if (!isset($errors['displayValue']) && mb_strtolower($r['displayValue']) === mb_strtolower($display)) {
            $errors['displayValue'] = "\"$display\" already exists.";
        }
    }
    if ($errors) {
        apiResponse(false, "Please correct the highlighted fields.", null, 422, $errors);
    }

    $binds = [
        ':name' => $name, ':disp' => $display, ':ord' => $orderRaw,
        ':stat' => $status, ':cat' => $category, ':chg_by' => $empCode,
    ];
    startQry();
    if ($id) {
        executeQry("
            UPDATE EPT_MASTER_DATA
               SET NAME = :name, DISPLAY_VALUE = :disp, DISPLAY_ORDER = :ord, STATUS = :stat,
                   CHG_BY = :chg_by, CHG_ON = SYSDATE
             WHERE ID = :id AND CATEGORY = :cat
        ", '', '', $binds + [':id' => (string)$id]);
    } else {
        // ID: trigger BI_EPT_MASTER_DATA.
        executeQry("
            INSERT INTO EPT_MASTER_DATA (NAME, DISPLAY_VALUE, DISPLAY_ORDER, STATUS, CATEGORY, CHG_BY, CHG_ON)
            VALUES (:name, :disp, :ord, :stat, :cat, :chg_by, SYSDATE)
        ", '', '', $binds);
    }
    if (!endQry()) {
        apiResponse(false, "Unable to save. Please try again.", null, 500);
    }
    apiResponse(true, $id ? "Updated successfully." : "Added successfully.", masterLists($empCode));

} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'descriptionMasters.php');
    apiResponse(false, "Unable to process the request.", null, 500);
}
