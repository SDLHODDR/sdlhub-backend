<?php
/*
 * EPP > Accounts > Asset > Asset Install (old asset_install.php "Asset Installation"): the installation of an asset of
 * the site (BCS_ASSET_INSTALL, one per asset).
 *
 * As the old page: Asset Code (the site's register assets not installed yet), Install Date, Location, Description,
 * Use Date, Original Value, Remarks, Install Charges; Save writes CONFIRMED 'N' (nothing in old EPP confirms it, and
 * the register isn't changed). Item, item group and asset type come from the register (the old save meant to: it read
 * the asset's GRP_CODE); TRAN_DATE = the install date; CURR_CODE / CURR_CODE_INST = the site company's currency
 * (exchange rates 1); TRAN_ID a running number, highest + 1 (the old save set none, so it couldn't have saved).
 * Old bugs not carried over: an install opened from the picker loaded a BCS_ASSET_LOCATION row (by the asset code) and
 * its update used an unset group, so an install couldn't be changed.
 */

require_once __DIR__ . "/acctCommon.php";        // eppAcSizes, eppAcBy, eppAcSite, eppAcFail
require_once __DIR__ . "/tranSetupCommon.php";   // eppTsDate
require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess

const EPP_ASI_PROC = 'asset_install.php';
const EPP_ASI_SCREEN = 'Asset Install';
const EPP_ASI_NUM = "'FM99999999999990.00'";

function eppAsiT($v): string
{
    return trim((string)($v ?? ''));
}

function eppAsiFail(string $message, array $errors = [], int $code = 400): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message, null, $code, $errors);
}

/** {descr, remarks}: sizes of the text inputs (the old page's 40 / 60 when the DB doesn't say). */
function eppAsiSizes(): array
{
    $c = eppAcSizes(['BCS_ASSET_INSTALL'])['BCS_ASSET_INSTALL'] ?? [];
    $len = fn($k, $d) => is_int($c[$k] ?? null) && $c[$k] > 0 ? $c[$k] : $d;
    return ['descr' => $len('DESCR', 40), 'remarks' => $len('REMARKS', 60), 'by' => $len('CHG_BY', 10)];
}

/** Asset locations [{value, label}] (DESCR when SH_DESCR is empty). */
function eppAsiLocations(): array
{
    return array_map(fn($r) => ['value' => eppAsiT($r['V']), 'label' => eppAsiT($r['D'])], multiRec(
        "SELECT TRIM(ALOC_CODE) AS V, TRIM(ALOC_CODE) || ' - ' || NVL(TRIM(DESCR), TRIM(SH_DESCR)) AS D
           FROM BCS_ASSET_LOCATION ORDER BY ALOC_CODE"
    ) ?: []);
}

