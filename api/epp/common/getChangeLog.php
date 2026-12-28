<?php
/*
 * The change log of a master page (the old pages' "Last Update", now on every master).
 * Request:  GET ?screen=<page>&code=<open record, '' = every record>&tab=<table, Masters / Master Code only>
 * Response: { tabs: [{ table, description, limited,
 *             rows: [{ on, by, rowKey, column, oldValue, newValue, operation }] }] }
 *
 * The changes are BCS_TRAN_AUDIT_LOG, written by the triggers of System > Masters > Audit Log, so
 * only tables (and columns) set up there have any. One tab per audited table: the page's own tables
 * first, then the others of the main table's audit group; latest first, at most 500 per table.
 * No audited table: tabs is empty.
 *
 * With a code: the changes whose row key (COLUMN_VALUE_PK, "COL='X' and ...") holds exactly that
 * value (fixed-width codes may be padded). Rows of child tables keyed only by an ID can't be
 * matched to a record; they show without a code.
 *
 * Access: as the page - its menu entry, or (vendor masters, site items, tax) its authorization task.
 */

require_once __DIR__ . "/eppHead.php";
require_once __DIR__ . "/eppTaskFlow.php";

const EPP_CHG_MAX = 500;
const EPP_CHG_OPS = ['I' => 'Insert', 'U' => 'Update', 'D' => 'Delete'];

