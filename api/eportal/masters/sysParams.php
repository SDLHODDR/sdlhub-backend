<?php
/*
 * Maintenance > Masters > System Parameters: the values of EPT_SYS_PARAM.
 * Same access as the Masters page (menu eportal/masters).
 *
 * GET                       -> [{ id, label, title, hint, type, value, chgOn, chgBy }]
 * POST { id, value }        -> edit the value (the same list back)
 *
 * The code reads each parameter by its label, so labels cannot be changed and rows cannot be
 * added or deleted here (a new parameter comes with the code that reads it, as a SQL script).
 * Each known label is checked for its format before it is saved (SYS_PARAM_TYPES).
 */
require_once __DIR__ . "/mastersCommon.php";
header('Content-Type: application/json');

const SYS_PARAM_VALUE_MAX = 500;   // EPT_SYS_PARAM.SYS_VAL VARCHAR2(500)

/*
 * type: days (whole number 0-365) | range (one "YYYY-MM-DD,YYYY-MM-DD", required) |
 *       ranges (optional; ranges or single days separated by ";") | emails | text
 */
const SYS_PARAM_TYPES = [
    'OD_BACK_DAYS' => ['days', 'Outdoor Duty: days back',
        'Any date of the current month can be applied; once the month has ended, the last N days too. 0 = the current month only.'],
    'OD_EXTRA_DATES' => ['ranges', 'Outdoor Duty: extra dates',
        'More dates allowed on top of the rule, e.g. 2026-12-01,2026-12-10 (from,to). Several ranges separated by ;. One day: 2026-12-05. Empty = none.'],
    'LEAVE_BACK_DAYS' => ['days', 'Leave: days back',
        'Any date of the current month can be applied; once the month has ended, the last N days too. 0 = the current month only.'],
    'LEAVE_EXTRA_DATES' => ['ranges', 'Leave: extra dates',
        'More dates allowed on top of the rule, e.g. 2026-12-01,2026-12-10 (from,to). Several ranges separated by ;. One day: 2026-12-05. Empty = none.'],
    'IT_RETURN_EDIT_DATES' => ['range', 'IT Return: edit dates',
        'The dates employees can fill in the IT Return, as from,to: e.g. 2026-07-01,2026-08-30.'],
    'FAMILY_UPDATE_RANGE' => ['range', 'Profile: family details update dates',
        'The dates employees can update their family details, as from,to: e.g. 2026-07-01,2026-11-30.'],
    'ITR_EMAIL' => ['emails', 'IT Return: e-mail address',
        'E-mail address for IT Return mails. Several addresses separated by commas.'],
];

function sysParamIsDate(string $text): bool
{
    $d = DateTime::createFromFormat('!Y-m-d', $text);
    return $d && $d->format('Y-m-d') === $text;
}

/** "" when the value is right for the label, else the message for the field. */
function sysParamCheck(string $label, string $value): string
{
    if (strlen($value) > SYS_PARAM_VALUE_MAX) {
        return "Must not exceed " . SYS_PARAM_VALUE_MAX . " characters.";
    }
    $type = SYS_PARAM_TYPES[$label][0] ?? 'text';
    switch ($type) {
        case 'days':
            if (!preg_match('/^\d{1,3}$/', $value) || (int)$value > 365) {
                return "Enter a whole number of days from 0 to 365.";
            }
            return '';
        case 'range':
            $parts = array_map('trim', explode(',', $value));
            if (count($parts) !== 2 || !sysParamIsDate($parts[0]) || !sysParamIsDate($parts[1])) {
                return "Enter the from and to dates as YYYY-MM-DD,YYYY-MM-DD.";
            }
            return $parts[0] <= $parts[1] ? '' : "The from date must not be after the to date.";
        case 'ranges':
            if ($value === '') return '';
            foreach (preg_split('/\s*;\s*/', $value) as $range) {
                $parts = array_map('trim', explode(',', $range));
                if (count($parts) > 2 || !sysParamIsDate($parts[0]) || !sysParamIsDate($parts[1] ?? $parts[0])) {
                    return "Enter dates as YYYY-MM-DD,YYYY-MM-DD (or one day YYYY-MM-DD), several separated by ;. Check \"" . $range . "\".";
                }
                if ($parts[0] > ($parts[1] ?? $parts[0])) {
                    return "The from date must not be after the to date in \"" . $range . "\".";
                }
            }
            return '';
        case 'emails':
            foreach (array_map('trim', explode(',', $value)) as $mail) {
                if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) {
                    return "Enter valid e-mail addresses, separated by commas.";
                }
            }
            return '';
    }
    return '';
}

