<?php
/*
 * EPP > Accounts > Asset > Asset Register (old asset_register.php): the details of an asset of the site (made by Add
 * Asset), with authorization.
 *
 * The old form posted to asset_opening_sv.php?saveAsset, a branch that doesn't exist (its Save did nothing). Chosen with
 * the user (2026-12-24): edit, and add a new asset with nothing picked (asked for after first choosing edit only), with
 * authorization, as the old updateRegister branch:
 *   Save                    → the changes, STATUS 'N' (master rule: change = N)
 *   Send For Authorization  → STATUS 'T', task "asset_register" (TRAN_CODE = the asset's ID)
 *   Authorize / Reject      → 'A' / back to 'N'
 * Editable: description, useful life, item group, location, asset type, install / use dates, depreciation type,
 * currency, exchange rate, the charges, the IT / Company Act depreciation groups (of the item group), remarks.
 * Total Value = original + tax + tax reco + excise + install + commission + insurance + other + exchange difference
 * (as updateRegister). Asset code, item, GRN, supplier, original value, tax and the depreciation figures stay as they
 * are (Add Asset and the yearly process write them).
 */

require_once __DIR__ . "/acctCommon.php";        // eppAcSizes, eppAcBy
require_once __DIR__ . "/tranSetupCommon.php";   // eppTsDate
require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess, eppItemNumSql

const EPP_ASR_PROC = 'asset_register.php';
const EPP_ASR_SCREEN = 'Asset Register';
const EPP_ASR_TASK = 'asset_register';
const EPP_ASR_STATUS = ['N' => 'Not Authorized', 'T' => 'Sent for authorization', 'A' => 'Authorized'];
const EPP_ASR_NUM = "'FM99999999999990.00'";
/** Amount inputs that make up the total: input => column. */
const EPP_ASR_CHARGES = [
    'taxReco' => 'TAX_RECO_AMT', 'excise' => 'EXCISE_AMT', 'install' => 'INSTALL_CHGS', 'comm' => 'COMM_CHGS',
    'insur' => 'INSUR_CHGS', 'other' => 'OTHER_CHGS', 'diffExch' => 'DIFF_AMT_EXCH',
];

function eppAsrT($v): string
{
    return trim((string)($v ?? ''));
}

function eppAsrFail(string $message, array $errors = [], int $code = 400): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message, null, $code, $errors);
}

/** {descr, remarks, life (digits)}: sizes of the text inputs. */
function eppAsrSizes(): array
{
    $s = eppAcSizes(['BCS_ASSET_REGISTER'])['BCS_ASSET_REGISTER'] ?? [];
    $len = fn($c, $d) => is_int($s[$c] ?? null) && $s[$c] > 0 ? $s[$c] : $d;
    $life = $s['USEFUL_LIFE'] ?? null;
    return [
        'descr' => $len('DESCR', 40), 'remarks' => $len('REMARKS', 40),
        'life' => is_array($life) && $life[0] > 0 ? $life[0] - $life[1] : 4, 'by' => $len('CHG_BY', 10),
    ];
}

/** [{value, label}] from a V / D query. */
function eppAsrOptions(string $sql, array $binds = []): array
{
    return array_map(fn($r) => ['value' => eppAsrT($r['V']), 'label' => eppAsrT($r['D'])] + (isset($r['G']) ? ['group' => eppAsrT($r['G'])] : []),
        multiRec($sql, $binds) ?: []);
}

/** The dropdowns. deprGroups carry their item group (the page shows those of the asset's item group). */
function eppAsrLists(): array
{
    return [
        'itemGroups' => eppAsrOptions("SELECT TO_CHAR(IGRP_ID) AS V, IGRP_DESC AS D FROM BCS_ITEM_GROUPS ORDER BY IGRP_DESC"),
        'locations'  => eppAsrOptions(
            "SELECT TRIM(ALOC_CODE) AS V, TRIM(ALOC_CODE) || ' - ' || NVL(TRIM(DESCR), TRIM(SH_DESCR)) AS D FROM BCS_ASSET_LOCATION ORDER BY ALOC_CODE"
        ),
        'assetTypes' => eppAsrOptions("SELECT TRIM(TYPE_CODE) AS V, TYPE_DESC AS D FROM BCS_ASSET_TYPE ORDER BY TYPE_ID"),
        'deprTypes'  => eppAsrOptions("SELECT TRIM(DTYP_CODE) AS V, DTYP_DESC AS D FROM BCS_DEPR_TYPE ORDER BY DTYP_ID"),
        'currencies' => eppAsrOptions("SELECT TRIM(CURR_CODE) AS V, TRIM(CURR_CODE) AS D FROM BCS_CURRENCY ORDER BY 1"),
        'deprGroups' => eppAsrOptions(
            "SELECT TO_CHAR(D.ID) AS V, D.GRP_DESCR || ' - ' || I.IGRP_DESC AS D, TO_CHAR(D.ITEM_GRP) AS G
               FROM BCS_DEPR_ITEM_GROUPS D JOIN BCS_ITEM_GROUPS I ON TO_CHAR(I.IGRP_ID) = TO_CHAR(D.ITEM_GRP)
              ORDER BY I.IGRP_DESC, D.GRP_DESCR"
        ),
    ];
}

