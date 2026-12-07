<?php
/*
 * EPP > Item Type (old item_type.php / item_type_sv.php). BCS_ITEM_TYPE: ITEM_TYPE, DESCR, STATUS.
 * Access: users whose EPP profiles have the screen.
 */

require_once __DIR__ . "/itemCommon.php";

eppItemAccess($empCode, 'item_type.php', 'Item Type');

/** All item types, by code: [{ code, descr, status, label }]. */
function eppItemTypeList(): array
{
    return array_map(function ($r) {
        $code = trim((string)$r['ITEM_TYPE']);
        $descr = trim((string)($r['DESCR'] ?? ''));
        return [
            'code'   => $code,
            'descr'  => $descr,
            'status' => trim((string)($r['STATUS'] ?? '')),
            'label'  => $code . ($descr !== '' ? " - {$descr}" : ''),
        ];
    }, multiRec("SELECT ITEM_TYPE, DESCR, STATUS FROM BCS_ITEM_TYPE ORDER BY ITEM_TYPE") ?: []);
}
