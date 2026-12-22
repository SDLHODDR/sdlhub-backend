<?php
/*
 * Birthday and work anniversary greeting popup
 * (Maintenance > Birthday & Anniversary Greetings; sql/eportal/2026-12-21_birthday_greetings.sql
 * and 2026-12-21_work_anniversary_greetings.sql).
 * Shared by masters/birthdayGreetings.php (admin) and birthday/myGreeting.php (the employee).
 *
 * Two kinds (GREETING_TYPE): B = Birthday, W = Work anniversary.
 *  - Birthday: the latest birthday (birthdayRules.php: 29-Feb counts on 28-Feb in other years)
 *    is today, by the DB clock; date of birth from HRMS (bdgBirthDateSql).
 *  - Work anniversary: the same for the date of joining (bdgJoinDateSql), from 1 year of service.
 *  - Today's greeting of a kind: the active EPT_BDAY_GREETING of that kind whose period covers
 *    today. Active periods of a kind do not overlap (checked on save); without one, the built-in
 *    default below is used.
 *  - {first_name}, {name}, {years} ("5 years") and {nth} ("5th") become the employee's own.
 *
 * Needs the sql helpers (functions.php) and $sql___func___con already set up.
 */
require_once __DIR__ . "/../dashboard/birthdayRules.php";

const BDG_BIRTHDAY = 'B';
const BDG_ANNIVERSARY = 'W';
const BDG_TYPES = [BDG_BIRTHDAY => 'Birthday', BDG_ANNIVERSARY => 'Work Anniversary'];

const BDG_PLACEHOLDERS = ['{first_name}', '{name}', '{years}', '{nth}'];

/* Shown when no greeting is set for today, so nobody's day is missed. */
const BDG_DEFAULTS = [
    BDG_BIRTHDAY => [
        'ID'        => null,
        'TITLE'     => 'Happy Birthday, {first_name}!',
        'MESSAGE'   => '<p>Wishing you a wonderful birthday and a year full of happiness, good health and success.</p>'
                     . '<p>Thank you for everything you do. Have a great day!</p>',
        'SIGNED_BY' => 'Team SDL',
    ],
    BDG_ANNIVERSARY => [
        'ID'        => null,
        'TITLE'     => 'Happy {nth} Work Anniversary, {first_name}!',
        'MESSAGE'   => '<p>Congratulations on completing {years} with us!</p>'
                     . '<p>Thank you for your dedication and hard work. We look forward to many more years together.</p>',
        'SIGNED_BY' => 'Team SDL',
    ],
];

/*
 * The employee's date of birth: HRMS (EPT_HR_EMPLOYEE_INFO.DOB, what HR maintains and the
 * profile page shows), else the payroll one (EPT_BCS_EMPLOYEE.BIRTH_DATE). On live they agree
 * for all but one active employee (checked 21-Dec-2026).
 */
function bdgBirthDateSql(string $e = 'E'): string
{
    return "NVL((SELECT MAX(I.DOB) FROM EPT_HR_EMPLOYEE_INFO I WHERE I.EMP_CODE = $e.EMP_CODE), $e.BIRTH_DATE)";
}

/* Date of joining: HRMS (EPT_HR_EMPLOYEE_INFO.DOJ, on the profile), else payroll DATE_JOIN. */
function bdgJoinDateSql(string $e = 'E'): string
{
    return "NVL((SELECT MAX(I.DOJ) FROM EPT_HR_EMPLOYEE_INFO I WHERE I.EMP_CODE = $e.EMP_CODE), $e.DATE_JOIN)";
}

/* The date the kind is counted from, for the employee alias $e (EPT_BCS_EMPLOYEE). */
function bdgOccasionDateSql(string $type, string $e = 'E'): string
{
    return $type === BDG_ANNIVERSARY ? bdgJoinDateSql($e) : bdgBirthDateSql($e);
}

/* SQL condition: the employee alias $e has their birthday / work anniversary today. */
function bdgIsTodaySql(string $type, string $e = 'E'): string
{
    $d = bdgOccasionDateSql($type, $e);
    $sql = "$d IS NOT NULL AND " . lastBirthdaySql($d) . " = TRUNC(SYSDATE)";
    // A work anniversary from the first year on (not the joining day itself)
    return $type === BDG_ANNIVERSARY ? "$sql AND TRUNC($d) < TRUNC(SYSDATE)" : $sql;
}

/* Kept for existing callers: birthday today. */
function bdgIsBirthdayTodaySql(string $e = 'E'): string
{
    return bdgIsTodaySql(BDG_BIRTHDAY, $e);
}

/* Completed years since the date of joining (for {years} / {nth}). */
function bdgYearsSql(string $e = 'E'): string
{
    $d = bdgJoinDateSql($e);
    return "FLOOR(MONTHS_BETWEEN(TRUNC(SYSDATE), TRUNC($d)) / 12)";
}

/* Today's greeting row of a kind (ID, TITLE, MESSAGE, SIGNED_BY), or its default. */
function bdgTodayGreeting(string $type = BDG_BIRTHDAY): array
{
    $row = singRec("
        SELECT ID, TITLE, MESSAGE, SIGNED_BY FROM (
            SELECT G.ID, G.TITLE, G.MESSAGE, G.SIGNED_BY
              FROM EPT_BDAY_GREETING G
             WHERE G.STATUS = 'A'
               AND G.GREETING_TYPE = :typ
               AND TRUNC(SYSDATE) BETWEEN G.SHOW_FROM AND G.SHOW_TO
             ORDER BY G.SHOW_FROM DESC, G.ID DESC)
         WHERE ROWNUM = 1", [':typ' => $type]);
    return !empty($row['ID']) ? plainRec($row) : BDG_DEFAULTS[$type];
}

/* "SAVITA" / "JAGTAP" -> ["Savita", "Savita Jagtap"] */
function bdgNames(?string $first, ?string $last): array
{
    $f = ucwords(mb_strtolower(trim((string)$first)));
    $full = trim($f . ' ' . ucwords(mb_strtolower(trim((string)$last))));
    return [$f !== '' ? $f : $full, $full];
}

/* 1 -> "1st", 2 -> "2nd", 11 -> "11th", 23 -> "23rd" */
function bdgOrdinal(int $n): string
{
    $suffix = in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');
    return $n . $suffix;
}

/*
 * Replace the placeholders. $html = true: the values are HTML-escaped (message).
 * $years: completed years of service (work anniversary); 0 = not used.
 */
function bdgPersonalise(string $text, string $first, string $full, bool $html, int $years = 0): string
{
    $esc = fn($v) => $html ? htmlspecialchars($v, ENT_QUOTES, 'UTF-8') : $v;
    $yearsText = $years === 1 ? '1 year' : "$years years";
    return str_replace(BDG_PLACEHOLDERS, [$esc($first), $esc($full), $yearsText, bdgOrdinal($years)], $text);
}
