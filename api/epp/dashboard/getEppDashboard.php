<?php
/*
 * GET: EPP dashboard for the company (site) chosen when entering EPP.
 *
 * Same tiles and figures as the old EPP dashboard (dashboard.php): which tiles a user
 * sees comes from their EPP profiles (BCS_USER_RIGHTS -> BCS_PROFILE_DASH ->
 * BCS_DASH_MASTER); the figures are the pre-computed summaries (BCS_DASH_DATA and the
 * BCS_*_SUMMARY tables, refreshed by scheduled jobs), so nothing heavy runs here.
 *
 * Every block carries asOn = {text, kind}: kind "time" (refreshed hourly, text HH:MI)
 * or "date" (refreshed daily, text DD-Mon), as the old page showed them.
 */

require_once __DIR__ . "/../common/eppHead.php";

$context = $_SESSION['epp_context'] ?? null;
if (!$context) {
    apiResponse(false, "Please select the EPP year and company first.", null, 409);
}
$site = $context['site'];

/* ---------- helpers ---------- */

/** Runs a read; a missing or broken summary leaves that block empty instead of failing the page. */
function eppDashRows(string $sql, array $binds = []): array
{
    try {
        return multiRec($sql, $binds) ?: [];
    } catch (Throwable $e) {
        error_log("EPP dashboard: " . $e->getMessage());
        return [];
    }
}

/** BCS_DASH_DATA rows of one group: [{CTYPE, AMOUNT, CCOUNT, PROC_FRQ, ASON_TIME}]. */
function eppDashData(string $group, string $site): array
{
    return eppDashRows(
        "SELECT CTYPE, ROUND(AMOUNT) AS AMOUNT, CCOUNT, PROC_FRQ,
                TO_CHAR(ASON_DATE, 'HH24:MI') AS ASON_TIME
           FROM BCS_DASH_DATA
          WHERE DASH_GRP = :p_grp AND SITE_CODE = :p_site
          ORDER BY CTYPE",
        [':p_grp' => $group, ':p_site' => $site]
    );
}

/** "As on" of a BCS_DASH_DATA row: hourly groups show the refresh time, daily ones today's date. */
function eppDashAsOn(?array $row): ?array
{
    if (!$row) return null;
    return ($row['PROC_FRQ'] ?? '') === 'H'
        ? ['text' => $row['ASON_TIME'], 'kind' => 'time']
        : ['text' => date('d-M'), 'kind' => 'date'];
}

function eppDateAsOn(?string $text): ?array
{
    return $text ? ['text' => $text, 'kind' => 'date'] : null;
}

/* ---------- what this user may see ---------- */

$access = eppDashRows(
    "SELECT DISTINCT B.DASH_GRP, B.DASH_LABEL
       FROM BCS_PROFILE_DASH A
       JOIN BCS_DASH_MASTER B ON B.ID = A.DASH_ID
      WHERE A.PROFILE_ID IN (SELECT PROFILE_ID FROM BCS_USER_RIGHTS
                              WHERE TRIM(USER_CODE) = :p_emp_code AND NVL(STATUS, 'A') = 'A')
        AND B.STATUS = 'A'",
    [':p_emp_code' => $empCode]
);
$labels = [];
foreach ($access as $row) {
    $labels[$row['DASH_GRP']] = $row['DASH_LABEL'];
}

// Payables blocks are read by the old page but may not be set up in BCS_DASH_MASTER;
// until they are, they follow the creditors advance block (same finance users).
$defaultLabels = [
    'PAY_TODAY'    => 'Payables (Today)',
    'PAY_DAYS'     => 'Payables (Next 10 Days)',
    'NOT_PAY_DAYS' => 'Overdue Payables (Last 10 Days)',
];
$registered = array_column(eppDashRows(
    "SELECT DISTINCT DASH_GRP FROM BCS_DASH_MASTER WHERE DASH_GRP IN ('PAY_TODAY', 'PAY_DAYS', 'NOT_PAY_DAYS')"
), 'DASH_GRP');
foreach ($defaultLabels as $group => $label) {
    if (!in_array($group, $registered, true) && isset($labels['CR_UNADJ_ADV'])) {
        $labels[$group] = $label;
    }
}

