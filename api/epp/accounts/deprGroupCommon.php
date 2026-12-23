<?php
/*
 * EPP > Accounts > Asset > Item Group (old depr_item_groups.php "Depreciation Item Groups" + asset_location_sv.php;
 * no task): a depreciation group of an item group (method, purpose, type) and its rates by period.
 *
 *   BCS_DEPR_ITEM_GROUPS    ID, GRP_DESCR, ITEM_GRP (BCS_ITEM_GROUPS.IGRP_ID), DEPR_METHOD (BCS_DEPR_METHODS.DPRM_CODE),
 *                           PURPOSE (BCS_DEPR_PURPOSE.DPRP_CODE), DEPR_TYPE (BCS_DEPR_TYPE.DTYP_CODE), STATUS, CHG_ON, CHG_BY
 *   BCS_DEPR_ITEMGRP_RATES  ID, ITEMGRP_ID, DEPR_PERC, EFF_FROM, EFF_TO, STATUS
 * As the old page, every save sets the status 'N'; rates are added and deleted (not changed).
 *
 * The yearly process (yearly_process_sv.php) takes the group of an item group + purpose + type and the one rate
 * whose dates meet the year; so here those three are unique, and a group's rate periods can't overlap (added rules).
 * Not carried over (old bug): the rates table looked up the rates of the wrong group (by a rate's ID).
 * IDs: MAX + 1 under a table lock (the old inserts gave none; a table trigger may still set its own).
 */

require_once __DIR__ . "/acctCommon.php";        // eppAcSizes, eppAcBy, eppAcFail
require_once __DIR__ . "/tranSetupCommon.php";   // eppTsText, eppTsDate
require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess, eppItemNumSql

const EPP_DIG_PROC = 'depr_item_groups.php';
const EPP_DIG_SCREEN = 'Item Group';

function eppDigAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_DIG_PROC, EPP_DIG_SCREEN, null, $needEdit);
}

function eppDigT($v): string
{
    return trim((string)($v ?? ''));
}

function eppDigFail(array $e): void
{
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }
}

/** {descr, percDigits, percScale}; rate columns present: {chgOn, chgBy, status}. */
function eppDigSizes(): array
{
    $s = eppAcSizes(['BCS_DEPR_ITEM_GROUPS', 'BCS_DEPR_ITEMGRP_RATES']);
    $g = $s['BCS_DEPR_ITEM_GROUPS'] ?? [];
    $r = $s['BCS_DEPR_ITEMGRP_RATES'] ?? [];
    $perc = $r['DEPR_PERC'] ?? null;
    $scale = is_array($perc) && $perc[0] > 0 ? $perc[1] : 4;
    return [
        'descr'      => is_int($g['GRP_DESCR'] ?? null) && $g['GRP_DESCR'] > 0 ? $g['GRP_DESCR'] : 100,
        'percScale'  => $scale,
        'percDigits' => is_array($perc) && $perc[0] > 0 ? $perc[0] - $perc[1] : 3,
        'rateChg'    => isset($r['CHG_ON'], $r['CHG_BY']),
        'rateStatus' => isset($r['STATUS']),
        'groupBy'    => is_int($g['CHG_BY'] ?? null) && $g['CHG_BY'] > 0 ? $g['CHG_BY'] : 10,
    ];
}

/** [{value, label}] from a V / D query. */
function eppDigOptions(string $sql): array
{
    return array_map(fn($r) => ['value' => eppDigT($r['V']), 'label' => eppDigT($r['D'])], multiRec($sql) ?: []);
}

/** The four lists: {itemGroups, methods, purposes, types}. */
function eppDigLists(): array
{
    return [
        'itemGroups' => eppDigOptions("SELECT TO_CHAR(IGRP_ID) AS V, IGRP_DESC AS D FROM BCS_ITEM_GROUPS ORDER BY IGRP_ID"),
        'methods'    => eppDigOptions("SELECT TO_CHAR(DPRM_CODE) AS V, DPRM_DESC AS D FROM BCS_DEPR_METHODS ORDER BY DPRM_ID"),
        'purposes'   => eppDigOptions("SELECT TO_CHAR(DPRP_CODE) AS V, DPRP_DESC AS D FROM BCS_DEPR_PURPOSE ORDER BY DPRP_ID"),
        'types'      => eppDigOptions("SELECT TO_CHAR(DTYP_CODE) AS V, DTYP_DESC AS D FROM BCS_DEPR_TYPE ORDER BY DTYP_ID"),
    ];
}

