<?php
/*
 * Saves one part of a profile (old user_rights_sv.php).
 *
 * Request: POST { section, code (PROFILE_ID; '' = new, basic only), row }
 *   basic    row = { PROFILE_DESC (code, new only, unique), PROFILE_DETAIL (name) }
 *   menu     row = { values: [sub-menu ids] }
 *   task     row = { values: [task ids] }
 *   dash     row = { values: [dashboard ids] }
 *   masters  row = { masters: [table names], codes: [table names] }
 * Response: { profile (reloaded), profiles (picker list, after basic) }
 */

require_once __DIR__ . "/profileCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** Adds / removes a part's rows to match $wanted (only values in $listed are touched). */
function eppProfSync(string $part, string $id, array $wanted, array $listed, array $extra, string $by): void
{
    [$table, $col] = EPP_PROF_PARTS[$part];
    $had = eppProfTicked($part, $id);
    foreach (array_diff($wanted, $had) as $value) {
        $cols = array_keys($extra[$value] ?? []);
        $b = [':p_id' => $id, ':p_val' => $value, ':p_chg_by' => $by];
        foreach ($cols as $i => $c) {
            $b[":p_x{$i}"] = $extra[$value][$c];
        }
        $xc = $cols ? ', ' . implode(', ', $cols) : '';
        $xv = $cols ? ', ' . implode(', ', array_map(fn($i) => ":p_x{$i}", array_keys($cols))) : '';
        eppTaskExec(
            "INSERT INTO {$table} (PROFILE_ID, {$col}{$xc}, STATUS, CHG_ON, CHG_BY) VALUES (:p_id, :p_val{$xv}, 'A', SYSDATE, :p_chg_by)",
            $b
        );
    }
    foreach (array_diff(array_intersect($had, $listed), $wanted) as $value) {
        $b = [':p_id' => $id, ':p_val' => $value];
        eppTaskExec("DELETE FROM {$table} WHERE PROFILE_ID = :p_id AND TO_CHAR({$col}) = :p_val", $b);
    }
}

/** The posted values that are in $listed (stops on anything else). */
function eppProfPicked($raw, array $listed): array
{
    $allowed = array_flip($listed);
    $out = [];
    foreach (is_array($raw) ? $raw : [] as $v) {
        $v = trim((string)$v);
        if ($v === '') {
            continue;
        }
        if (!isset($allowed[$v])) {
            apiResponse(false, "Some ticked items are no longer available. Please reload.", null, 400);
        }
        $out[$v] = true;
    }
    return array_keys($out);
}

try {
    eppProfAccess($empCode);
    $section = strtolower(trim((string)($data['section'] ?? '')));
    $id = trim((string)($data['code'] ?? ''));
    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    if (!in_array($section, ['basic', 'menu', 'task', 'dash', 'masters'], true)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
    $current = $id !== '' ? eppProfGet($id) : null;
    if ($id !== '' && !$current) {
        apiResponse(false, "This profile no longer exists. Please reload.", null, 404);
    }
    if ($section !== 'basic' && !$current) {
        apiResponse(false, "Please save the profile first.", null, 400);
    }
    $by = mb_substr($empCode, 0, 10);

    if ($section === 'basic') {
        $sizes = eppVndSizes(['BCS_PROFILES'])['BCS_PROFILES'] ?? [];
        $errors = [];
        $name = eppVndValue($errors, 'PROFILE_DETAIL', 'Profile Name', $row['PROFILE_DETAIL'] ?? null, $sizes['PROFILE_DETAIL'] ?? 40, 'text', true);
        $code = null;
        if (!$current) {
            $code = eppVndValue($errors, 'PROFILE_DESC', 'Profile Code', $row['PROFILE_DESC'] ?? null, $sizes['PROFILE_DESC'] ?? 10, 'text', true);
            if ($code !== null && !isset($errors['PROFILE_DESC'])
                && !empty(multiRec("SELECT 1 AS X FROM BCS_PROFILES WHERE UPPER(TRIM(PROFILE_DESC)) = :p_code", [':p_code' => $code]))) {
                $errors['PROFILE_DESC'] = "Profile code {$code} already exists.";
            }
        }
        eppVndStopOnErrors($errors);

        if ($current) {
            $b = [':p_name' => $name, ':p_id' => $id];
            eppTaskExec("UPDATE BCS_PROFILES SET PROFILE_DETAIL = :p_name, STATUS = 'A' WHERE PROFILE_ID = :p_id", $b);
        } else {
            $b = [':p_code' => $code, ':p_name' => $name, ':p_new' => ''];
            eppTaskExec(
                "INSERT INTO BCS_PROFILES (PROFILE_DESC, PROFILE_DETAIL, STATUS) VALUES (:p_code, :p_name, 'A')
                 RETURNING TO_CHAR(PROFILE_ID) INTO :p_new",
                $b,
                [':p_new']
            );
            $id = trim((string)$b[':p_new']);
            if ($id === '') {
                throw new RuntimeException("BCS_PROFILES insert returned no id");
            }
        }
    } else {
        $catalog = eppProfCatalog();
        if ($section === 'menu') {
            $where = [];
            foreach ($catalog['menu'] as $mod) {
                foreach ($mod['menus'] as $menu) {
                    foreach ($menu['items'] as $sub) {
                        $where[$sub['id']] = ['MODULE_ID' => $mod['id'], 'MENU_ID' => $menu['id']];
                    }
                }
            }
            $listed = array_map('strval', array_keys($where));
            eppProfSync('menu', $id, eppProfPicked($row['values'] ?? null, $listed), $listed, $where, $by);
        } elseif ($section === 'task') {
            $where = [];
            foreach ($catalog['task'] as $mod) {
                foreach ($mod['items'] as $t) {
                    $where[$t['id']] = ['MODULE_ID' => $mod['id']];
                }
            }
            $listed = array_map('strval', array_keys($where));
            eppProfSync('task', $id, eppProfPicked($row['values'] ?? null, $listed), $listed, $where, $by);
        } elseif ($section === 'dash') {
            $listed = array_column($catalog['dash'], 'id');
            eppProfSync('dash', $id, eppProfPicked($row['values'] ?? null, $listed), $listed, [], $by);
        } else {
            $listed = array_column($catalog['masters'], 'id');
            eppProfSync('masters', $id, eppProfPicked($row['masters'] ?? null, $listed), $listed, [], $by);
            $listed = array_column($catalog['codes'], 'id');
            eppProfSync('codes', $id, eppProfPicked($row['codes'] ?? null, $listed), $listed, [], $by);
        }
    }
    oci_commit($sql___func___con);

    apiResponse(true, "Saved.", [
        'profile'  => eppProfGet($id),
        'profiles' => $section === 'basic' ? eppProfList() : null,
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveProfile: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