$can = fn(string $group) => isset($labels[$group]);

/* ---------- KPI tiles (the old page's left and right columns) ---------- */

// [group, value type, colour, icon]; amounts and counts come from BCS_DASH_DATA unless noted.
$tileDefs = [
    ['DR_UNADJ_ADV',   'amount', 'primary', 'ti ti-receipt-rupee'],
    ['RCV_TODAY',      'amount', 'info',    'ti ti-currency-rupee'],
    ['RCV_DAYS',       'amount', 'warning', 'ti ti-calendar-due'],
    ['NOT_RCV_DAYS',   'amount', 'danger',  'ti ti-alert-triangle'],
    ['ACTIVE_BOM',     'count',  'success', 'ti ti-circle-check'],
    ['BMR_MAP_BOM',    'count',  'info',    'ti ti-link'],
    ['BMR_NOTMAP_BOM', 'count',  'warning', 'ti ti-unlink'],
    ['EXP_LOTS',       'count',  'danger',  'ti ti-trash'],
    ['EXP_LOTS_90',    'count',  'warning', 'ti ti-hourglass-high'],
    ['WO_RUNING',      'count',  'success', 'ti ti-settings-automation'],
    ['DUE_WO_RCP',     'count',  'info',    'ti ti-calendar-event'],
    ['DUE_WO_RCP_5',   'count',  'primary', 'ti ti-calendar-week'],
    ['OVERDUE_WO_RCP', 'count',  'danger',  'ti ti-calendar-x'],
];

$tiles = [];
foreach ($tileDefs as [$group, $type, $tone, $icon]) {
    if (!$can($group)) continue;

    if ($group === 'EXP_LOTS' || $group === 'EXP_LOTS_90') {
        $table = $group === 'EXP_LOTS' ? 'BCS_EXPLOTS_SUMMARY' : 'BCS_EXPLOTS90_SUMMARY';
        $row = eppDashRows(
            "SELECT COUNT(1) AS CNT, TO_CHAR(MAX(TRUNC(ASON_DATE)), 'DD-Mon') AS DT FROM {$table} WHERE SITE_CODE = :p_site",
            [':p_site' => $site]
        )[0] ?? null;
        $value = (float)($row['CNT'] ?? 0);
        $asOn = eppDateAsOn($row['DT'] ?? null);
    } else {
        $row = eppDashData($group, $site)[0] ?? null;
        $value = (float)($type === 'amount' ? ($row['AMOUNT'] ?? 0) : ($row['CCOUNT'] ?? 0));
        $asOn = eppDashAsOn($row);
    }

    // Amount tiles always show (₹ 0 when nothing is due); a count tile with nothing
    // to report is left out, as on the old page.
    if (!$value && $type === 'count') continue;

    $tiles[] = [
        'key'   => $group,
        'label' => $labels[$group],
        'type'  => $type,
        'value' => $value,
        'tone'  => $tone,
        'icon'  => $icon,
        'asOn'  => $asOn,
    ];
}

/* ---------- Period wise GRN status ---------- */

