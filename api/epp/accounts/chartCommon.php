<?php
/*
 * EPP > Accounts > Masters > Chart of Account (old accounts.php / accounts_sv.php).
 *   Group      BCS_ACCTGRP   GROUP_CODE (2 digits), DESCR, ACCT_CAT, FORMAT_CODE, DETAILS, PRINT_LEVEL, SCHEDULE_NO
 *   Sub Group  BCS_ACCTSGRP  SGROUP_CODE (4 digits), DESCR, GROUP_CODE, FORMAT_CODE
 *   Account    BCS_ACCOUNTS  ACCT_CODE, DESCR, ACCT_TYPE, SGROUP_CODE, ACTIVE, TYP_BAL, SUNDRY_TYPE, CURR_CODE
 *              with its cost centres (BCS_ACCT_CCTR), analysis codes (BCS_ACCT_ANALYSIS) and
 *              extra fields (BCS_ACCOUNTS_UDF); the IDs of those three come from their triggers.
 * Codes are typed for a new record (digits, unique) and fixed afterwards.
 * Access: users whose EPP profiles have the screen.
 */

require_once __DIR__ . "/acctCommon.php";

const EPP_COA_PROC = 'accounts.php';
const EPP_COA_SCREEN = 'Chart of Account';
const EPP_COA_TABLES = ['BCS_ACCTGRP', 'BCS_ACCTSGRP', 'BCS_ACCOUNTS', 'BCS_ACCOUNTS_UDF'];
// The old form allowed 40 characters for an account's description (reports print it so).
const EPP_COA_ACCT_DESCR_MAX = 40;

const EPP_COA_CATS = [['value' => 'L', 'label' => 'Liability'], ['value' => 'A', 'label' => 'Asset'], ['value' => 'I', 'label' => 'Income'], ['value' => 'E', 'label' => 'Expenditure']];
const EPP_COA_ACCT_TYPES = [['value' => 'P', 'label' => 'Payable'], ['value' => 'R', 'label' => 'Receive'], ['value' => 'B', 'label' => 'Bank'], ['value' => 'O', 'label' => 'Other']];
const EPP_COA_BAL_TYPES = [['value' => 'C', 'label' => 'Credit'], ['value' => 'D', 'label' => 'Debit']];
const EPP_COA_UDF_TYPES = [['value' => 'C', 'label' => 'Character'], ['value' => 'N', 'label' => 'Number'], ['value' => 'D', 'label' => 'Date']];

eppItemAccess($empCode, EPP_COA_PROC, EPP_COA_SCREEN);

function eppCoaSizes(): array
{
    static $sizes = null;
    return $sizes ??= eppAcSizes(EPP_COA_TABLES);
}

/** Groups: [{ code, descr, cat, format, details, printLevel, scheduleNo, status }]. */
function eppCoaGroups(): array
{
    return array_map(fn($r) => [
        'code'       => trim((string)$r['GROUP_CODE']),
        'descr'      => trim((string)$r['DESCR']),
        'cat'        => trim((string)$r['ACCT_CAT']),
        'format'     => trim((string)($r['FORMAT_CODE'] ?? '')),
        'details'    => (string)($r['DETAILS'] ?? ''),
        'printLevel' => (string)($r['PRINT_LEVEL'] ?? ''),
        'scheduleNo' => (string)($r['SCHEDULE_NO'] ?? ''),
        'status'     => trim((string)($r['STATUS'] ?? '')),
    ], multiRec("SELECT GROUP_CODE, DESCR, ACCT_CAT, FORMAT_CODE, DETAILS, PRINT_LEVEL, SCHEDULE_NO, STATUS FROM BCS_ACCTGRP ORDER BY GROUP_CODE") ?: []);
}

/** Sub-groups: [{ code, descr, group, format, status }]. */
function eppCoaSubGroups(): array
{
    return array_map(fn($r) => [
        'code'   => trim((string)$r['SGROUP_CODE']),
        'descr'  => trim((string)$r['DESCR']),
        'group'  => trim((string)$r['GROUP_CODE']),
        'format' => trim((string)($r['FORMAT_CODE'] ?? '')),
        'status' => trim((string)($r['STATUS'] ?? '')),
    ], multiRec("SELECT SGROUP_CODE, DESCR, GROUP_CODE, FORMAT_CODE, STATUS FROM BCS_ACCTSGRP ORDER BY SGROUP_CODE") ?: []);
}

/** Accounts (list): [{ code, descr, type, subGroup, active }]. */
function eppCoaAccounts(): array
{
    return array_map(fn($r) => [
        'code'     => trim((string)$r['ACCT_CODE']),
        'descr'    => trim((string)$r['DESCR']),
        'type'     => trim((string)$r['ACCT_TYPE']),
        'subGroup' => trim((string)$r['SGROUP_CODE']),
        'active'   => trim((string)$r['ACTIVE']),
    ], multiRec("SELECT ACCT_CODE, DESCR, ACCT_TYPE, SGROUP_CODE, ACTIVE FROM BCS_ACCOUNTS ORDER BY ACCT_CODE") ?: []);
}