/** Page => [menu pages that give access, tables (the main one first), task group that may view]. */
const EPP_CHG_SCREENS = [
    // System > Masters, FinEnt Master
    'edit_state'            => [['edit_state'], ['BCS_STATE']],
    'edit_station'          => [['edit_station'], ['BCS_STATION']],
    'edit_country'          => [['edit_country'], ['BCS_COUNTRY']],
    'edit_currency'         => [['edit_currency'], ['BCS_CURRENCY']],
    'edit_tran_ref'         => [['edit_tran_ref'], ['BCS_TRAN_REF']],
    'edit_distorder_type'   => [['edit_distorder_type'], ['BCS_DISTORDER_TYPE']],
    'edit_sys_params'       => [['edit_sys_params'], ['BCS_SYS_PARAMS']],
    'edit_rept_scheduler'   => [['edit_rept_scheduler'], ['BCS_REPT_SCHEDULER']],
    'edit_target_capturing' => [['edit_target_capturing'], ['BCS_R4_TGT']],
    'acct_period'           => [['acct_period', 'edit_acct_period'], ['BCS_ACCT_PERIOD', 'BCS_PERIOD']],
    'finent'                => [['finent', 'edit_finent'], ['BCS_FINENT']],
    'site'                  => [['site', 'edit_site'], ['BCS_SITE']],
    'edit_site_regno'       => [['edit_site_regno', 'site', 'edit_site'], ['BCS_SITE_REGNO']],
    // Vendor Master
    'customer'     => [['customer'], ['BCS_CUSTOMER', 'BCS_CUSTOMER_ADDR', 'BCS_SITE_CUSTOMER', 'BCS_SUNDRY_EMAIL', 'BCS_SO_PO_SO'], 'customer'],
    'supplier'     => [['supplier'], ['BCS_SUPPLIER', 'BCS_SITE_SUPPLIER', 'BCS_SUPP_SITE_ITEM'], 'supplier'],
    'transporter'  => [['transporter'], ['BCS_TRANSPORTER', 'BCS_SITE_TRANSPORTER'], 'transporter'],
    'bank'         => [['bank'], ['BCS_BANK', 'BCS_BANK_SITES'], 'bank'],
    'sales_person' => [['sales_person'], ['BCS_SALES_PERS', 'BCS_SITE_SALES_PERS'], 'salesperson'],
    // Terms, Tax
    'purchase_terms'   => [['purchase_terms'], ['BCS_PURCHASE_TERMS'], 'purc_terms'],
    'delivery_terms'   => [['delivery_terms'], ['BCS_DELIVERY_TERMS']],
    'credit_terms'     => [['credit_terms'], ['BCS_CREDIT_TERMS']],
    'site_declaration' => [['site_declaration'], ['BCS_SITE_DECLARATION']],
    'interest_terms'   => [['interest_terms'], ['BCS_INTEREST_TERM']],
    'tax_authority'    => [['tax_authority'], ['BCS_TAX_AUTHORITY']],
    'tax_environments' => [
        ['tax_environments', 'tax_codes'],
        ['BCS_TAX_ENVIRONMENTS', 'BCS_TAX_ENV_SEQ', 'BCS_TAX_ENV_STATE', 'BCS_TAX_CODES', 'BCS_TAX_BASE', 'BCS_TAX_BASED_SEQ', 'BCS_TAX_SET', 'BCS_TAX_SET_RATE'],
        'tax_environments',
    ],
    // Inventory masters
    'item'        => [['item'], ['BCS_ITEM', 'BCS_ITEM_DIVISIONS']],
    'site_item'   => [['site_item'], ['BCS_SITE_ITEMS', 'BCS_SITE_ITEM_SPECS'], 'site_items'],
    'item_type'   => [['item_type'], ['BCS_ITEM_TYPE']],
    'item_series' => [['item_series'], ['BCS_ITEMSER', 'BCS_SITE_ITEMSER']],
    'uom'         => [['uom'], ['BCS_UOM']],
    'packing'     => [['packing'], ['BCS_PACKING']],
    'stock_transfer_ctrl' => [['stock_transfer_ctrl'], ['BCS_STOCK_TRANSFER_CTRL']],
    // Accounts masters
    'accounts'    => [['accounts'], ['BCS_ACCOUNTS', 'BCS_ACCTGRP', 'BCS_ACCTSGRP', 'BCS_ACCT_CCTR', 'BCS_ACCT_ANALYSIS']],
    // Production masters
    'bom'         => [['bom', 'edit_bom'], ['BCS_BOM', 'BCS_BOMDET', 'BCS_BOM_ALT', 'BCS_BOM_BY', 'BCS_BOM_TIMESPAN', 'BCS_BOM_INTRM_TEST', 'BCS_BOM_PROCESS_MAP'], 'bom'],
    'bom_std'     => [['bom_std', 'edit_bom_std'], ['BCS_BOM_STD', 'BCS_BOMDET_STD', 'BCS_BOM_ALT_STD', 'BCS_BOM_BY_STD', 'BCS_BOM_TIMESPAN_STD', 'BCS_BOM_INTRM_TEST_STD']],
    'edit_location' => [['edit_location'], ['BCS_LOCATION']],
    'bmr_machine' => [['bmr_machine_edit'], ['BCS_BMR_MACHINES']],
    'intrm_test_mst' => [['edit_intrm_test_mst'], ['BCS_INTRM_TEST', 'BCS_INTRM_TEST_DET'], 'intrm_test_mst'],
    'quality_specs' => [['quality_specs', 'edit_quality_specs'], ['BCS_QUALITY_SPECS', 'BCS_QC_SPECS_TECH'], 'quality_spec'],
    'qc_table' => [['qc_table', 'edit_qc_table'], ['BCS_QC_TABLES', 'BCS_QC_TABLE_DETAILS'], 'qc_table'],
    'qc_specification' => [['qc_specification'], ['BCS_QC_SPECIFICATION']],
    'qc_spec_item' => [['qc_spec_item'], ['BCS_QC_SPEC_ITEM_DETAILS', 'BCS_QC_SPEC_ITEM']],
    'edit_s4_data' => [['edit_s4_data'], ['BCS_S4_DATA']],
    'scheme_master' => [['scheme_master'], ['BCS_SCHEME_MASTER', 'BCS_SCHEME_DETAILS', 'BCS_SCHEME_SITES'], 'scheme'],
    'pricelist' => [['pricelist'], ['BCS_PRICELIST', 'BCS_PRICELIST_DET']],
    'price_cat' => [['price_cat'], ['BCS_PRICE_CATEGORY']],
    'asset_location' => [['asset_location'], ['BCS_ASSET_LOCATION']],
    'depr_item_groups' => [['depr_item_groups'], ['BCS_DEPR_ITEM_GROUPS', 'BCS_DEPR_ITEMGRP_RATES']],
    'asset_register' => [['asset_register'], ['BCS_ASSET_REGISTER'], 'asset_register'],
    'asset_install'  => [['asset_install'], ['BCS_ASSET_INSTALL']],
    'asset_sales'    => [['asset_sales'], ['BCS_ASSET_SALES']],
    'receipt'        => [['receipt'], ['BCS_RECEIPT', 'BCS_RECEIPT_DETAILS'], 'receipt'],
    'misc_receipt'   => [['misc_receipt'], ['BCS_MISC_RECEIPT', 'BCS_MISC_RCPDET'], 'misc_receipt'],
    'misc_receipt_other' => [['misc_receipt_other'], ['BCS_MISC_RECEIPT', 'BCS_MISC_RCPDET'], 'other_receipt'],
    'receipt_dishnr' => [['receipt_dishnr'], ['BCS_RECEIPT_DISHNR', 'BCS_RECEIPT_DISHNR_DET'], 'recp_dishnr'],
    'misc_cr_customer' => [['misc_cr_customer'], ['BCS_MISC_DRCR_RCP', 'BCS_MISC_DRCR_RCPDET', 'BCS_MISC_DRCR_RCPADJ'], 'misc_cr_note_rcp'],
    'misc_dr_customer' => [['misc_dr_customer'], ['BCS_MISC_DRCR_RCP', 'BCS_MISC_DRCR_RCPDET'], 'misc_dr_note_rcp'],
    'drcr_notercp'     => [['drcr_notercp'], ['BCS_DRCR_RCP'], 'so_cr_note'],
    'pricetrade' => [['price_trade'], ['BCS_PACKING']],
    'price_pack' => [['price_pack'], ['BCS_PRICE_PROD', 'BCS_PRICE_PACK']],
    'price_cmp_prod_map' => [['price_cmp_prod_map'], ['BCS_PRICE_COMP_PACK']],
    'budget_groups' => [['budget_groups'], ['BCS_BUDGETS', 'BCS_BUDGET_GROUPS', 'BCS_BUDGET_ACCT_DET', 'BCS_BUDGET_ACCT']],
    'instrument' => [['instrument'], ['BCS_QC_INSTRU', 'BCS_QC_INST_TSTPMTR', 'BCS_QC_INST_PRVMNT']],
    'bmr_proc_map' => [['bmr_machine_process_edit'], ['BCS_BMR_PROC_MACH_MAP']],
    'bmr_template' => [['bmr_template_edit'], ['BCS_BMR_TEMPLATE']],
    'npd'         => [['npd'], ['BCS_NPD_SETUP', 'BCS_NPD_STAGES', 'BCS_NPD_ACTVT', 'BCS_NPD_ACTVT_TRAN', 'BCS_NPD_ACTVT_TRAN_DOC', 'BCS_NPD_ACTVT_TRAN_CMNT']],
    // Employee, users
    'employee'    => [['employee'], ['BCS_EMPLOYEE'], 'employee'],
    'users'       => [['users'], ['BCS_USERS', 'BCS_USER_RIGHTS', 'BCS_USER_SITE', 'BCS_USER_FY_ACCESS', 'BCS_USER_ATTD_ACCESS', 'BCS_USER_DEPT_ACCESS', 'BCS_USER_PAYROLL_ACCESS']],
    'user_rights' => [['user_rights'], ['BCS_PROFILES', 'BCS_PROFILE_MENU', 'BCS_PROFILE_TASK', 'BCS_PROFILE_DASH', 'BCS_PROFILE_MASTERS', 'BCS_PROFILE_MASTER_CODES', 'BCS_USER_RIGHTS']],
    // Admin > Masters
    'allow_dedctn'    => [['allow_dedctn'], ['BCS_ALLW_DEDN']],
    'ad_slabs'        => [['ad_slabs'], ['BCS_AD_SLABS']],
    'cadre_allw_dedn' => [['cadre_allw_dedn'], ['BCS_CADRE_ALLW_DEDN']],
    'grade'           => [['grade'], ['BCS_GRADE']],
    'leaves'          => [['leaves'], ['BCS_FINENT_LEAVES']],
    'loan_schemes'    => [['loan_schemes'], ['BCS_LOAN_SCHEME']],
    'holiday_cal'     => [['holiday_cal'], ['BCS_HOLIDAYS']],
    'holiday'         => [['holiday'], ['BCS_HOLIDAYS_INSTR']],
    'it_return_setup' => [['it_return_setup'], ['BCS_ITAX_SETUP']],
    'emp_shift_rota'  => [['emp_shift_rota'], ['BCS_EMPLOYEE_SHIFTS']],
];
/** Pages that edit many tables: the open one comes in `tab`, checked against the user's own tables. */
const EPP_CHG_TAB_SCREENS = ['master' => 'master', 'master_code' => 'code'];

