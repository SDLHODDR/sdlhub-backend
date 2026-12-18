<?php
/*
 * EPP > System > Employee Master > User Profiles (old user_rights.php, "User Profile Maintenance").
 *
 * A profile (BCS_PROFILES: code PROFILE_DESC, name PROFILE_DETAIL) and what it grants:
 *   menu       screens (BCS_PROFILE_MENU: module / menu / sub-menu)
 *   task       tasks it may authorize / is notified of (BCS_PROFILE_TASK)
 *   dash       dashboard tiles (BCS_PROFILE_DASH)
 *   masters    master tables (BCS_PROFILE_MASTERS) and master code tables (BCS_PROFILE_MASTER_CODES)
 * and the users holding it (BCS_USER_RIGHTS; a user can be taken off here).
 * Each part is saved on its own, as before. No approval (as before).
 *
 * Saving a part adds / removes rows to match the ticks (the old page deleted and re-inserted
 * all of them); rows of screens / tasks no longer listed (inactive) are kept.
 *
 * Access: users with the User Profiles screen (user_rights.php) only.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

function eppProfAccess(string $empCode): void
{
    eppVndAccess($empCode, 'user_rights.php', 'user_rights', 'user profiles', true);
}

/** Profiles for the picker: [{code (PROFILE_ID), label}]. */
function eppProfList(): array
{
    return array_map(fn($r) => [
        'code'  => trim((string)$r['ID']),
        'label' => trim((string)$r['PROFILE_DESC']) . ' - ' . trim((string)$r['PROFILE_DETAIL']),
    ], multiRec("SELECT TO_CHAR(PROFILE_ID) AS ID, PROFILE_DESC, PROFILE_DETAIL FROM BCS_PROFILES ORDER BY PROFILE_DESC") ?: []);
}

/**
 * What a profile can be given (the same for every profile):
 *   menu    [{id, name, menus: [{id, name, items: [{id, name}]}]}]  (active, non-empty)
 *   task    [{id, name, items: [{id, name, notify}]}]               (modules by sequence)
 *   dash    [{id, name}]
 *   masters [{id, name}], codes [{id, name}]
 */
function eppProfCatalog(): array
{
    $subs = [];
    foreach (multiRec("SELECT TO_CHAR(ID) AS ID, TO_CHAR(MNU_ID) AS MNU_ID, SMNU_NAME FROM BCS_SUBMENU WHERE STATUS = 'A' ORDER BY SMNU_NAME") ?: [] as $s) {
        $subs[$s['MNU_ID']][] = ['id' => $s['ID'], 'name' => trim((string)$s['SMNU_NAME'])];
    }
    $menus = [];
    foreach (multiRec("SELECT TO_CHAR(ID) AS ID, TO_CHAR(MOD_ID) AS MOD_ID, MNU_NAME FROM BCS_MENU WHERE STATUS = 'A' ORDER BY MNU_NAME") ?: [] as $m) {
        if (!empty($subs[$m['ID']])) {
            $menus[$m['MOD_ID']][] = ['id' => $m['ID'], 'name' => trim((string)$m['MNU_NAME']), 'items' => $subs[$m['ID']]];
        }
    }
    $menu = [];
    foreach (multiRec("SELECT TO_CHAR(ID) AS ID, MOD_NAME FROM BCS_MODULES WHERE STATUS = 'A' ORDER BY MOD_NAME") ?: [] as $mod) {
        if (!empty($menus[$mod['ID']])) {
            $menu[] = ['id' => $mod['ID'], 'name' => trim((string)$mod['MOD_NAME']), 'menus' => $menus[$mod['ID']]];
        }
    }

    $tasks = [];
    foreach (multiRec("SELECT TO_CHAR(ID) AS ID, TO_CHAR(MOD_ID) AS MOD_ID, TASK_DESC, TASK_TYPE FROM BCS_TASK_MASTER ORDER BY TASK_TYPE DESC, SEQ") ?: [] as $t) {
        $tasks[$t['MOD_ID']][] = ['id' => $t['ID'], 'name' => trim((string)$t['TASK_DESC']), 'notify' => trim((string)$t['TASK_TYPE']) === 'N'];
    }
    $task = [];
    foreach (multiRec("SELECT TO_CHAR(ID) AS ID, MOD_NAME FROM BCS_MODULES WHERE STATUS = 'A' ORDER BY SEQ, MOD_NAME") ?: [] as $mod) {
        if (!empty($tasks[$mod['ID']])) {
            $task[] = ['id' => $mod['ID'], 'name' => trim((string)$mod['MOD_NAME']), 'items' => $tasks[$mod['ID']]];
        }
    }

    $pairs = fn(array $rows) => array_map(fn($r) => ['id' => trim((string)$r['ID']), 'name' => trim((string)$r['NAME'])], $rows ?: []);
    return [
        'menu'    => $menu,
        'task'    => $task,
        'dash'    => $pairs(multiRec("SELECT TO_CHAR(ID) AS ID, DASH_LABEL AS NAME FROM BCS_DASH_MASTER WHERE ID > 13 ORDER BY DASH_LABEL")),
        'masters' => $pairs(multiRec("SELECT DISTINCT TAB_NAME AS ID, TITLE AS NAME FROM BCS_MST_TABLES ORDER BY TITLE")),
        'codes'   => $pairs(multiRec("SELECT DISTINCT TAB_NAME AS ID, TITLE AS NAME FROM BCS_MST_CODE_TABLES ORDER BY TITLE")),
    ];
}