/** The site's assets (picker, table view), last changed first on the page: [{id, code, descr, ...changed*}]. */
function eppAsrList(string $site): array
{
    $n = EPP_ASR_NUM;
    return array_map(fn($r) => [
        'id' => eppAsrT($r['ID']), 'code' => eppAsrT($r['ASSET_CODE']), 'descr' => eppAsrT($r['DESCR']),
        'item' => eppAsrT($r['ITEM_CODE']), 'location' => eppAsrT($r['ALOC_CODE']), 'total' => eppAsrT($r['TV']),
        'status' => eppAsrT($r['STATUS']), 'statusText' => EPP_ASR_STATUS[eppAsrT($r['STATUS'])] ?? eppAsrT($r['STATUS']),
        'changedOn' => eppAsrT($r['CHG_TXT']), 'changedBy' => eppAsrT($r['BY_NAME']), 'changedKey' => eppAsrT($r['CHG_KEY']),
    ], multiRec(
        "SELECT TO_CHAR(A.ID) AS ID, A.ASSET_CODE, A.DESCR, A.ITEM_CODE, A.ALOC_CODE, TO_CHAR(A.TOTAL_VALUE, {$n}) AS TV,
                TRIM(A.STATUS) AS STATUS, TO_CHAR(A.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT,
                TO_CHAR(A.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY, NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME
           FROM BCS_ASSET_REGISTER A
          WHERE A.SITE_CODE = :p_site
          ORDER BY A.ASSET_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/** One asset, as the form shows it, or null. */
function eppAsrRow(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $n = EPP_ASR_NUM;
    $num = fn($c) => "TO_CHAR(A.{$c}, {$n}) AS {$c}";
    $charges = implode(', ', array_map($num, EPP_ASR_CHARGES));
    $r = multiRec(
        "SELECT TO_CHAR(A.ID) AS ID, A.ASSET_CODE, A.ITEM_CODE, UTILITY_PROC.GET_ITEM_DESC(A.ITEM_CODE) AS ITEM_DESC, A.DESCR,
                A.ITEM_SER, TO_CHAR(A.USEFUL_LIFE) AS USEFUL_LIFE, TO_CHAR(A.GRP_CODE) AS GRP_CODE, TRIM(A.ALOC_CODE) AS ALOC_CODE,
                TRIM(A.ASSET_TYPE) AS ASSET_TYPE, A.TRAN_ID_CREATE, TO_CHAR(A.RCP_DATE, 'YYYY-MM-DD') AS RCP_DATE, A.BILL_NO,
                TO_CHAR(A.INST_DATE, 'YYYY-MM-DD') AS INST_DATE, TO_CHAR(A.USE_DATE, 'YYYY-MM-DD') AS USE_DATE,
                TRIM(A.DEPR_TYPE) AS DEPR_TYPE, A.SUPP_CODE, S.SUPP_NAME, TRIM(A.CURR_CODE) AS CURR_CODE,
                TO_CHAR(A.EXCH_RATE, 'FM9999990.0999') AS EXCH_RATE, {$num('ORGINAL_VALUE')}, {$num('TAX_AMT')}, {$charges},
                {$num('TOTAL_VALUE')}, TO_CHAR(A.GRP_CODE_IT) AS GRP_CODE_IT, TO_CHAR(A.GRP_CODE_COMP) AS GRP_CODE_COMP,
                {$num('DEPR_AMT_1')}, {$num('RESIDUAL_VALUE_IT')}, {$num('DEPR_AMT_2')}, {$num('RESIDUAL_VALUE_COMP')},
                {$num('PROFIT_LOSS')}, A.REMARKS, TRIM(A.STATUS) AS STATUS, A.SITE_CODE
           FROM BCS_ASSET_REGISTER A LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = A.SUPP_CODE
          WHERE A.ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    );
    if (empty($r)) {
        return null;
    }
    $x = $r[0];
    $t = fn($c) => eppAsrT($x[$c] ?? '');
    $row = [
        'id' => $t('ID'), 'code' => $t('ASSET_CODE'), 'item' => $t('ITEM_CODE'),
        'itemText' => $t('ITEM_CODE') . ($t('ITEM_DESC') !== '' ? ' - ' . $t('ITEM_DESC') : ''),
        'descr' => $t('DESCR'), 'itemSer' => $t('ITEM_SER'), 'life' => $t('USEFUL_LIFE'), 'group' => $t('GRP_CODE'),
        'location' => $t('ALOC_CODE'), 'assetType' => $t('ASSET_TYPE'), 'grn' => $t('TRAN_ID_CREATE'), 'grnDate' => $t('RCP_DATE'),
        'billNo' => $t('BILL_NO'), 'instDate' => $t('INST_DATE'), 'useDate' => $t('USE_DATE'), 'deprType' => $t('DEPR_TYPE'),
        'supplier' => $t('SUPP_CODE') . ($t('SUPP_NAME') !== '' ? ' - ' . $t('SUPP_NAME') : ''), 'curr' => $t('CURR_CODE'),
        'exch' => $t('EXCH_RATE'), 'original' => $t('ORGINAL_VALUE'), 'tax' => $t('TAX_AMT'), 'total' => $t('TOTAL_VALUE'),
        'grpIt' => $t('GRP_CODE_IT'), 'grpComp' => $t('GRP_CODE_COMP'), 'deprAmtIt' => $t('DEPR_AMT_1'),
        'residualIt' => $t('RESIDUAL_VALUE_IT'), 'deprAmtComp' => $t('DEPR_AMT_2'), 'residualComp' => $t('RESIDUAL_VALUE_COMP'),
        'profitLoss' => $t('PROFIT_LOSS'), 'remarks' => $t('REMARKS'), 'status' => $t('STATUS'), 'site' => $t('SITE_CODE'),
    ];
    foreach (EPP_ASR_CHARGES as $in => $col) {
        $row[$in] = $t($col);
    }
    $row['statusText'] = EPP_ASR_STATUS[$row['status']] ?? $row['status'];
    return $row;
}

/** The page's data. $asset: the open one (or null); $canEdit: the user may change it here (menu, not from the task). */
function eppAsrLoad(string $site, ?array $asset, bool $canEdit, bool $withList = true): array
{
    // With nothing open the form adds a new asset.
    $editable = $canEdit && (!$asset || $asset['status'] !== 'T');
    return [
        'list'     => $withList ? eppAsrList($site) : [],
        'asset'    => $asset,
        'sizes'    => eppAsrSizes(),
        'itemSer'  => eppAsrItemSer(),
        'canEdit'  => $editable,
        'canSend'  => $editable && $asset && $asset['status'] === 'N',
        'canAdd'   => $canEdit,
    ] + eppAsrLists();
}

/** The asset item series (BCS_SYS_PARAMS ASSET_ITEM_SER, as the old page; AS when it isn't set). */
function eppAsrItemSer(): string
{
    return eppAsrT(multiRec("SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'ASSET_ITEM_SER'")[0]['VALUE'] ?? '') ?: 'AS';
}

/** Suppliers for the new asset's picker matching $q (code or name): [{value, label}], at most 50. */
function eppAsrSupplierSearch(string $q): array
{
    $q = mb_strtoupper(trim($q));
    return eppAsrOptions(
        "SELECT V, D FROM (
            SELECT SUPP_CODE AS V, SUPP_CODE || ' - ' || SUPP_NAME AS D FROM BCS_SUPPLIER
             WHERE (:p_q = '%%' OR SUPP_CODE LIKE :p_q ESCAPE '\' OR UPPER(SUPP_NAME) LIKE :p_q ESCAPE '\')
             ORDER BY CASE WHEN SUPP_CODE = :p_code THEN 0 ELSE 1 END, SUPP_NAME
         ) WHERE ROWNUM <= 50",
        [':p_q' => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%', ':p_code' => $q]
    );
}

/**
 * Save: the details (status N). $asset null: a new asset of the site (added 2026-12-24 at the user's request; the old
 * page had no working Save), with its code, item, supplier, GRN / bill details, original value and tax typed in.
 * Errors by input name. Returns the asset's ID. Doesn't commit.
 */
function eppAsrSave(?array $asset, array $in, string $site, string $empCode): string
{
    if ($asset && $asset['status'] === 'T') {
        eppAsrFail("This asset is waiting for authorization; it can't be changed now.", [], 409);
    }
    $sizes = eppAsrSizes();
    $lists = eppAsrLists();
    $errors = [];
    $v = fn($k) => trim(preg_replace('/\s+/u', ' ', (string)($in[$k] ?? '')));
    $old = fn($k) => $asset[$k] ?? '';

    $descr = $v('descr');
    if (mb_strlen($descr) > $sizes['descr']) {
        $errors['descr'] = "Description can be at most {$sizes['descr']} characters.";
    }
    $remarks = $v('remarks');
    if (mb_strlen($remarks) > $sizes['remarks']) {
        $errors['remarks'] = "Remarks can be at most {$sizes['remarks']} characters.";
    }
    $life = $v('life');
    if ($life === '') {
        $errors['life'] = "Please enter the useful life in months.";
    } elseif (!preg_match('/^\d{1,' . $sizes['life'] . '}$/', $life) || (int)$life <= 0) {
        $errors['life'] = "Useful life is a whole number of months above 0, at most {$sizes['life']} digits.";
    }
    // A dropdown: one of the list, or the value it already has.
    $pick = function (string $k, string $list, string $label, bool $required) use (&$errors, $lists, $v, $old) {
        $val = $v($k);
        if ($val === '') {
            if ($required) {
                $errors[$k] = "Please select the {$label}.";
            }
            return '';
        }
        if ($val !== $old($k) && !in_array($val, array_column($lists[$list], 'value'), true)) {
            $errors[$k] = "Please select the {$label} from the list.";
        }
        return $val;
    };
    $group = $pick('group', 'itemGroups', 'group code', false);
    $location = $pick('location', 'locations', 'location', false);
    $assetType = $pick('assetType', 'assetTypes', 'asset type', false);
    $deprType = $pick('deprType', 'deprTypes', 'depreciation type', true);
    $curr = $pick('curr', 'currencies', 'currency', true);
    $grp = [];
    foreach (['grpIt' => 'IT', 'grpComp' => 'company act'] as $k => $what) {
        $grp[$k] = $pick($k, 'deprGroups', "{$what} depreciation group", false);
        if ($grp[$k] !== '' && !isset($errors[$k])) {
            $of = array_column($lists['deprGroups'], 'group', 'value')[$grp[$k]] ?? '';
            if ($of !== $group) {
                $errors[$k] = "Please select a depreciation group of the asset's group code.";
            }
        }
    }
    $dates = [];
    foreach (['instDate' => ['install date', true], 'useDate' => ['use date', true]] + ($asset ? [] : ['grnDate' => ['GRN date', false]]) as $k => [$label, $req]) {
        $d = eppTsDate($v($k));
        if ($d === '' && $req) {
            $errors[$k] = "Please enter the {$label}.";
        } elseif ($d === false) {
            $errors[$k] = "Please enter a valid {$label}.";
        }
        $dates[$k] = $d ?: '';
    }
    $exch = $v('exch');
    if ($exch !== '' && (!preg_match('/^\d{1,7}(\.\d{1,4})?$/', $exch) || (float)$exch <= 0)) {
        $errors['exch'] = "Exchange rate is a number above 0 (up to 4 decimals).";
    }
    $amounts = EPP_ASR_CHARGES + ($asset ? [] : ['original' => 'ORGINAL_VALUE', 'tax' => 'TAX_AMT']);
    $amt = [];
    foreach ($amounts as $k => $col) {
        $a = $v($k) === '' ? '0' : $v($k);
        $neg = $k === 'diffExch' ? '-?' : '';
        if (!preg_match('/^' . $neg . '\d{1,12}(\.\d{1,2})?$/', $a)) {
            $errors[$k] = $k === 'diffExch' ? "Please enter an amount (up to 2 decimals)." : "Please enter an amount of 0 or more (up to 2 decimals).";
        }
        $amt[$k] = $a;
    }

    // A new asset: its code (unique, as the old checkAssetCode), item, supplier and GRN / bill details.
    $new = [];
    if (!$asset) {
        $s = eppAcSizes(['BCS_ASSET_REGISTER'])['BCS_ASSET_REGISTER'] ?? [];
        $len = fn($c, $d) => is_int($s[$c] ?? null) && $s[$c] > 0 ? $s[$c] : $d;
        $code = mb_strtoupper($v('code'));
        if ($code === '') {
            $errors['code'] = "Please enter the asset code.";
        } elseif (mb_strlen($code) > $len('ASSET_CODE', 50)) {
            $errors['code'] = "Asset code can be at most " . $len('ASSET_CODE', 50) . " characters.";
        } elseif (!empty(multiRec("SELECT 1 AS X FROM BCS_ASSET_REGISTER WHERE UPPER(TRIM(ASSET_CODE)) = :p_code AND ROWNUM = 1", [':p_code' => $code]))) {
            $errors['code'] = "Asset code {$code} already exists.";
        }
        $item = $v('item');
        if ($item === '') {
            $errors['item'] = "Please select the item.";
        } elseif (empty(multiRec("SELECT 1 AS X FROM BCS_ITEM WHERE ITEM_CODE = :p_item", [':p_item' => $item]))) {
            $errors['item'] = "Please select the item from the list.";
        }
        $supp = $v('supp');
        if ($supp === '') {
            $errors['supp'] = "Please select the supplier.";
        } elseif (empty(multiRec("SELECT 1 AS X FROM BCS_SUPPLIER WHERE SUPP_CODE = :p_supp", [':p_supp' => $supp]))) {
            $errors['supp'] = "Please select the supplier from the list.";
        }
        foreach (['grn' => ['TRAN_ID_CREATE', 'GRN no', 10], 'billNo' => ['BILL_NO', 'bill no', 15]] as $k => [$col, $label, $d]) {
            $t = mb_strtoupper($v($k));
            if (mb_strlen($t) > $len($col, $d)) {
                $errors[$k] = ucfirst($label) . " can be at most " . $len($col, $d) . " characters.";
            }
            $new[$k] = $t;
        }
        $new += ['code' => $code, 'item' => $item, 'supp' => $supp];
    }
    if ($errors) {
        eppAsrFail(reset($errors), $errors);
    }

    $b = [
        ':p_descr' => $descr === '' ? null : $descr, ':p_remarks' => $remarks === '' ? null : $remarks, ':p_life' => $life,
        ':p_group' => $group === '' ? null : $group, ':p_loc' => $location === '' ? null : $location,
        ':p_type' => $assetType === '' ? null : $assetType, ':p_inst' => $dates['instDate'], ':p_use' => $dates['useDate'],
        ':p_dtype' => $deprType, ':p_curr' => $curr, ':p_exch' => $exch === '' ? null : $exch,
        ':p_git' => $grp['grpIt'] === '' ? null : $grp['grpIt'], ':p_gcomp' => $grp['grpComp'] === '' ? null : $grp['grpComp'],
        ':p_by' => mb_substr(mb_strtoupper($empCode), 0, $sizes['by']),
    ];
    $cols = [
        'DESCR' => ':p_descr', 'REMARKS' => ':p_remarks', 'USEFUL_LIFE' => 'TO_NUMBER(:p_life)', 'GRP_CODE' => ':p_group',
        'ALOC_CODE' => ':p_loc', 'ASSET_TYPE' => ':p_type', 'INST_DATE' => "TO_DATE(:p_inst, 'YYYY-MM-DD')",
        'USE_DATE' => "TO_DATE(:p_use, 'YYYY-MM-DD')", 'DEPR_TYPE' => ':p_dtype', 'CURR_CODE' => ':p_curr',
        'EXCH_RATE' => eppItemNumSql(':p_exch'), 'GRP_CODE_IT' => ':p_git', 'GRP_CODE_COMP' => ':p_gcomp',
    ];
    $total = $asset ? ['NVL(ORGINAL_VALUE, 0)', 'NVL(TAX_AMT, 0)'] : [];
    foreach ($amounts as $k => $col) {
        $b[":p_{$k}"] = $amt[$k];
        $cols[$col] = eppItemNumSql(":p_{$k}");
        $total[] = eppItemNumSql(":p_{$k}");
    }
    $cols['TOTAL_VALUE'] = implode(' + ', $total);

    if ($asset) {
        $b[':p_id'] = $asset['id'];
        eppTaskExec(
            "UPDATE BCS_ASSET_REGISTER
                SET " . implode(', ', array_map(fn($c, $x) => "{$c} = {$x}", array_keys($cols), $cols)) . ",
                    STATUS = 'N', CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND NVL(TRIM(STATUS), 'N') <> 'T'",
            $b
        );
        return $asset['id'];
    }

    // New: residual values start at the total (as Add Asset), at the user's site, in the asset item series.
    $b += [
        ':p_code' => $new['code'], ':p_item' => $new['item'], ':p_supp' => $new['supp'], ':p_site' => $site,
        ':p_ser' => eppAsrItemSer(), ':p_grn' => $new['grn'] === '' ? null : $new['grn'],
        ':p_bill' => $new['billNo'] === '' ? null : $new['billNo'], ':p_rcp' => $dates['grnDate'], ':p_new' => '',
    ];
    $cols += [
        'ASSET_CODE' => ':p_code', 'ITEM_CODE' => ':p_item', 'SUPP_CODE' => ':p_supp', 'SITE_CODE' => ':p_site',
        'ITEM_SER' => ':p_ser', 'TRAN_ID_CREATE' => ':p_grn', 'BILL_NO' => ':p_bill',
        'RCP_DATE' => "TO_DATE(:p_rcp, 'YYYY-MM-DD')",
        'RESIDUAL_VALUE_IT' => $cols['TOTAL_VALUE'], 'RESIDUAL_VALUE_COMP' => $cols['TOTAL_VALUE'],
        'STATUS' => "'N'", 'CHG_ON' => 'SYSDATE', 'CHG_BY' => ':p_by',
    ];
    eppTaskExec(
        "INSERT INTO BCS_ASSET_REGISTER (" . implode(', ', array_keys($cols)) . ")
         VALUES (" . implode(', ', $cols) . ")
         RETURNING TO_CHAR(ID) INTO :p_new",
        $b,
        [':p_new']
    );
    $id = (string)$b[':p_new'];
    if ($id === '') {
        eppAsrFail("The asset was not saved (no ID came back). Please try again.");
    }
    return $id;
}

/** Send For Authorization: 'T' and the asset_register task. Doesn't commit. */
function eppAsrSend(array $asset, string $empCode): void
{
    if ($asset['status'] !== 'N') {
        eppAsrFail($asset['status'] === 'T' ? "This asset was already sent for authorization." : "Please save a change first.", [], 409);
    }
    foreach (['life' => 'useful life', 'instDate' => 'install date', 'useDate' => 'use date', 'deprType' => 'depreciation type', 'curr' => 'currency'] as $k => $what) {
        if ($asset[$k] === '') {
            eppAsrFail("Please fill in the {$what} and save before sending.", [$k => "Please fill in the {$what}."]);
        }
    }
    $desc = $asset['itemText'] . ' (' . $asset['code'] . ')';
    if (eppTaskRaise(EPP_ASR_TASK, $asset['id'], $desc, $empCode, null, $asset['site'] ?: null) === null) {
        eppAsrFail("The \"" . EPP_ASR_TASK . "\" task isn't set up (BCS_TASK_MASTER).");
    }
    $b = [':p_id' => $asset['id']];
    eppTaskExec("UPDATE BCS_ASSET_REGISTER SET STATUS = 'T' WHERE ID = TO_NUMBER(:p_id) AND TRIM(STATUS) = 'N'", $b);
}

/** decideEppTask: only while sent. */
function eppAsrCheckDecide(string $id): void
{
    $a = eppAsrRow($id);
    if (!$a) {
        apiResponse(false, "This asset no longer exists.", null, 404);
    }
    if ($a['status'] !== 'T') {
        apiResponse(false, "This asset isn't waiting for authorization any more.", null, 409);
    }
}

/** decideEppTask after the decision: Authorize 'A', Reject back to 'N'. */
function eppAsrDecided(string $id, string $decision): void
{
    $b = [':p_st' => $decision === 'C' ? 'A' : 'N', ':p_id' => $id];
    eppTaskExec("UPDATE BCS_ASSET_REGISTER SET STATUS = :p_st WHERE ID = TO_NUMBER(:p_id) AND TRIM(STATUS) = 'T'", $b);
}
