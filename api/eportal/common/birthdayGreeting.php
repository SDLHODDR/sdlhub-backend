<?php
/*
 * Birthday greeting popup (Maintenance > Birthday Greetings, sql/eportal/2026-12-21_birthday_greetings.sql).
 * Shared by masters/birthdayGreetings.php (admin) and birthday/myGreeting.php (the employee).
 *
 *  - It is someone's birthday when their latest birthday (birthdayRules.php: 29-Feb counts on
 *    28-Feb in other years) is today, by the DB clock; date of birth from HRMS (bdgBirthDateSql).
 *  - Today's greeting: the active EPT_BDAY_GREETING whose period covers today. Active periods do
 *    not overlap (checked on save); without one, the built-in default below is used.
 *  - {first_name} and {name} in the title and message become the employee's name.
 *
 * Needs the sql helpers (functions.php) and $sql___func___con already set up.
 */
require_once __DIR__ . "/../dashboard/birthdayRules.php";

const BDG_PLACEHOLDERS = ['{first_name}', '{name}'];

/* Shown when no greeting is set for today, so nobody's birthday is missed. */
const BDG_DEFAULT = [
    'ID'        => null,
    'TITLE'     => 'Happy Birthday, {first_name}!',
    'MESSAGE'   => '<p>Wishing you a wonderful birthday and a year full of happiness, good health and success.</p>'
                 . '<p>Thank you for everything you do. Have a great day!</p>',
    'SIGNED_BY' => 'Team SDL',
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

/* SQL condition: the employee alias $e (EPT_BCS_EMPLOYEE) has their birthday today. */
function bdgIsBirthdayTodaySql(string $e = 'E'): string
{
    $dob = bdgBirthDateSql($e);
    return "$dob IS NOT NULL AND " . lastBirthdaySql($dob) . " = TRUNC(SYSDATE)";
}

/* Today's greeting row (ID, TITLE, MESSAGE, SIGNED_BY), or BDG_DEFAULT when none is set. */
function bdgTodayGreeting(): array
{
    $row = singRec("
        SELECT ID, TITLE, MESSAGE, SIGNED_BY FROM (
            SELECT G.ID, G.TITLE, G.MESSAGE, G.SIGNED_BY
              FROM EPT_BDAY_GREETING G
             WHERE G.STATUS = 'A'
               AND TRUNC(SYSDATE) BETWEEN G.SHOW_FROM AND G.SHOW_TO
             ORDER BY G.SHOW_FROM DESC, G.ID DESC)
         WHERE ROWNUM = 1");
    return !empty($row['ID']) ? plainRec($row) : BDG_DEFAULT;
}

/* "SAVITA" / "JAGTAP" -> ["Savita", "Savita Jagtap"] */
function bdgNames(?string $first, ?string $last): array
{
    $f = ucwords(mb_strtolower(trim((string)$first)));
    $full = trim($f . ' ' . ucwords(mb_strtolower(trim((string)$last))));
    return [$f !== '' ? $f : $full, $full];
}

/* Replace {first_name} / {name}. $html = true: the names are HTML-escaped (message). */
function bdgPersonalise(string $text, string $first, string $full, bool $html): string
{
    $esc = fn($v) => $html ? htmlspecialchars($v, ENT_QUOTES, 'UTF-8') : $v;
    return str_replace(BDG_PLACEHOLDERS, [$esc($first), $esc($full)], $text);
}
