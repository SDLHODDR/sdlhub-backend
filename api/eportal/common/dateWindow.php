<?php
/*
 * The dates an employee may apply Outdoor Duty or Leave for, managed from EPT_SYS_PARAM
 * (sql/eportal/2027-01-02_sys_param_od_leave_dates.sql), so a rule change needs no code change.
 *
 *   <MODULE>_BACK_DAYS    e.g. 15: any date of the current month, and after the month has
 *                         ended the last N days too (the earlier of the 1st of this month
 *                         and today - N). Missing or not a number: 15.
 *   <MODULE>_EXTRA_DATES  optional: more dates allowed on top of that, as
 *                         "YYYY-MM-DD,YYYY-MM-DD" (from, to; both included), several ranges
 *                         separated by ";". Empty: none. E.g. to let a past week be applied.
 *
 * The last date stays as before: Outdoor Duty up to 25 days ahead, Leave to the end of next month.
 * Needs functions.php (singRec).
 */

const EPT_DATE_WINDOW_MODULES = [
    'OD'    => ['label' => 'Outdoor Duty', 'param' => 'OD'],
    'LEAVE' => ['label' => 'Leave', 'param' => 'LEAVE'],
];
const EPT_DATE_WINDOW_BACK_DEFAULT = 15;
const EPT_OD_AHEAD_DAYS = 25;

/** "YYYY-MM-DD" from "2027-01-02", "02-Jan-2027" or "2027-01-02 00:00:00"; "" when not a date. */
function eptYmd($value): string
{
    $text = trim((string)$value);
    if ($text === '') return '';
    if (preg_match('/^\d{4}-\d{2}-\d{2}/', $text, $m)) {
        $d = DateTime::createFromFormat('!Y-m-d', $m[0]);
        return $d && $d->format('Y-m-d') === $m[0] ? $m[0] : '';
    }
    $time = strtotime($text);
    return $time === false ? '' : date('Y-m-d', $time);
}

/** The allowed dates: from, to (YYYY-MM-DD), backDays and extra [[from, to], ...]. */
function eptDateWindow(string $module): array
{
    $module = strtoupper($module);
    $conf = EPT_DATE_WINDOW_MODULES[$module] ?? null;
    if (!$conf) {
        throw new InvalidArgumentException("Unknown date window module {$module}");
    }

    $values = [];
    foreach (multiRec(
        "SELECT SYS_LBL, SYS_VAL FROM EPT_SYS_PARAM WHERE SYS_LBL IN (:back, :extra)",
        [':back' => $conf['param'] . '_BACK_DAYS', ':extra' => $conf['param'] . '_EXTRA_DATES']
    ) ?: [] as $row) {
        $values[$row['SYS_LBL']] = trim((string)$row['SYS_VAL']);
    }

    $back = $values[$conf['param'] . '_BACK_DAYS'] ?? '';
    $backDays = ctype_digit($back) ? (int)$back : EPT_DATE_WINDOW_BACK_DEFAULT;

    $extra = [];
    foreach (preg_split('/\s*;\s*/', $values[$conf['param'] . '_EXTRA_DATES'] ?? '') as $range) {
        $parts = array_map('trim', explode(',', $range));
        $from = eptYmd($parts[0] ?? '');
        $to = eptYmd($parts[1] ?? $parts[0] ?? '');
        if ($from !== '' && $to !== '' && $from <= $to) {
            $extra[] = [$from, $to];
        }
    }

    $today = new DateTime('today', new DateTimeZone('Asia/Kolkata'));
    $monthStart = (clone $today)->modify('first day of this month');
    $backStart = (clone $today)->modify("-{$backDays} days");
    $from = min($monthStart, $backStart);
    $to = $module === 'OD'
        ? (clone $today)->modify('+' . EPT_OD_AHEAD_DAYS . ' days')
        : (clone $today)->modify('last day of next month');

    return [
        'module'   => $module,
        'label'    => $conf['label'],
        'today'    => $today->format('Y-m-d'),
        'from'     => $from->format('Y-m-d'),
        'to'       => $to->format('Y-m-d'),
        'backDays' => $backDays,
        'extra'    => $extra,
    ];
}

/** True when the date (any format eptYmd reads) may be applied for. */
function eptDateInWindow(array $window, $date): bool
{
    $ymd = eptYmd($date);
    if ($ymd === '') return false;
    if ($ymd >= $window['from'] && $ymd <= $window['to']) return true;
    foreach ($window['extra'] as [$from, $to]) {
        if ($ymd >= $from && $ymd <= $to) return true;
    }
    return false;
}

/** "Outdoor Duty can be applied from 18-Dec-2026 to 27-Jan-2027." */
function eptDateWindowMessage(array $window): string
{
    $dmy = fn($ymd) => date('d-M-Y', strtotime($ymd));
    return "{$window['label']} can be applied from {$dmy($window['from'])} to {$dmy($window['to'])}.";
}