/** The site's installs (picker, table view): [{id, code, label, descr, location, instDate, install, changed*}]. */
function eppAsiList(string $site): array
{
    $n = EPP_ASI_NUM;
    return array_map(fn($r) => [
        'id' => eppAsiT($r['ID']), 'code' => eppAsiT($r['ASSET_CODE']),
        'label' => eppAsiT($r['ASSET_CODE']) . (eppAsiT($r['ITEM_DESC']) !== '' ? ' - ' . eppAsiT($r['ITEM_DESC']) : ''),
        'descr' => eppAsiT($r['DESCR']), 'location' => eppAsiT($r['ALOC_CODE']), 'instDate' => eppAsiT($r['INST_TXT']),
        'install' => eppAsiT($r['CHGS']),
        'changedOn' => eppAsiT($r['CHG_TXT']), 'changedBy' => eppAsiT($r['BY_NAME']), 'changedKey' => eppAsiT($r['CHG_KEY']),
    ], multiRec(
        "SELECT TO_CHAR(I.ID) AS ID, I.ASSET_CODE, UTILITY_PROC.GET_ITEM_DESC(NVL(I.ITEM_CODE, A.ITEM_CODE)) AS ITEM_DESC,
                I.DESCR, TRIM(I.ALOC_CODE) AS ALOC_CODE, TO_CHAR(I.INST_DATE, 'DD-Mon-YYYY') AS INST_TXT,
                TO_CHAR(I.INSTALL_CHGS, {$n}) AS CHGS, TO_CHAR(I.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT,
                TO_CHAR(I.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY, NVL(GET_EMP_NAME(I.CHG_BY), I.CHG_BY) AS BY_NAME
           FROM BCS_ASSET_INSTALL I
           LEFT JOIN BCS_ASSET_REGISTER A ON A.ASSET_CODE = I.ASSET_CODE
          WHERE I.SITE_CODE = :p_site
          ORDER BY I.ASSET_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/**
 * The site's register assets that can be installed: not installed yet, plus $keep (the open install's asset).
 * [{value, label, descr, original, location, instDate, useDate}] (the form fills its empty fields from them).
 */
function eppAsiAssets(string $site, string $keep = ''): array
{
    $n = EPP_ASI_NUM;
    return array_map(fn($r) => [
        'value' => eppAsiT($r['ASSET_CODE']),
        'label' => eppAsiT($r['ASSET_CODE']) . (eppAsiT($r['ITEM_DESC']) !== '' ? ' - ' . eppAsiT($r['ITEM_DESC']) : ''),
        'descr' => eppAsiT($r['DESCR']), 'original' => eppAsiT($r['OV']), 'location' => eppAsiT($r['ALOC_CODE']),
        'instDate' => eppAsiT($r['INST_DATE']), 'useDate' => eppAsiT($r['USE_DATE']),
    ], multiRec(
        "SELECT A.ASSET_CODE, UTILITY_PROC.GET_ITEM_DESC(A.ITEM_CODE) AS ITEM_DESC, A.DESCR, TO_CHAR(A.ORGINAL_VALUE, {$n}) AS OV,
                TRIM(A.ALOC_CODE) AS ALOC_CODE, TO_CHAR(A.INST_DATE, 'YYYY-MM-DD') AS INST_DATE,
                TO_CHAR(A.USE_DATE, 'YYYY-MM-DD') AS USE_DATE
           FROM BCS_ASSET_REGISTER A
          WHERE A.SITE_CODE = :p_site
            AND (A.ASSET_CODE = :p_keep OR NOT EXISTS (SELECT 1 FROM BCS_ASSET_INSTALL I WHERE I.ASSET_CODE = A.ASSET_CODE))
          ORDER BY A.ASSET_CODE",
        [':p_site' => $site, ':p_keep' => $keep]
    ) ?: []);
}

/** One install, as the form shows it, or null. */
function eppAsiRow(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $n = EPP_ASI_NUM;
    $r = multiRec(
        "SELECT TO_CHAR(I.ID) AS ID, I.ASSET_CODE, TO_CHAR(I.INST_DATE, 'YYYY-MM-DD') AS INST_DATE,
                TO_CHAR(I.USE_DATE, 'YYYY-MM-DD') AS USE_DATE, TRIM(I.ALOC_CODE) AS ALOC_CODE, I.DESCR, I.REMARKS,
                TO_CHAR(I.ORIGINAL_VALUE, {$n}) AS OV, TO_CHAR(I.INSTALL_CHGS, {$n}) AS CHGS, I.SITE_CODE,
                TRIM(I.CONFIRMED) AS CONFIRMED
           FROM BCS_ASSET_INSTALL I
          WHERE I.ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    );
    if (empty($r)) {
        return null;
    }
    $t = fn($c) => eppAsiT($r[0][$c] ?? '');
    return [
        'id' => $t('ID'), 'code' => $t('ASSET_CODE'), 'instDate' => $t('INST_DATE'), 'useDate' => $t('USE_DATE'),
        'location' => $t('ALOC_CODE'), 'descr' => $t('DESCR'), 'remarks' => $t('REMARKS'), 'original' => $t('OV'),
        'install' => $t('CHGS'), 'site' => $t('SITE_CODE'), 'confirmed' => $t('CONFIRMED'),
    ];
}

/** The page's data. $install: the open one (or null, a new one). */
function eppAsiLoad(string $site, ?array $install, bool $canEdit): array
{
    return [
        'list'      => eppAsiList($site),
        'install'   => $install,
        'assets'    => eppAsiAssets($site, $install['code'] ?? ''),
        'locations' => eppAsiLocations(),
        'sizes'     => eppAsiSizes(),
        'canEdit'   => $canEdit,
    ];
}

/**
 * Saves a new install ($install null) or the open one; returns its ID. The caller holds the table lock (one install
 * per asset) and commits. Field errors: code, instDate, location, descr, useDate, original, install, remarks.
 */
function eppAsiSave(?array $install, array $in, string $site, string $curr, string $empCode): string
{
    $sizes = eppAsiSizes();
    $v = fn($k) => eppAsiT($in[$k] ?? '');
    $errors = [];

    $code = $v('code');
    $asset = null;
    if ($code === '') {
        $errors['code'] = "Please select the asset.";
    } else {
        $asset = multiRec(
            "SELECT ITEM_CODE, TO_CHAR(GRP_CODE) AS GRP_CODE, TRIM(ASSET_TYPE) AS ASSET_TYPE,
                    TO_CHAR(ORGINAL_VALUE, " . EPP_ASI_NUM . ") AS OV
               FROM BCS_ASSET_REGISTER WHERE ASSET_CODE = :p_code AND SITE_CODE = :p_site",
            [':p_code' => $code, ':p_site' => $site]
        )[0] ?? null;
        if (!$asset) {
            $errors['code'] = "This asset isn't in your site's asset register.";
        } elseif (eppAsiT($asset['GRP_CODE']) === '') {
            // GRP_CODE is NOT NULL here and comes from the register.
            $errors['code'] = "This asset has no Group Code. Please set it in Asset Register first.";
        } elseif (multiRec(
            "SELECT 1 AS X FROM BCS_ASSET_INSTALL WHERE ASSET_CODE = :p_code AND ID <> NVL(TO_NUMBER(:p_id), -1) AND ROWNUM = 1",
            [':p_code' => $code, ':p_id' => $install['id'] ?? '']
        )) {
            $errors['code'] = "This asset is already installed.";
        }
    }

    $dates = [];
    foreach (['instDate' => 'install date', 'useDate' => 'use date'] as $k => $what) {
        $d = eppTsDate($v($k));
        if ($d === false) {
            $errors[$k] = "Please enter a valid {$what}.";
        } elseif ($d === '' && $k === 'instDate') {
            $errors[$k] = "Please enter the install date.";
        }
        $dates[$k] = $d === false ? '' : $d;
    }

    $loc = $v('location');
    if ($loc === '') {
        $errors['location'] = "Please select the location.";
    } elseif (!multiRec("SELECT 1 AS X FROM BCS_ASSET_LOCATION WHERE TRIM(ALOC_CODE) = :p_loc AND ROWNUM = 1", [':p_loc' => $loc])) {
        $errors['location'] = "Please select a location from the list.";
    }

    foreach (['descr' => 'description', 'remarks' => 'remarks'] as $k => $what) {
        if (mb_strlen($v($k)) > $sizes[$k]) {
            $errors[$k] = "The {$what} can be at most {$sizes[$k]} characters.";
        }
    }
    foreach (['original' => 'original value', 'install' => 'install charges'] as $k => $what) {
        $a = $v($k);
        if ($a === '' && $k === 'install') {
            $errors[$k] = "Please enter the install charges (0 when none).";
        } elseif ($a !== '' && !preg_match('/^\d{1,12}(\.\d{1,2})?$/', $a)) {
            $errors[$k] = "Please enter the {$what} as an amount of 0 or more (2 decimals).";
        }
    }
    if ($errors) {
        eppAsiFail(reset($errors), $errors);
    }

    $b = [
        ':p_code' => $code, ':p_item' => $asset['ITEM_CODE'], ':p_grp' => $asset['GRP_CODE'], ':p_type' => eppAsiT($asset['ASSET_TYPE']) ?: 'L',
        ':p_site' => $site, ':p_inst' => $dates['instDate'], ':p_use' => $dates['useDate'], ':p_loc' => $loc,
        // ORIGINAL_VALUE / ASSET_TYPE are NOT NULL: the register's when not given (asset type L as Add Asset).
        ':p_descr' => $v('descr'), ':p_remarks' => $v('remarks'),
        ':p_original' => $v('original') !== '' ? $v('original') : (eppAsiT($asset['OV']) ?: '0'),
        ':p_install' => $v('install'), ':p_curr' => $curr, ':p_by' => eppAcBy($empCode, $sizes['by']),
    ];
    $set = [
        'ASSET_CODE' => ':p_code', 'ITEM_CODE' => ':p_item', 'GRP_CODE' => ':p_grp', 'ASSET_TYPE' => ':p_type',
        'SITE_CODE' => ':p_site', 'TRAN_DATE' => "TO_DATE(:p_inst, 'YYYY-MM-DD')", 'INST_DATE' => "TO_DATE(:p_inst, 'YYYY-MM-DD')",
        'USE_DATE' => "TO_DATE(:p_use, 'YYYY-MM-DD')", 'ALOC_CODE' => ':p_loc', 'DESCR' => ':p_descr', 'REMARKS' => ':p_remarks',
        'ORIGINAL_VALUE' => 'TO_NUMBER(:p_original)', 'INSTALL_CHGS' => 'TO_NUMBER(:p_install)', 'CURR_CODE' => ':p_curr',
        // The site company's currency, so both exchange rates are 1 (NOT NULL; the old form had none).
        'CURR_CODE_INST' => ':p_curr', 'EXCH_RATE' => '1', 'EXCH_RATE_INST' => '1',
        'CONFIRMED' => "'N'", 'CHG_ON' => 'SYSDATE', 'CHG_BY' => ':p_by',
    ];
    if ($install) {
        $b[':p_id'] = $install['id'];
        eppTaskExec(
            "UPDATE BCS_ASSET_INSTALL
                SET " . implode(', ', array_map(fn($c, $x) => "{$c} = {$x}", array_keys($set), $set)) . "
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
        return $install['id'];
    }
    // The number: a running number, the highest + 1 (chosen with the user, 2026-12-24: the BCS_TRAN_REF code FAINST is
    // 6 characters, too long for a BCS_TRAN_SEQ series). The caller holds the table lock, so two saves can't share one.
    $tranId = eppAsiT(multiRec(
        "SELECT TO_CHAR(NVL(MAX(CASE WHEN REGEXP_LIKE(TRIM(TRAN_ID), '^[0-9]+$') THEN TO_NUMBER(TRIM(TRAN_ID)) END), 0) + 1) AS T
           FROM BCS_ASSET_INSTALL"
    )[0]['T'] ?? '');
    if ($tranId === '') {
        eppAsiFail("The install number couldn't be made. Please try again.", [], 500);
    }
    $b[':p_tran'] = $tranId;
    $set = ['TRAN_ID' => ':p_tran'] + $set;
    $b[':p_new'] = '';
    eppTaskExec(
        "INSERT INTO BCS_ASSET_INSTALL (" . implode(', ', array_keys($set)) . ")
         VALUES (" . implode(', ', $set) . ")
         RETURNING TO_CHAR(ID) INTO :p_new",
        $b,
        [':p_new']
    );
    $id = (string)$b[':p_new'];
    if ($id === '') {
        eppAsiFail("The install was not saved (no ID came back). Please contact IT.", [], 500);
    }
    return $id;
}