/** Every group (picker, table view): [{id, descr, itemGroup, method, purpose, type (codes), ...Text, rates, changed*}]. */
function eppDigList(): array
{
    return array_map(fn($r) => [
        'id'            => (string)$r['ID'],
        'descr'         => eppDigT($r['GRP_DESCR']),
        'itemGroup'     => eppDigT($r['ITEM_GRP']),
        'itemGroupText' => eppDigT($r['IGRP_DESC']),
        'method'        => eppDigT($r['DEPR_METHOD']),
        'methodText'    => eppDigT($r['DPRM_DESC']),
        'purpose'       => eppDigT($r['PURPOSE']),
        'purposeText'   => eppDigT($r['DPRP_DESC']),
        'type'          => eppDigT($r['DEPR_TYPE']),
        'typeText'      => eppDigT($r['DTYP_DESC']),
        'status'        => eppDigT($r['STATUS']),
        'rates'         => (int)$r['RATES'],
        'changedOn'     => eppDigT($r['CHG_TXT']),
        'changedBy'     => eppDigT($r['BY_NAME']),
        'changedKey'    => eppDigT($r['CHG_KEY']),
    ], multiRec(
        "SELECT TO_CHAR(A.ID) AS ID, A.GRP_DESCR, TO_CHAR(A.ITEM_GRP) AS ITEM_GRP, B.IGRP_DESC, TO_CHAR(A.DEPR_METHOD) AS DEPR_METHOD,
                C.DPRM_DESC, TO_CHAR(A.PURPOSE) AS PURPOSE, P.DPRP_DESC, TO_CHAR(A.DEPR_TYPE) AS DEPR_TYPE, T.DTYP_DESC, A.STATUS,
                (SELECT COUNT(1) FROM BCS_DEPR_ITEMGRP_RATES R WHERE R.ITEMGRP_ID = A.ID) AS RATES,
                TO_CHAR(A.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(A.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME
           FROM BCS_DEPR_ITEM_GROUPS A
           LEFT JOIN BCS_ITEM_GROUPS B ON TO_CHAR(B.IGRP_ID) = TO_CHAR(A.ITEM_GRP)
           LEFT JOIN BCS_DEPR_METHODS C ON TO_CHAR(C.DPRM_CODE) = TO_CHAR(A.DEPR_METHOD)
           LEFT JOIN BCS_DEPR_PURPOSE P ON TO_CHAR(P.DPRP_CODE) = TO_CHAR(A.PURPOSE)
           LEFT JOIN BCS_DEPR_TYPE T ON TO_CHAR(T.DTYP_CODE) = TO_CHAR(A.DEPR_TYPE)
          ORDER BY A.ID"
    ) ?: []);
}

function eppDigRow(string $id): ?array
{
    foreach (eppDigList() as $g) {
        if ($g['id'] === $id) {
            return $g;
        }
    }
    return null;
}

/** A group's rates, latest first: [{id, perc, from, to (YYYY-MM-DD)}]. */
function eppDigRates(string $id): array
{
    return array_map(fn($r) => [
        'id'   => (string)$r['ID'],
        'perc' => eppDigT($r['PERC']),
        'from' => eppDigT($r['F']),
        'to'   => eppDigT($r['T']),
    ], multiRec(
        "SELECT TO_CHAR(ID) AS ID, TO_CHAR(DEPR_PERC, 'FM9999999990.0999') AS PERC,
                TO_CHAR(EFF_FROM, 'YYYY-MM-DD') AS F, TO_CHAR(EFF_TO, 'YYYY-MM-DD') AS T
           FROM BCS_DEPR_ITEMGRP_RATES WHERE ITEMGRP_ID = TO_NUMBER(:p_id) ORDER BY EFF_FROM DESC, ID DESC",
        [':p_id' => $id]
    ) ?: []);
}

/** {canEdit, list, sizes, itemGroups, methods, purposes, types[, group, rates]}. */
function eppDigLoad(bool $canEdit, string $id = ''): array
{
    $out = ['canEdit' => $canEdit, 'list' => eppDigList(), 'sizes' => eppDigSizes()] + eppDigLists();
    if ($id !== '') {
        $g = null;
        foreach ($out['list'] as $r) {
            if ($r['id'] === $id) {
                $g = $r;
            }
        }
        if (!$g) {
            apiResponse(false, "This item group wasn't found.", null, 404);
        }
        $out['group'] = $g;
        $out['rates'] = eppDigRates($id);
    }
    return $out;
}

function eppDigNextId(string $table): string
{
    $none = [];
    eppTaskExec("LOCK TABLE {$table} IN EXCLUSIVE MODE", $none);
    return (string)(multiRec("SELECT NVL(MAX(ID), 0) + 1 AS N FROM {$table}")[0]['N'] ?? '1');
}

/** Saves a group (new when $id is ''); returns its id. */
function eppDigSave(string $id, array $in, string $empCode): string
{
    $old = $id !== '' ? eppDigRow($id) : null;
    if ($id !== '' && !$old) {
        apiResponse(false, "This item group wasn't found.", null, 404);
    }
    $sizes = eppDigSizes();
    $lists = eppDigLists();
    $e = [];
    $descr = eppTsText($e, 'descr', $in['descr'] ?? '', 'description', $sizes['descr'], true, false);
    $pick = [];
    foreach ([['itemGroup', 'itemGroups', 'item group'], ['method', 'methods', 'depreciation method'],
              ['purpose', 'purposes', 'purpose'], ['type', 'types', 'depreciation type']] as [$f, $list, $label]) {
        $v = eppDigT($in[$f] ?? '');
        $known = array_column($lists[$list], 'value');
        if ($v === '') {
            $e[$f] = "Please select the {$label}.";
        } elseif (!in_array($v, $known, true) && !($old && $old[$f] === $v)) {
            $e[$f] = "Please select the {$label} from the list.";
        }
        $pick[$f] = $v;
    }
    if (!$e) {
        foreach (eppDigList() as $g) {
            if ($g['id'] !== $id && $g['itemGroup'] === $pick['itemGroup'] && $g['purpose'] === $pick['purpose'] && $g['type'] === $pick['type']) {
                $e['type'] = "{$g['descr']} is already the {$g['typeText']} group of this item group and purpose.";
                break;
            }
        }
    }
    eppDigFail($e);
    $b = [':p_descr' => $descr, ':p_grp' => $pick['itemGroup'], ':p_method' => $pick['method'], ':p_purpose' => $pick['purpose'],
          ':p_type' => $pick['type'], ':p_chg' => mb_substr(mb_strtoupper($empCode), 0, $sizes['groupBy'])];
    if ($old) {
        $b[':p_id'] = $id;
        eppTaskExec(
            "UPDATE BCS_DEPR_ITEM_GROUPS SET GRP_DESCR = :p_descr, ITEM_GRP = :p_grp, DEPR_METHOD = :p_method, PURPOSE = :p_purpose,
                    DEPR_TYPE = :p_type, STATUS = 'N', CHG_ON = SYSDATE, CHG_BY = :p_chg
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
        return $id;
    }
    $b[':p_id'] = eppDigNextId('BCS_DEPR_ITEM_GROUPS');
    $b[':p_saved'] = '';
    eppTaskExec(
        "INSERT INTO BCS_DEPR_ITEM_GROUPS (ID, GRP_DESCR, ITEM_GRP, DEPR_METHOD, PURPOSE, DEPR_TYPE, STATUS, CHG_ON, CHG_BY)
         VALUES (TO_NUMBER(:p_id), :p_descr, :p_grp, :p_method, :p_purpose, :p_type, 'N', SYSDATE, :p_chg)
         RETURNING TO_CHAR(ID) INTO :p_saved",
        $b,
        [':p_saved']
    );
    return (string)($b[':p_saved'] ?: $b[':p_id']);
}

/** Adds a rate to the group: {perc, from, to}; the periods of a group can't overlap. */
function eppDigAddRate(array $grp, array $in, string $empCode): void
{
    $sizes = eppDigSizes();
    $e = [];
    $perc = eppDigT($in['perc'] ?? '');
    $from = eppTsDate($in['from'] ?? '');
    $to = eppTsDate($in['to'] ?? '');
    $num = '/^\d{1,' . max(1, $sizes['percDigits']) . '}(\.\d{1,' . max(1, $sizes['percScale']) . '})?$/';
    if ($perc === '') {
        $e['perc'] = "Please enter the depreciation %.";
    } elseif (!preg_match($num, $perc) || (float)$perc <= 0 || (float)$perc > 100) {
        $e['perc'] = "The depreciation % must be above 0 and at most 100, with up to {$sizes['percScale']} decimals.";
    }
    if (!$from) {
        $e['from'] = $from === '' ? "Please enter the effective from date." : "Please enter a valid date.";
    }
    if (!$to) {
        $e['to'] = $to === '' ? "Please enter the effective to date." : "Please enter a valid date.";
    } elseif ($from && $to < $from) {
        $e['to'] = "The effective to date can't be before the effective from date.";
    }
    if (!$e) {
        foreach (eppDigRates($grp['id']) as $r) {
            if ($r['from'] <= $to && ($r['to'] === '' || $r['to'] >= $from)) {
                $e['from'] = "This period overlaps the rate of {$r['perc']}% (" . date('d-M-Y', strtotime($r['from']))
                    . ($r['to'] !== '' ? " to " . date('d-M-Y', strtotime($r['to'])) : " onwards") . ").";
                break;
            }
        }
    }
    eppDigFail($e);
    $cols = 'ID, ITEMGRP_ID, DEPR_PERC, EFF_FROM, EFF_TO';
    $vals = "TO_NUMBER(:p_id), TO_NUMBER(:p_grp), " . eppItemNumSql(':p_perc') . ", TO_DATE(:p_from, 'YYYY-MM-DD'), TO_DATE(:p_to, 'YYYY-MM-DD')";
    $b = [':p_grp' => $grp['id'], ':p_perc' => $perc, ':p_from' => $from, ':p_to' => $to];
    if ($sizes['rateStatus']) {
        $cols .= ', STATUS';
        $vals .= ", 'N'";
    }
    if ($sizes['rateChg']) {
        $cols .= ', CHG_ON, CHG_BY';
        $vals .= ', SYSDATE, :p_chg';
        $b[':p_chg'] = eppAcBy($empCode);
    }
    $b[':p_id'] = eppDigNextId('BCS_DEPR_ITEMGRP_RATES');
    eppTaskExec("INSERT INTO BCS_DEPR_ITEMGRP_RATES ({$cols}) VALUES ({$vals})", $b);
    eppDigTouch($grp['id'], $empCode);
}

function eppDigDeleteRate(array $grp, string $rateId, string $empCode): void
{
    $b = [':p_id' => $rateId, ':p_grp' => $grp['id']];
    if (eppTaskExec("DELETE FROM BCS_DEPR_ITEMGRP_RATES WHERE ID = TO_NUMBER(:p_id) AND ITEMGRP_ID = TO_NUMBER(:p_grp)", $b) !== 1) {
        apiResponse(false, "This rate is no longer there. Please reload.", null, 404);
    }
    eppDigTouch($grp['id'], $empCode);
}

/** A rate change is a change of the group: status 'N', changed now (the change log, last changed first). */
function eppDigTouch(string $id, string $empCode): void
{
    $b = [':p_id' => $id, ':p_chg' => mb_substr(mb_strtoupper($empCode), 0, eppDigSizes()['groupBy'])];
    eppTaskExec("UPDATE BCS_DEPR_ITEM_GROUPS SET STATUS = 'N', CHG_ON = SYSDATE, CHG_BY = :p_chg WHERE ID = TO_NUMBER(:p_id)", $b);
}