/** The user has one of the menu pages, or may authorize the task group; 403 otherwise. */
function eppChgAccess(string $empCode, array $procs, ?string $taskGroup): void
{
    $binds = [':p_emp_code' => $empCode];
    $likes = [];
    foreach ($procs as $i => $proc) {
        $binds[":p_proc{$i}"] = "{$proc}.php%";
        $likes[] = "LOWER(TRIM(F.PROC)) LIKE :p_proc{$i}";
    }
    $menu = multiRec(
        "SELECT 1 AS OK
           FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
            AND (" . implode(' OR ', $likes) . ") AND ROWNUM = 1",
        $binds
    );
    if (!empty($menu)) {
        return;
    }
    $master = $taskGroup !== null ? eppTaskMaster($taskGroup) : null;
    if (!$master || !eppTaskHasProfile((string)$master['ID'], $empCode)) {
        apiResponse(false, "You don't have access to this page.", null, 403);
    }
}

/** The audited tables to show, [{TABLE_NAME, TABLE_DESC}]: $tables in their order, then the rest of the first one's group. */
function eppChgTables(array $tables): array
{
    $binds = [];
    $order = '';
    foreach ($tables as $i => $t) {
        $binds[":p_t{$i}"] = $t;
        $order .= " WHEN TABLE_NAME = :p_t{$i} THEN {$i}";
    }
    return multiRec(
        "SELECT TABLE_NAME, MAX(TABLE_DESC) AS TABLE_DESC
           FROM BCS_TRAN_AUDIT_SETUP
          WHERE TABLE_NAME IN (" . implode(', ', array_keys($binds)) . ")
             OR TABLE_GROUP_NAME IN (SELECT S.TABLE_GROUP_NAME FROM BCS_TRAN_AUDIT_SETUP S WHERE S.TABLE_NAME = :p_t0)
          GROUP BY TABLE_NAME
          ORDER BY MIN(CASE{$order} ELSE 99 END), TABLE_NAME",
        $binds
    ) ?: [];
}

