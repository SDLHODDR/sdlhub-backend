<?php
/*
 * The single master table EPT_MASTER_DATA: every small ePortal list, told apart by CATEGORY.
 * Columns: ID, NAME (short code), DISPLAY_VALUE (text on the forms), DISPLAY_ORDER,
 * STATUS (A = active, I = inactive), CATEGORY, CHG_BY, CHG_ON.
 * See sql/eportal/2026-12-15_master_data.sql.
 *
 * Two kinds of lists:
 *  - records store the row's ID: PROJECT, TIMESHEET_CATEGORY, CONF_ROOM_FACILITY;
 *  - records store the row's NAME (the code they always held, e.g. OUT_TYPE 'OD'):
 *    the lists in MASTER_CODE_LISTS.
 *
 * Needs the sql helpers (functions.php) and $sql___func___con already set up.
 */

const MASTER_PROJECT = 'PROJECT';
const MASTER_TIMESHEET_CATEGORY = 'TIMESHEET_CATEGORY';
const MASTER_CONF_ROOM_FACILITY = 'CONF_ROOM_FACILITY';
const MASTER_CONF_ROOM_LOCATION = 'CONF_ROOM_LOCATION';
const MASTER_OUTDOOR_DUTY_TYPE = 'OUTDOOR_DUTY_TYPE';
const MASTER_TRAVEL_MODE = 'TRAVEL_MODE';
const MASTER_TRAVEL_CLASS = 'TRAVEL_CLASS';
const MASTER_TASK_STATUS = 'TIMESHEET_TASK_STATUS';
const MASTER_BROADCAST_TYPE = 'BROADCAST_TYPE'; // I Information, A Important, U Urgent (popup colour by code)
const MASTER_BROADCAST_STATUS = 'BROADCAST_STATUS'; // A Active (shown), C Closed (not shown)
const MASTER_HD_CATEGORY = 'HELPDESK_CATEGORY';
const MASTER_HD_PRIORITY = 'HELPDESK_PRIORITY'; // U Urgent, H High, M Medium, L Low (due hours by code)

/* Lists whose NAME is stored in the records: where, and how many bytes the column holds.
   'fixed': names the program itself relies on; they cannot be deleted, renamed or made inactive. */
const MASTER_CODE_LISTS = [
    MASTER_CONF_ROOM_LOCATION => ['table' => 'EPT_CONF_ROOMS',          'column' => 'ROOM_LOCATION', 'max' => 10, 'record' => 'conference room'],
    MASTER_OUTDOOR_DUTY_TYPE  => ['table' => 'EPT_EMPLOYEE_GPASS',      'column' => 'OUT_TYPE',      'max' => 2,  'record' => 'outdoor duty request'],
    MASTER_TRAVEL_MODE        => ['table' => 'EPT_BCS_TRVLTKT_REQUEST', 'column' => 'TRVL_MODE',     'max' => 1,  'record' => 'ticket request'],
    MASTER_TRAVEL_CLASS       => ['table' => 'EPT_BCS_TRVLTKT_REQUEST', 'column' => 'TRVL_CLASS',    'max' => 20, 'record' => 'ticket request'],
    MASTER_TASK_STATUS        => ['table' => 'EPT_TIMESHEET_TASK',      'column' => 'TASK_STATUS',   'max' => 1,  'record' => 'timesheet task', 'fixed' => ['C']],
    MASTER_BROADCAST_TYPE     => ['table' => 'EPT_BROADCAST',           'column' => 'MSG_TYPE',      'max' => 1,  'record' => 'broadcast message', 'fixed' => ['I', 'A', 'U']],
    MASTER_BROADCAST_STATUS   => ['table' => 'EPT_BROADCAST',           'column' => 'STATUS',        'max' => 1,  'record' => 'broadcast message', 'fixed' => ['A', 'C']],
    MASTER_HD_CATEGORY        => ['table' => 'EPT_HD_TICKET',           'column' => 'CATEGORY',      'max' => 50, 'record' => 'helpdesk ticket'],
    MASTER_HD_PRIORITY        => ['table' => 'EPT_HD_TICKET',           'column' => 'PRIORITY',      'max' => 1,  'record' => 'helpdesk ticket', 'fixed' => ['U', 'H', 'M', 'L']],
];

/* Rows with this CATEGORY are the lists themselves (left side of Maintenance > Masters). */
const MASTER_CATEGORY = 'CATEGORY';

/** Rows of one list in display order; only the active ones unless $all. */
function masterDataRows(string $category, bool $all = false): array
{
    return multiRec(
        "SELECT ID, NAME, DISPLAY_VALUE, DISPLAY_ORDER, STATUS
           FROM EPT_MASTER_DATA
          WHERE CATEGORY = :CATEGORY" . ($all ? "" : " AND STATUS = 'A'") . "
          ORDER BY DISPLAY_ORDER, UPPER(DISPLAY_VALUE)",
        [':CATEGORY' => $category]
    ) ?: [];
}

/** Active rows of one list for a dropdown: [{ value, label }]. */
function masterDataOptions(string $category): array
{
    return array_map(
        fn($r) => ['value' => (int)$r['ID'], 'label' => $r['DISPLAY_VALUE']],
        masterDataRows($category)
    );
}

/** True when the ID is an active row of that list. */
function masterDataIsActive(string $category, int $id): bool
{
    return (bool)multiRec(
        "SELECT ID FROM EPT_MASTER_DATA WHERE ID = :ID AND CATEGORY = :CATEGORY AND STATUS = 'A'",
        [':ID' => $id, ':CATEGORY' => $category]
    );
}

/* ---------- lists whose NAME is stored (MASTER_CODE_LISTS) ---------- */

/** NAME => DISPLAY_VALUE of every row, inactive ones too (old records still show their text). */
function masterDataLabels(string $category): array
{
    static $labels = [];
    if (!isset($labels[$category])) {
        $labels[$category] = array_column(masterDataRows($category, true), 'DISPLAY_VALUE', 'NAME');
    }
    return $labels[$category];
}

/** Text of a stored code; the code itself when it is not in the list. */
function masterDataLabel(string $category, $code): string
{
    return (string)(masterDataLabels($category)[(string)$code] ?? $code);
}

/**
 * Active rows for a dropdown that stores the NAME: [{ value, label }].
 * $current (the value of the record being edited) is added when it is no longer active,
 * so opening an old record does not lose it.
 */
function masterDataCodeOptions(string $category, string $current = ''): array
{
    $options = array_map(
        fn($r) => ['value' => $r['NAME'], 'label' => $r['DISPLAY_VALUE']],
        masterDataRows($category)
    );
    if ($current !== '' && !in_array($current, array_column($options, 'value'), true)) {
        $options[] = ['value' => $current, 'label' => masterDataLabel($category, $current)];
    }
    return $options;
}

/** True when the code is an active row of that list. */
function masterDataIsActiveCode(string $category, string $code): bool
{
    return in_array($code, array_column(masterDataRows($category), 'NAME'), true);
}

/** SQL expression for the text of a stored code. Both arguments come from the code, never from a request. */
function masterDataLabelSql(string $category, string $column): string
{
    return "NVL((SELECT MD.DISPLAY_VALUE FROM EPT_MASTER_DATA MD WHERE MD.CATEGORY = '$category' AND MD.NAME = $column), $column)";
}