$grnStatus = null;
if ($can('GRN_STATUS')) {
    $rows = eppDashRows(
        "SELECT PRD_CODE, NOOF_GRN, NOOF_QCORD, NOOF_QCPASS, NOOF_QCFAIL, NOOF_QCPND,
                NOOF_VOUCHPND, NOOF_VOUCH, NOOF_PAIDVOUCH, TO_CHAR(ASON_DATE, 'DD-Mon') AS DT
           FROM BCS_GRNQCPVPAY_SUMMARY
          WHERE SITE_CODE = :p_site
          ORDER BY PRD_CODE",
        [':p_site' => $site]
    );
    // Shown even when empty (the card then says so).
    $grnStatus = [
        'label' => $labels['GRN_STATUS'],
        'asOn'  => eppDateAsOn($rows[0]['DT'] ?? null),
        'rows'  => array_map(fn($r) => [
            'period'       => $r['PRD_CODE'],
            'grn'          => (int)$r['NOOF_GRN'],
            'qcOrder'      => (int)$r['NOOF_QCORD'],
            'qcPass'       => (int)$r['NOOF_QCPASS'],
            'qcFail'       => (int)$r['NOOF_QCFAIL'],
            'qcPending'    => (int)$r['NOOF_QCPND'],
            'voucherPending' => (int)$r['NOOF_VOUCHPND'],
            'voucher'      => (int)$r['NOOF_VOUCH'],
            'paidVoucher'  => (int)$r['NOOF_PAIDVOUCH'],
        ], $rows),
    ];

}

/* ---------- Ageing tables (bucket counts) ---------- */

$ageing = [];

$ageingDefs = [
    // group, table, day column, bucket upper limits (last bucket = "Above")
    ['OPEN_GRN',    'BCS_OPGRN_SUMMARY',      'OPEN_DAYS',   [30, 60, 90, 120], 'danger'],
    ['OPEN_PO',     'BCS_OPENPO_SUMMARY',     'OPEN_DAYS',   [30, 60, 90, 120], 'primary'],
    ['SO_NON_COMP', 'BCS_SONONCOMP_SUMMARY',  'ORDDLV_DAYS', [10, 20, 30, 40],  'warning'],
];
foreach ($ageingDefs as [$group, $table, $col, $limits, $tone]) {
    if (!$can($group)) continue;

    $cases = [];
    $prev = null;
    foreach ($limits as $i => $limit) {
        $cond = $prev === null ? "{$col} <= {$limit}" : "{$col} > {$prev} AND {$col} <= {$limit}";
        $cases[] = "COUNT(CASE WHEN {$cond} THEN 1 END) AS B{$i}";
        $prev = $limit;
    }
    $cases[] = "COUNT(CASE WHEN {$col} > {$prev} THEN 1 END) AS B" . count($limits);

    $row = eppDashRows(
        "SELECT " . implode(', ', $cases) . ", TO_CHAR(MAX(ASON_DATE), 'DD-Mon') AS DT
           FROM {$table} WHERE SITE_CODE = :p_site",
        [':p_site' => $site]
    )[0] ?? null;
    if (!$row) continue;

    $buckets = [];
    foreach ($limits as $i => $limit) {
        $buckets[] = ['label' => (string)$limit, 'value' => (int)$row["B{$i}"]];
    }
    $buckets[] = ['label' => 'Above ' . end($limits), 'value' => (int)$row['B' . count($limits)]];
    $total = array_sum(array_column($buckets, 'value'));
    if (!$total) continue;

    $ageing[] = [
        'key'     => $group,
        'label'   => $labels[$group],
        'tone'    => $tone,
        'unit'    => 'days',
        'buckets' => $buckets,
        'total'   => $total,
        'asOn'    => eppDateAsOn($row['DT']),
    ];
}

/* ---------- Work order yield ---------- */

$woYield = null;
if ($can('WO_YLD')) {
    $row = eppDashRows(
        "SELECT COUNT(CASE WHEN ACT_YIELD <= 99.99 THEN 1 END) AS BELOW,
                COUNT(CASE WHEN ACT_YIELD = 100 THEN 1 END) AS EXACT,
                COUNT(CASE WHEN ACT_YIELD >= 100.01 THEN 1 END) AS ABOVE,
                TO_CHAR(MAX(ASON_DATE), 'DD-Mon') AS DT
           FROM BCS_WOYIELD_SUMMARY WHERE SITE_CODE = :p_site",
        [':p_site' => $site]
    )[0] ?? null;
    $total = (int)($row['BELOW'] ?? 0) + (int)($row['EXACT'] ?? 0) + (int)($row['ABOVE'] ?? 0);
    if ($total) {
        $woYield = [
            'label'   => $labels['WO_YLD'],
            'buckets' => [
                ['label' => 'Below 100', 'value' => (int)$row['BELOW']],
                ['label' => '100',       'value' => (int)$row['EXACT']],
                ['label' => 'Above 100', 'value' => (int)$row['ABOVE']],
            ],
            'total'   => $total,
            'asOn'    => eppDateAsOn($row['DT']),
        ];
    }
}