/** Extra fields of an account: [{ id, seq, label, type, length, required }]. */
function eppCoaUdfs(string $acct): array
{
    return array_map(fn($r) => [
        'id'       => (string)$r['ID'],
        'seq'      => (string)$r['UDF_SEQ'],
        'label'    => (string)$r['UDF_LBL'],
        'type'     => trim((string)$r['UDF_TYPE']),
        'length'   => (string)$r['UDF_LNTH'],
        'required' => trim((string)$r['UDF_REQ']),
    ], multiRec(
        "SELECT ID, UDF_SEQ, UDF_LBL, UDF_TYPE, UDF_LNTH, UDF_REQ FROM BCS_ACCOUNTS_UDF WHERE ACCT_CODE = :p_acct ORDER BY UDF_SEQ, ID",
        [':p_acct' => $acct]
    ) ?: []);
}

/** One account with its cost centres, analysis codes and extra fields; null when not found. */
function eppCoaAccount(string $acct): ?array
{
    $row = multiRec(
        "SELECT ACCT_CODE, DESCR, ACCT_TYPE, SGROUP_CODE, ACTIVE, TYP_BAL, SUNDRY_TYPE, CURR_CODE, STATUS FROM BCS_ACCOUNTS WHERE ACCT_CODE = :p_acct",
        [':p_acct' => $acct]
    )[0] ?? null;
    if (!$row) {
        return null;
    }
    $codes = fn($sql) => array_map(fn($r) => trim((string)$r['C']), multiRec($sql, [':p_acct' => $acct]) ?: []);
    return [
        'code'     => trim((string)$row['ACCT_CODE']),
        'currency' => trim((string)($row['CURR_CODE'] ?? '')),
        'values'   => [
            'ACCT_CODE'   => trim((string)$row['ACCT_CODE']),
            'DESCR'       => trim((string)$row['DESCR']),
            'ACCT_TYPE'   => trim((string)$row['ACCT_TYPE']),
            'SGROUP_CODE' => trim((string)$row['SGROUP_CODE']),
            'ACTIVE'      => trim((string)$row['ACTIVE']),
            'TYP_BAL'     => trim((string)($row['TYP_BAL'] ?? '')),
            'SUNDRY_TYPE' => trim((string)($row['SUNDRY_TYPE'] ?? '')),
        ],
        'cctrs'    => $codes("SELECT DISTINCT TRIM(CCTR_CODE) AS C FROM BCS_ACCT_CCTR WHERE ACCT_CODE = :p_acct ORDER BY 1"),
        'analysis' => $codes("SELECT DISTINCT TRIM(ANAL_CODE) AS C FROM BCS_ACCT_ANALYSIS WHERE ACCT_CODE = :p_acct ORDER BY 1"),
        'udfs'     => eppCoaUdfs($acct),
    ];
}

/** Lists for the pickers: { cats, formats, acctTypes, balTypes, sundryTypes, cctrs, analysis, udfTypes }. */
function eppCoaOptions(): array
{
    return [
        'cats'        => EPP_COA_CATS,
        'acctTypes'   => EPP_COA_ACCT_TYPES,
        'balTypes'    => EPP_COA_BAL_TYPES,
        'udfTypes'    => EPP_COA_UDF_TYPES,
        'yesNo'       => EPP_ITEM_YES_NO,
        'statuses'    => EPP_ITEM_STATUSES,
        'formats'     => eppItemOpts(multiRec("SELECT DISTINCT FORMAT_CODE AS V, FORMAT_DESC AS D FROM BCS_FORMAT_CODE ORDER BY 1")),
        'sundryTypes' => array_map(fn($r) => ['value' => trim((string)$r['V']), 'label' => trim((string)$r['D'])],
            multiRec("SELECT SUNDRY_TYPE AS V, DESCR AS D FROM BCS_SUNDRY_TYPE WHERE STATUS = 'A' ORDER BY DESCR") ?: []),
        'cctrs'       => eppItemOpts(multiRec("SELECT CCTR_CODE AS V, DESCR AS D FROM BCS_COSTCTR WHERE STATUS = 'A' ORDER BY CCTR_CODE")),
        'analysis'    => eppItemOpts(multiRec("SELECT ANAL_CODE AS V, DESCR AS D FROM BCS_ANALYSIS WHERE STATUS = 'A' ORDER BY ANAL_CODE")),
    ];
}

/** True when $value is one of the options' values. */
function eppCoaIn(string $value, array $options): bool
{
    foreach ($options as $o) {
        if ((string)$o['value'] === $value) {
            return true;
        }
    }
    return false;
}

/** Error for a typed code (digits, at most $max), or ''. */
function eppCoaCodeError(string $code, int $max, string $label): string
{
    if ($code === '') {
        return "Please enter the {$label}.";
    }
    if (!preg_match('/^\d+$/', $code)) {
        return ucfirst($label) . " can have digits only.";
    }
    if (strlen($code) > $max) {
        return ucfirst($label) . " can be at most {$max} digits.";
    }
    return '';
}

/** Error for a required description of at most $max characters, or ''. */
function eppCoaDescrError(string $descr, int $max): string
{
    if ($descr === '') {
        return "Please enter the description.";
    }
    return mb_strlen($descr) > $max ? "Description can be at most {$max} characters." : '';
}