/** Ranges and lists are saved without extra spaces: "2026-12-01,2026-12-10;2026-12-20". */
function sysParamTidy(string $label, string $value): string
{
    $value = trim($value);
    $type = SYS_PARAM_TYPES[$label][0] ?? 'text';
    if (in_array($type, ['range', 'ranges', 'emails'], true)) {
        $value = preg_replace('/\s*([,;])\s*/', '$1', $value);
    }
    return $value;
}

function sysParamList(): array
{
    $rows = multiRec("
        SELECT P.ID, P.SYS_LBL, P.SYS_VAL, TO_CHAR(P.CHG_ON, 'DD-Mon-YYYY HH24:MI') AS CHG_ON_TXT,
               TRIM(P.CHG_BY) AS CHG_BY, E.EMP_FNAME || ' ' || E.EMP_LNAME AS CHG_NAME
          FROM EPT_SYS_PARAM P
          LEFT JOIN EPT_BCS_EMPLOYEE E ON E.EMP_CODE = TRIM(P.CHG_BY)
         ORDER BY P.SYS_LBL
    ") ?: [];
    return array_map(fn($r) => [
        'id'    => (int)$r['ID'],
        'label' => $r['SYS_LBL'],
        'title' => SYS_PARAM_TYPES[$r['SYS_LBL']][1] ?? $r['SYS_LBL'],
        'hint'  => SYS_PARAM_TYPES[$r['SYS_LBL']][2] ?? 'Used by the system: change it with care.',
        'type'  => SYS_PARAM_TYPES[$r['SYS_LBL']][0] ?? 'text',
        'value' => (string)($r['SYS_VAL'] ?? ''),
        'chgOn' => $r['CHG_ON_TXT'] ?? '',
        // Names only on screen; "SDLHUB" (a script) and unknown codes as they are.
        'chgBy' => trim((string)($r['CHG_NAME'] ?? '')) !== '' ? ucwords(strtolower(trim($r['CHG_NAME']))) : (string)($r['CHG_BY'] ?? ''),
    ], $rows);
}

try {
    mastersRequireMenu('eportal/masters', $empCode);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        apiResponse(true, "System parameters loaded.", sysParamList());
    }

    $idRaw = trim((string)($data['id'] ?? ''));
    if (!ctype_digit($idRaw)) {
        apiResponse(false, "Select the parameter to edit.", null, 400);
    }
    $row = singRec("SELECT ID, SYS_LBL FROM EPT_SYS_PARAM WHERE ID = :id", [':id' => $idRaw]);
    if (!$row) {
        apiResponse(false, "This parameter no longer exists. Please refresh.", null, 404);
    }

    $label = (string)$row['SYS_LBL'];
    $value = sysParamTidy($label, (string)($data['value'] ?? ''));
    $error = sysParamCheck($label, $value);
    if ($error !== '') {
        apiResponse(false, "Please correct the highlighted field.", null, 422, ['value' => $error]);
    }

    startQry();
    $saved = executeQry(
        "UPDATE EPT_SYS_PARAM SET SYS_VAL = :val, CHG_ON = SYSDATE, CHG_BY = :me WHERE ID = :id RETURNING ID INTO :rid",
        'rid', '', [':val' => $value === '' ? null : $value, ':me' => (string)$empCode, ':id' => $idRaw]
    );
    if (!$saved || !endQry()) {
        apiResponse(false, "Unable to save. Please try again.", null, 500);
    }
    apiResponse(true, "Updated successfully.", sysParamList());
} catch (Throwable $e) {
    error_log("sysParams: " . $e->getMessage());
    apiResponse(false, "Unable to process the request.", null, 500);
}