/* ---------- Pending leave applications (attendance groups the user handles, all sites) ---------- */

$pendingLeave = null;
if ($can('PND_LV')) {
    $rows = eppDashRows(
        "SELECT SITE_CODE, COUNT(DISTINCT EMP_CODE) AS EMP_CNT, COUNT(1) AS DAY_CNT,
                TO_CHAR(MAX(TRUNC(ASON_DATE)), 'DD-Mon') AS DT
           FROM BCS_EMPPNDLV_SUMMARY
          WHERE PROC_GROUP IN (SELECT PGRP_CODE FROM BCS_USER_ATTD_ACCESS WHERE EMP_CODE = :p_emp_code)
          GROUP BY SITE_CODE
          ORDER BY SITE_CODE",
        [':p_emp_code' => $empCode]
    );
    // Shown even when empty (the card then says so).
    $pendingLeave = [
        'label' => $labels['PND_LV'],
        'asOn'  => eppDateAsOn($rows[0]['DT'] ?? null),
        'rows'  => array_map(fn($r) => [
            'site'      => $r['SITE_CODE'],
            'employees' => (int)$r['EMP_CNT'],
            'days'      => (int)$r['DAY_CNT'],
        ], $rows),
    ];

}

/* ---------- Supplier wise material gatepass due ---------- */

$gatepassDue = null;
if ($can('PO_RET_MGPASS')) {
    $rows = eppDashRows(
        "SELECT SUPP_CODE, UTILITY_PROC.GET_SUPP_NAME(SUPP_CODE) AS SUPP_NAME, CNT, DT
           FROM (SELECT SUPP_CODE, COUNT(1) AS CNT, TO_CHAR(MAX(TRUNC(ASON_DATE)), 'DD-Mon') AS DT
                   FROM BCS_GRNRETN_SUMMARY
                  WHERE SITE_CODE = :p_site
                  GROUP BY SUPP_CODE)
          ORDER BY CNT DESC, SUPP_NAME",
        [':p_site' => $site]
    );
    if ($rows) {
        $gatepassDue = [
            'label' => $labels['PO_RET_MGPASS'],
            'asOn'  => eppDateAsOn($rows[0]['DT']),
            'rows'  => array_map(fn($r) => [
                'code'  => $r['SUPP_CODE'],
                'name'  => $r['SUPP_NAME'] ?: $r['SUPP_CODE'],
                'count' => (int)$r['CNT'],
            ], $rows),
        ];
    }
}

/* ---------- Amount break-ups (donut charts) ---------- */

$donuts = [];
foreach (['CR_UNADJ_ADV', 'CR_UNADJ_RCP', 'PAY_TODAY', 'PAY_DAYS', 'NOT_PAY_DAYS'] as $group) {
    if (!$can($group)) continue;
    $rows = array_values(array_filter(eppDashData($group, $site), fn($r) => (float)$r['AMOUNT'] != 0));
    // Shown even with nothing outstanding (the card then says so).
    $donuts[] = [
        'key'   => $group,
        'label' => $labels[$group],
        'items' => array_map(fn($r) => ['label' => $r['CTYPE'] ?: 'Other', 'value' => (float)$r['AMOUNT']], $rows),
        'asOn'  => eppDashAsOn($rows[0] ?? null),
    ];
}

apiResponse(true, "", [
    'context'      => $context,
    'tiles'        => $tiles,
    'grnStatus'    => $grnStatus,
    'ageing'       => $ageing,
    'woYield'      => $woYield,
    'pendingLeave' => $pendingLeave,
    'gatepassDue'  => $gatepassDue,
    'donuts'       => $donuts,
]);