/** The ticked values of one part: [table, value column]. */
const EPP_PROF_PARTS = [
    'menu'    => ['BCS_PROFILE_MENU', 'SUB_MENU_ID'],
    'task'    => ['BCS_PROFILE_TASK', 'TASK_ID'],
    'dash'    => ['BCS_PROFILE_DASH', 'DASH_ID'],
    'masters' => ['BCS_PROFILE_MASTERS', 'TAB_NAME'],
    'codes'   => ['BCS_PROFILE_MASTER_CODES', 'TAB_NAME'],
];

function eppProfTicked(string $part, string $id): array
{
    [$table, $col] = EPP_PROF_PARTS[$part];
    return array_values(array_unique(array_map(
        fn($r) => trim((string)$r['V']),
        multiRec("SELECT TO_CHAR({$col}) AS V FROM {$table} WHERE PROFILE_ID = :p_id", [':p_id' => $id]) ?: []
    )));
}

/** The users holding the profile: [{userCode, empCode, name}] (rights are keyed by login id or employee code). */
function eppProfUsers(string $id): array
{
    return array_map(fn($r) => [
        'userCode' => trim((string)$r['USER_CODE']),
        'empCode'  => trim((string)$r['EMP_CODE']),
        'name'     => trim((string)$r['NAME']),
    ], multiRec(
        "SELECT R.USER_CODE, U.EMP_CODE, NVL(GET_EMP_NAME(U.EMP_CODE), U.NAME) AS NAME
           FROM BCS_USER_RIGHTS R JOIN BCS_USERS U ON TRIM(R.USER_CODE) IN (TRIM(U.CODE), TRIM(U.EMP_CODE))
          WHERE R.PROFILE_ID = :p_id AND NVL(R.STATUS, 'A') = 'A' ORDER BY R.USER_CODE",
        [':p_id' => $id]
    ) ?: []);
}

/** One profile; null when not found: {code, basic: {PROFILE_DESC, PROFILE_DETAIL}, status, menu, task, dash, masters, codes, users}. */
function eppProfGet(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $row = multiRec(
        "SELECT TO_CHAR(PROFILE_ID) AS ID, PROFILE_DESC, PROFILE_DETAIL, STATUS FROM BCS_PROFILES WHERE PROFILE_ID = :p_id",
        [':p_id' => $id]
    )[0] ?? null;
    if (!$row) {
        return null;
    }
    $profile = [
        'code'   => $row['ID'],
        'status' => trim((string)$row['STATUS']),
        'basic'  => ['PROFILE_DESC' => trim((string)$row['PROFILE_DESC']), 'PROFILE_DETAIL' => trim((string)$row['PROFILE_DETAIL'])],
        'users'  => eppProfUsers($id),
    ];
    foreach (array_keys(EPP_PROF_PARTS) as $part) {
        $profile[$part] = eppProfTicked($part, $id);
    }
    return $profile;
}