try {
    $screen = strtolower(trim((string)($_GET['screen'] ?? '')));
    $code = trim((string)($_GET['code'] ?? ''));
    if (mb_strlen($code) > 60) {
        apiResponse(false, "Please choose a record.", null, 400);
    }

    if (isset(EPP_CHG_TAB_SCREENS[$screen])) {
        require_once __DIR__ . "/../masters/eppMasterCommon.php";
        $tables = [eppMasterTable(EPP_CHG_TAB_SCREENS[$screen], $empCode, $_GET['tab'] ?? '')['tab']];
    } elseif (isset(EPP_CHG_SCREENS[$screen])) {
        [$procs, $tables] = EPP_CHG_SCREENS[$screen];
        eppChgAccess($empCode, $procs, EPP_CHG_SCREENS[$screen][2] ?? null);
    } else {
        apiResponse(false, "Unknown page.", null, 400);
    }

    $tabs = [];
    foreach (eppChgTables($tables) as $t) {
        $name = trim((string)$t['TABLE_NAME']);
        $binds = [':p_tab' => $name];
        $only = '';
        if ($code !== '') {
            // ='CODE' , or ='CODE   ' for a fixed-width column.
            $only = " AND (INSTR(L.COLUMN_VALUE_PK, :p_exact) > 0 OR INSTR(L.COLUMN_VALUE_PK, :p_padded) > 0)";
            $binds += [':p_exact' => "='{$code}'", ':p_padded' => "='{$code} "];
        }
        // One row more than shown, to know whether the list is cut.
        $rows = multiRec(
            "SELECT X.*, NVL(GET_EMP_NAME(X.CHG_BY), X.CHG_BY) AS BY_NAME
               FROM (SELECT L.OPERATION, L.OBJ_COL_NAME, S.COLUMN_DESC, L.COLUMN_VALUE_PK, L.OLD_VALUE, L.NEW_VALUE, L.CHG_BY,
                            TO_CHAR(L.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS ON_TXT
                       FROM BCS_TRAN_AUDIT_LOG L
                       LEFT JOIN BCS_TRAN_AUDIT_SETUP S ON S.TABLE_NAME = L.OBJECT_NAME AND S.COLUMN_NAME = L.OBJ_COL_NAME
                      WHERE L.OBJECT_NAME = :p_tab{$only}
                      ORDER BY L.CHG_ON DESC) X
              WHERE ROWNUM <= " . (EPP_CHG_MAX + 1),
            $binds
        ) ?: [];
        $tabs[] = [
            'table'       => $name,
            'description' => trim((string)($t['TABLE_DESC'] ?? '')) ?: $name,
            'limited'     => count($rows) > EPP_CHG_MAX,
            'rows'        => array_map(fn($r) => [
                'on'        => (string)($r['ON_TXT'] ?? ''),
                'by'        => trim((string)($r['BY_NAME'] ?? '')),
                'rowKey'    => trim((string)($r['COLUMN_VALUE_PK'] ?? '')),
                'column'    => trim((string)($r['COLUMN_DESC'] ?? '')) ?: trim((string)($r['OBJ_COL_NAME'] ?? '')),
                'oldValue'  => (string)($r['OLD_VALUE'] ?? ''),
                'newValue'  => (string)($r['NEW_VALUE'] ?? ''),
                'operation' => EPP_CHG_OPS[trim((string)$r['OPERATION'])] ?? trim((string)$r['OPERATION']),
            ], array_slice($rows, 0, EPP_CHG_MAX)),
        ];
    }

    apiResponse(true, "Changes loaded.", ['tabs' => $tabs]);
} catch (Throwable $e) {
    error_log("getChangeLog: " . $e->getMessage());
    apiResponse(false, "Unable to load the changes.", null, 500);
}
