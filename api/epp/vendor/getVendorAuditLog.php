<?php
/*
 * Vendor masters: the "Last Update" popup (old audit_log_details.php) - the logged changes of one record.
 * Request:  GET ?kind=customer|supplier|transporter|bank|salesPerson&code=<record code>
 * Response: { group, tabs: [{ table, description, rows: [{ on, by, column, oldValue, newValue, operation }],
 *             limited }] }
 *   One tab per audited table in the audit group of the page's table (BCS_TRAN_AUDIT_SETUP.TABLE_GROUP_NAME),
 *   the page's own table first; each with the record's changes, latest first (at most 500 per table).
 *   A change belongs to the record when its row key (COLUMN_VALUE_PK) contains the code, as the old page.
 *   No group (the table isn't audited): tabs is empty.
 */

const EPP_VND_AUDIT_KINDS = [
    'customer'    => ['customerCommon',    'eppCustAccess', 'BCS_CUSTOMER'],
    'supplier'    => ['supplierCommon',    'eppSuppAccess', 'BCS_SUPPLIER'],
    'transporter' => ['transporterCommon', 'eppTranAccess', 'BCS_TRANSPORTER'],
    'bank'        => ['bankCommon',        'eppBankAccess', 'BCS_BANK'],
    'salesPerson' => ['salesPersonCommon', 'eppSpAccess',   'BCS_SALES_PERS'],
];
const EPP_VND_AUDIT_MAX = 500;
const EPP_VND_AUDIT_OPS = ['I' => 'Insert', 'U' => 'Update', 'D' => 'Delete'];

$kind = (string)($_GET['kind'] ?? '');
if (!isset(EPP_VND_AUDIT_KINDS[$kind])) {
    require_once __DIR__ . "/../common/eppHead.php";
    apiResponse(false, "Unknown page.", null, 400);
}
[$commonFile, $accessFn, $mainTable] = EPP_VND_AUDIT_KINDS[$kind];
require_once __DIR__ . "/{$commonFile}.php";

try {
    $accessFn($empCode);
    $code = mb_strtoupper(trim((string)($_GET['code'] ?? '')));
    if ($code === '' || mb_strlen($code) > 30) {
        apiResponse(false, "Please choose a record.", null, 400);
    }

    $group = trim((string)(multiRec(
        "SELECT MAX(TABLE_GROUP_NAME) AS G FROM BCS_TRAN_AUDIT_SETUP WHERE TABLE_NAME = :p_tab",
        [':p_tab' => $mainTable]
    )[0]['G'] ?? ''));
    if ($group === '') {
        apiResponse(true, "This page's table isn't audited.", ['group' => '', 'tabs' => []]);
    }

    $tables = multiRec(
        "SELECT TABLE_NAME, MAX(TABLE_DESC) AS TABLE_DESC
           FROM BCS_TRAN_AUDIT_SETUP
          WHERE TABLE_GROUP_NAME = :p_grp
          GROUP BY TABLE_NAME
          ORDER BY CASE WHEN TABLE_NAME = :p_main THEN 0 ELSE 1 END, MAX(TABLE_DESC), TABLE_NAME",
        [':p_grp' => $group, ':p_main' => $mainTable]
    ) ?: [];

    $tabs = [];
    foreach ($tables as $t) {
        $name = trim((string)$t['TABLE_NAME']);
        // One row more than shown, to know whether the list is cut.
        $rows = multiRec(
            "SELECT X.*, NVL(GET_EMP_NAME(X.CHG_BY), X.CHG_BY) AS BY_NAME
               FROM (SELECT L.OPERATION, L.OBJ_COL_NAME, S.COLUMN_DESC, L.OLD_VALUE, L.NEW_VALUE, L.CHG_BY,
                            TO_CHAR(L.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS ON_TXT
                       FROM BCS_TRAN_AUDIT_LOG L
                       LEFT JOIN BCS_TRAN_AUDIT_SETUP S ON S.TABLE_NAME = L.OBJECT_NAME AND S.COLUMN_NAME = L.OBJ_COL_NAME
                      WHERE L.OBJECT_NAME = :p_tab AND L.COLUMN_VALUE_PK LIKE '%' || :p_code || '%'
                      ORDER BY L.CHG_ON DESC) X
              WHERE ROWNUM <= " . (EPP_VND_AUDIT_MAX + 1),
            [':p_tab' => $name, ':p_code' => $code]
        ) ?: [];
        $tabs[] = [
            'table'       => $name,
            'description' => trim((string)($t['TABLE_DESC'] ?? '')) ?: $name,
            'limited'     => count($rows) > EPP_VND_AUDIT_MAX,
            'rows'        => array_map(fn($r) => [
                'on'        => (string)($r['ON_TXT'] ?? ''),
                'by'        => trim((string)($r['BY_NAME'] ?? '')),
                'column'    => trim((string)($r['COLUMN_DESC'] ?? '')) ?: trim((string)($r['OBJ_COL_NAME'] ?? '')),
                'oldValue'  => (string)($r['OLD_VALUE'] ?? ''),
                'newValue'  => (string)($r['NEW_VALUE'] ?? ''),
                'operation' => EPP_VND_AUDIT_OPS[trim((string)$r['OPERATION'])] ?? trim((string)$r['OPERATION']),
            ], array_slice($rows, 0, EPP_VND_AUDIT_MAX)),
        ];
    }

    apiResponse(true, "Changes loaded.", ['group' => $group, 'tabs' => $tabs]);
} catch (Throwable $e) {
    error_log("getVendorAuditLog: " . $e->getMessage());
    apiResponse(false, "Unable to load the changes.", null, 500);
}
