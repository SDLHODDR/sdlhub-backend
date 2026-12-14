<?php
/*
 * Maintenance > Masters: small tables that hold only a description
 * (left panel = the tables, right panel = their rows with Add / Edit / Delete).
 *
 * GET  ?action=tables                      -> the masters this screen offers [{ key, title, maxBytes }]
 * GET  ?master=<key>                       -> rows [{ id, description }]
 * POST { action: 'save', master, id?, description }  -> add (no id) or edit
 * POST { action: 'delete', master, id }               -> delete (refused while the row is in use)
 *
 * Only the tables in DESCRIPTION_MASTERS below can be reached: the client sends a key,
 * never a table or column name. To offer another table, add an entry there.
 */
require_once __DIR__ . "/mastersCommon.php";
header('Content-Type: application/json');

mastersRequireMenu('eportal/masters', $empCode);

const DESCRIPTION_MASTERS = [
    'conf-room-facilities' => [
        'title'     => 'Conference Room Facilities',
        'table'     => 'EPT_CONF_ROOM_FACILITIES',
        'idCol'     => 'ID',
        'descCol'   => 'FACILITY_NAME',
        'maxBytes'  => 50,
        'sortCol'   => 'SORT_ORDER',   // new rows go to the end
        'statusCol' => 'STATUS',       // only active rows ('A') are listed and offered
        'chgBy'     => 'CHG_BY',
        'chgOn'     => 'CHG_ON',
        // Rows still used elsewhere cannot be deleted: returns the labels of the users.
        'inUse'     => 'confRoomFacilityInUse',
    ],
];

