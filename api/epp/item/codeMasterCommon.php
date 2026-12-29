<?php
/*
 * EPP > Inventory masters kept as plain code lists: Unit of Measure (BCS_UOM, menu uom.php)
 * and Packing (BCS_PACKING, menu packing.php). The old EPP had no page for them; the forms
 * follow the tables. Every save sets CHG_ON / CHG_BY; the status is chosen on the form (no
 * authorization step). Text is saved in capitals.
 *
 * Request parameter "screen" picks the list (uom | packing).
 */

require_once __DIR__ . "/itemCommon.php";

const EPP_CM_ROUNDS = [
    ['value' => 'N', 'label' => 'None'], ['value' => 'X', 'label' => 'Next'],
    ['value' => 'R', 'label' => 'Near'], ['value' => 'P', 'label' => 'Previous'],
];

/**
 * Screens: table, key, menu page, name, fields: name => [label, type (key | text | int | num | select),
 * required, options key].
 */
const EPP_CODE_MASTERS = [
    'uom' => [
        'table' => 'BCS_UOM', 'key' => 'UNIT', 'proc' => 'uom.php', 'name' => 'Unit of Measure', 'what' => 'unit',
        'fields' => [
            'UNIT'     => ['Unit', 'key', true, null],
            'DESCR'    => ['Description', 'text', true, null],
            'SH_DESCR' => ['Short Description', 'text', false, null],
            'DEC_OPT'  => ['Decimals', 'int', false, null],
            'ROUND'    => ['Round', 'select', false, 'rounds'],
            'ROUND_TO' => ['Round To', 'num', false, null],
            'STATUS'   => ['Status', 'select', true, 'statuses'],
        ],
    ],
    'packing' => [
        'table' => 'BCS_PACKING', 'key' => 'PACK_CODE', 'proc' => 'packing.php', 'name' => 'Packing', 'what' => 'packing',
        'fields' => [
            'PACK_CODE' => ['Pack Code', 'key', true, null],
            'DESCR'     => ['Description', 'text', true, null],
            'CAPACITY'  => ['Capacity', 'num', true, null],
            'UNIT'      => ['Unit', 'select', true, 'units'],
            'STATUS'    => ['Status', 'select', true, 'statuses'],
        ],
    ],
    // Sales > Pricelist > Pricelist Trades (old price_trade.php, "Units"): the same BCS_PACKING list, from that menu.
    'pricetrade' => [
        'table' => 'BCS_PACKING', 'key' => 'PACK_CODE', 'proc' => 'price_trade.php', 'name' => 'Pricelist Trades', 'what' => 'trade',
        'fields' => [
            'PACK_CODE' => ['Pack Code', 'key', true, null],
            'DESCR'     => ['Description', 'text', true, null],
            'CAPACITY'  => ['Capacity', 'num', true, null],
            'UNIT'      => ['Unit', 'select', true, 'units'],
            'STATUS'    => ['Status', 'select', true, 'statuses'],
        ],
    ],
];

$eppCmScreen = strtolower(trim((string)($_GET['screen'] ?? $data['screen'] ?? '')));
if (!isset(EPP_CODE_MASTERS[$eppCmScreen])) {
    apiResponse(false, "Unknown screen.", null, 400);
}
$eppCm = EPP_CODE_MASTERS[$eppCmScreen];
eppItemAccess($empCode, $eppCm['proc'], $eppCm['name']);

/** The screen's lists. */
function eppCmOptions(array $cm): array
{
    $options = ['statuses' => EPP_ITEM_STATUSES];
    foreach ($cm['fields'] as [, , , $key]) {
        if ($key === 'rounds') {
            $options['rounds'] = EPP_CM_ROUNDS;
        } elseif ($key === 'units') {
            $options['units'] = eppItemOpts(multiRec("SELECT UNIT AS V, DESCR AS D FROM BCS_UOM WHERE STATUS = 'A' ORDER BY UNIT"));
        }
    }
    return $options;
}

/** All rows, by code: [{code, label, status, changedOn, changedBy, values: {FIELD: text}}]. */
function eppCmList(array $cm, ?string $code = null): array
{
    $cols = [];
    foreach ($cm['fields'] as $f => [, $type]) {
        $cols[] = in_array($type, ['int', 'num'], true) ? "TO_CHAR({$f}, 'FM999999999999990.999') AS {$f}" : $f;
    }
    $binds = [];
    $where = '';
    if ($code !== null) {
        $where = "WHERE {$cm['key']} = :p_code";
        $binds[':p_code'] = $code;
    }
    return array_map(function ($r) use ($cm) {
        $values = [];
        foreach ($cm['fields'] as $f => [, $type]) {
            $values[$f] = trim((string)($r[$f] ?? ''));
            if (in_array($type, ['int', 'num'], true)) {
                $values[$f] = rtrim($values[$f], '.'); // "5." from the FM mask -> "5"
            }
        }
        $code = $values[$cm['key']];
        return [
            'code'      => $code,
            'label'     => $code . ($values['DESCR'] !== '' ? " - {$values['DESCR']}" : '') . ($values['STATUS'] === 'A' ? '' : ' (Inactive)'),
            'status'    => $values['STATUS'],
            'changedOn' => (string)($r['CHG_TXT'] ?? ''),
            'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
            'changedKey' => (string)($r['CHG_KEY'] ?? ''), // sorts the table view, last changed first
            'values'    => $values,
        ];
    }, multiRec(
        "SELECT " . implode(', ', $cols) . ", TO_CHAR(CHG_ON, 'DD-Mon-YYYY HH24:MI') AS CHG_TXT, TO_CHAR(CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY, CHG_BY
           FROM {$cm['table']} {$where} ORDER BY {$cm['key']}",
        $binds
    ) ?: []);
}
