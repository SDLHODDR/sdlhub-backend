<?php
/*
 * Conference room facilities: EPT_CONF_ROOMS.ROOM_FACILITY holds the IDs of the
 * facilities master EPT_CONF_ROOM_FACILITIES, comma separated (e.g. "1,3,4").
 * Rows saved before the master existed hold names ("Television,Extension");
 * both forms are read correctly until sql/eportal/2026-12-11_conference_room_facility_ids.sql
 * has converted them.
 *
 * Needs the sql helpers (functions.php) and $sql___func___con already set up.
 */

/** All facilities of the master: [id => ['name' => ..., 'active' => bool]], in display order. */
function confFacilityMaster(): array
{
    static $master = null;

    if ($master === null) {
        $master = [];
        $rows = multiRec("
            SELECT ID, FACILITY_NAME, STATUS
            FROM EPT_CONF_ROOM_FACILITIES
            ORDER BY SORT_ORDER, UPPER(FACILITY_NAME)
        ");
        foreach ($rows ?: [] as $row) {
            $master[(int)$row['ID']] = [
                'name'   => trim(html_entity_decode((string)($row['FACILITY_NAME'] ?? ''), ENT_QUOTES, 'UTF-8')),
                'active' => ($row['STATUS'] ?? '') === 'A',
            ];
        }
    }

    return $master;
}

/** The parts of a stored ROOM_FACILITY value, trimmed, empty parts dropped. */
function confFacilityParts($stored): array
{
    $stored = trim(html_entity_decode((string)$stored, ENT_QUOTES, 'UTF-8'));
    if ($stored === '') {
        return [];
    }
    return array_values(array_filter(array_map('trim', explode(',', $stored)), 'strlen'));
}

/** Facility IDs of a stored ROOM_FACILITY value (old name values are looked up by name). */
function confFacilityIds($stored): array
{
    $master = confFacilityMaster();
    $byName = [];
    foreach ($master as $id => $f) {
        $byName[strtoupper($f['name'])] = $id;
    }

    $ids = [];
    foreach (confFacilityParts($stored) as $part) {
        if (ctype_digit($part)) {
            $ids[] = (int)$part;
        } elseif (isset($byName[strtoupper($part)])) {
            $ids[] = $byName[strtoupper($part)];
        }
    }

    return array_values(array_unique($ids));
}

/** Facility names of a stored ROOM_FACILITY value, in the master's display order. */
function confFacilityNames($stored): array
{
    $master = confFacilityMaster();
    $names  = [];

    foreach (confFacilityParts($stored) as $part) {
        if (ctype_digit($part)) {
            if (isset($master[(int)$part])) {
                $names[(int)$part] = $master[(int)$part]['name'];
            }
        } else {
            // Old value saved as a name: show it as it is.
            $names[$part] = $part;
        }
    }

    // Display order of the master first, then any old names not in it.
    $ordered = [];
    foreach ($master as $id => $f) {
        if (isset($names[$id])) {
            $ordered[] = $names[$id];
            unset($names[$id]);
        }
    }
    foreach ($names as $name) {
        if (!in_array($name, $ordered, true)) {
            $ordered[] = $name;
        }
    }

    return $ordered;
}