/** Conference rooms whose ROOM_FACILITY (comma separated facility IDs) contains this ID. */
function confRoomFacilityInUse(int $id): array
{
    $rows = multiRec("
        SELECT ROOM_LABEL
          FROM EPT_CONF_ROOMS
         WHERE INSTR(',' || REPLACE(ROOM_FACILITY, ' ', '') || ',', ',' || :id || ',') > 0
         ORDER BY ROOM_LABEL
    ", [':id' => (string)$id]);
    return array_map(fn($r) => html_entity_decode((string)$r['ROOM_LABEL'], ENT_QUOTES, 'UTF-8'), $rows ?: []);
}

/** The master for a key, or stops with 400. */
function descMaster(string $key): array
{
    if (!isset(DESCRIPTION_MASTERS[$key])) {
        apiResponse(false, "Unknown master.", null, 400);
    }
    return DESCRIPTION_MASTERS[$key];
}

try {
    /* ---------------- GET ---------------- */
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (($_GET['action'] ?? '') === 'tables') {
            $tables = [];
            foreach (DESCRIPTION_MASTERS as $key => $m) {
                $tables[] = ['key' => $key, 'title' => $m['title'], 'maxBytes' => $m['maxBytes']];
            }
            usort($tables, fn($a, $b) => strcasecmp($a['title'], $b['title']));
            apiResponse(true, "Masters loaded.", $tables);
        }

        $m = descMaster((string)($_GET['master'] ?? ''));
        $where = !empty($m['statusCol']) ? "WHERE {$m['statusCol']} = 'A'" : "";
        $order = !empty($m['sortCol']) ? "{$m['sortCol']}, " : "";
        $rows = multiRec("
            SELECT {$m['idCol']} AS ID, {$m['descCol']} AS DESCR
              FROM {$m['table']}
              $where
             ORDER BY {$order}UPPER({$m['descCol']})
        ");
        $out = [];
        foreach ($rows ?: [] as $r) {
            $out[] = [
                'id'          => (int)$r['ID'],
                'description' => html_entity_decode((string)$r['DESCR'], ENT_QUOTES, 'UTF-8'),
            ];
        }
        apiResponse(true, "Rows loaded.", $out);
    }

    /* ---------------- POST ---------------- */
    $action = (string)($data['action'] ?? '');
    $m      = descMaster((string)($data['master'] ?? ''));
    $idRaw  = trim((string)($data['id'] ?? ''));
    $id     = ctype_digit($idRaw) ? (int)$idRaw : 0;

    if ($id) {
        $statusWhere = !empty($m['statusCol']) ? " AND {$m['statusCol']} = 'A'" : "";
        $exists = singRec("SELECT {$m['idCol']} AS ID FROM {$m['table']} WHERE {$m['idCol']} = :id$statusWhere", [':id' => $id]);
        if (empty($exists['ID'])) {
            apiResponse(false, "This entry no longer exists. Please refresh.", null, 404);
        }
    }

    if ($action === 'delete') {
        if (!$id) {
            apiResponse(false, "Select the entry to delete.", null, 400);
        }
        if (!empty($m['inUse'])) {
            $users = call_user_func($m['inUse'], $id);
            if ($users) {
                apiResponse(false, "Cannot delete: it is still used by " . implode(', ', $users) . ". Remove it there first.", null, 409);
            }
        }
        startQry();
        executeQry("DELETE FROM {$m['table']} WHERE {$m['idCol']} = :id", '', '', [':id' => (string)$id]);
        if (!endQry()) {
            apiResponse(false, "Unable to delete. Please try again.", null, 500);
        }
        apiResponse(true, "Deleted successfully.");
    }

    if ($action !== 'save') {
        apiResponse(false, "Invalid request.", null, 400);
    }

    $descr = trim(preg_replace('/\s+/u', ' ', (string)($data['description'] ?? '')));
    if ($descr === '') {
        apiResponse(false, "Please correct the highlighted fields.", null, 422, ['description' => "Enter the description."]);
    }
    if (mastersTooLong($descr, (int)$m['maxBytes'])) {
        apiResponse(false, "Please correct the highlighted fields.", null, 422,
            ['description' => "Description can be at most {$m['maxBytes']} characters."]);
    }

    // Same description (case ignored) must not be there twice.
    $dup = singRec("
        SELECT {$m['idCol']} AS ID FROM {$m['table']}
         WHERE UPPER(TRIM({$m['descCol']})) = UPPER(:d) AND {$m['idCol']} <> :id
    ", [':d' => $descr, ':id' => (string)$id]);
    if (!empty($dup['ID'])) {
        apiResponse(false, "Please correct the highlighted fields.", null, 409, ['description' => "\"$descr\" already exists."]);
    }

    startQry();
    if ($id) {
        $set = "{$m['descCol']} = :d";
        $binds = [':d' => $descr, ':id' => (string)$id];
        if (!empty($m['chgBy'])) { $set .= ", {$m['chgBy']} = :chg_by"; $binds[':chg_by'] = $empCode; }
        if (!empty($m['chgOn'])) { $set .= ", {$m['chgOn']} = SYSDATE"; }
        executeQry("UPDATE {$m['table']} SET $set WHERE {$m['idCol']} = :id", '', '', $binds);
    } else {
        $cols = [$m['descCol']];
        $vals = [':d'];
        $binds = [':d' => $descr];
        $newId = mastersNewId($m['table']);           // NULL when a trigger fills the ID
        if ($newId !== null) { $cols[] = $m['idCol']; $vals[] = ':new_id'; $binds[':new_id'] = $newId; }
        if (!empty($m['sortCol'])) {
            $cols[] = $m['sortCol'];
            $vals[] = "(SELECT NVL(MAX({$m['sortCol']}), 0) + 1 FROM {$m['table']})";
        }
        if (!empty($m['statusCol'])) { $cols[] = $m['statusCol']; $vals[] = "'A'"; }
        if (!empty($m['chgBy'])) { $cols[] = $m['chgBy']; $vals[] = ':chg_by'; $binds[':chg_by'] = $empCode; }
        if (!empty($m['chgOn'])) { $cols[] = $m['chgOn']; $vals[] = 'SYSDATE'; }
        executeQry("INSERT INTO {$m['table']} (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ")", '', '', $binds);
    }
    if (!endQry()) {
        apiResponse(false, "Unable to save. Please try again.", null, 500);
    }
    apiResponse(true, $id ? "Updated successfully." : "Added successfully.");

} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'descriptionMasters.php');
    apiResponse(false, "Unable to process the request.", null, 500);
}
