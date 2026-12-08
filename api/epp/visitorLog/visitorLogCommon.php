<?php
/*
 * EPP > Admin > Transaction > Visitor Log (old visitor_log.php / visitor_log_sv.php /
 * visit_date_time_edit.php). Helpers shared by the visitorLog/ endpoints.
 *
 * - Access: users whose EPP profiles have the screen (BCS_SUBMENU.PROC visitor_log.php).
 * - Visits belong to the EPP site chosen on entering EPP (BCS_VISITORS_LOG.SITE_CODE), as
 *   the old page; a visit of another site can't be read or changed.
 * - Dates go in and out as ISO (YYYY-MM-DD), times as 24-hour HH:MM. In and out time are on
 *   the visit's date; the out time must be after the in time.
 * - BCS_VISITORS_LOG.ID comes from the trigger BI_BCS_VISITORS_LOG (BCS_VISITORS_LOG_SEQ).
 */

require_once __DIR__ . "/../item/itemCommon.php";

const EPP_VL_PROC = 'visitor_log.php';
const EPP_VL_TEXT_MAX = 100;   // VISITER_NAME, COMP_NAME, CONTACT_NO, PURPOSE

eppItemAccess($empCode, EPP_VL_PROC, 'Visitor Log', null, true);

/** The EPP site and year: [site, frDate, toDate]; stops when not chosen. */
function eppVlContext(): array
{
    $ctx = $_SESSION['epp_context'] ?? [];
    $site = (string)($ctx['site'] ?? '');
    if ($site === '' || empty($ctx['frDate']) || empty($ctx['toDate'])) {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    return [$site, (string)$ctx['frDate'], (string)$ctx['toDate']];
}

/** ISO date (YYYY-MM-DD) that exists, or ''. */
function eppVlDate($value): string
{
    $value = trim((string)$value);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return '';
    }
    return $value;
}

/** 24-hour time HH:MM, or ''. */
function eppVlTime($value): string
{
    $value = trim((string)$value);
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:\d{2})?$/', $value, $m)) {
        return '';
    }
    return "{$m[1]}:{$m[2]}";
}

/** One line of text: spaces collapsed, trimmed, in capitals (as the old page saved it). */
function eppVlText($value): string
{
    return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string)$value)), 'UTF-8');
}

/** Rolls back and answers with field errors (400). */
function eppVlFail(string $message, array $errors = [], int $code = 400): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message, null, $code, $errors);
}

/** Minutes as "HH:MM" (hours may pass 24), '' when unknown. */
function eppVlDuration($minutes): string
{
    if ($minutes === null || $minutes === '' || (int)$minutes < 0) {
        return '';
    }
    $m = (int)$minutes;
    return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
}

/** The visits of a date at the site, latest in time first. */
function eppVlRows(string $site, string $date): array
{
    $rows = multiRec(
        "SELECT L.ID, TO_CHAR(L.ASON_DATE, 'YYYY-MM-DD') AS DT,
                TO_CHAR(L.IN_TIME, 'HH24:MI') AS IT, TO_CHAR(L.OUT_TIME, 'HH24:MI') AS OT,
                ROUND((L.OUT_TIME - L.IN_TIME) * 1440) AS MINS,
                L.VISITER_NAME, L.COMP_NAME, L.CONTACT_NO, L.MEET_TO, L.PURPOSE,
                NVL((SELECT MAX(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME)) FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = L.MEET_TO),
                    (SELECT MAX(I.EMP_DESC) FROM BCS_INWARD_EMPMST I WHERE I.EMP_CODE = L.MEET_TO)) AS MEET_NAME
           FROM BCS_VISITORS_LOG L
          WHERE L.SITE_CODE = :p_site
            AND L.ASON_DATE >= TO_DATE(:p_dt, 'YYYY-MM-DD') AND L.ASON_DATE < TO_DATE(:p_dt, 'YYYY-MM-DD') + 1
          ORDER BY L.IN_TIME DESC, L.ID DESC",
        [':p_site' => $site, ':p_dt' => $date]
    ) ?: [];

    return array_map(fn($r) => [
        'id'          => (string)$r['ID'],
        'date'        => (string)$r['DT'],
        'inTime'      => (string)($r['IT'] ?? ''),
        'outTime'     => (string)($r['OT'] ?? ''),
        'totalTime'   => ($r['OT'] ?? '') !== '' ? eppVlDuration($r['MINS']) : '',
        'visitorName' => (string)($r['VISITER_NAME'] ?? ''),
        'compName'    => (string)($r['COMP_NAME'] ?? ''),
        'contactNo'   => (string)($r['CONTACT_NO'] ?? ''),
        'meetTo'      => trim((string)($r['MEET_TO'] ?? '')),
        'meetName'    => trim((string)($r['MEET_NAME'] ?? '')),
        'purpose'     => (string)($r['PURPOSE'] ?? ''),
    ], $rows);
}

/** Dates of the EPP year that have visits at the site, latest first (the old date list). */
function eppVlDates(string $site, string $fr, string $to): array
{
    return array_column(multiRec(
        "SELECT DISTINCT TO_CHAR(TRUNC(ASON_DATE), 'YYYY-MM-DD') AS DT
           FROM BCS_VISITORS_LOG
          WHERE SITE_CODE = :p_site
            AND ASON_DATE >= TO_DATE(:p_fr, 'YYYY-MM-DD') AND ASON_DATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1
          ORDER BY 1 DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: [], 'DT');
}

/** "To Meet": active employees and the inward employee master, by code: [{value, label}]. */
function eppVlMeetOptions(): array
{
    return eppItemOpts(multiRec(
        "SELECT V, D FROM (
            SELECT EMP_CODE AS V, TRIM(EMP_FNAME || ' ' || EMP_LNAME) AS D FROM BCS_EMPLOYEE WHERE STATUS = 'A'
            UNION
            SELECT EMP_CODE AS V, TRIM(EMP_DESC) AS D FROM BCS_INWARD_EMPMST
         ) WHERE V IS NOT NULL ORDER BY V"
    ));
}

/** Whether a code can be met: an active employee or in the inward employee master. */
function eppVlMeetValid(string $code): bool
{
    return !empty(multiRec(
        "SELECT 1 AS OK FROM DUAL
          WHERE EXISTS (SELECT 1 FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_c AND STATUS = 'A')
             OR EXISTS (SELECT 1 FROM BCS_INWARD_EMPMST WHERE EMP_CODE = :p_c)",
        [':p_c' => $code]
    ));
}

/** A visit of the site, locked for change: {date, inTime, outTime, meetTo} or stops (404). */
function eppVlLockVisit(string $id, string $site): array
{
    $rows = multiRec(
        "SELECT TO_CHAR(ASON_DATE, 'YYYY-MM-DD') AS DT, TO_CHAR(IN_TIME, 'HH24:MI') AS IT,
                TO_CHAR(OUT_TIME, 'HH24:MI') AS OT, TRIM(MEET_TO) AS MEET_TO
           FROM BCS_VISITORS_LOG WHERE ID = TO_NUMBER(:p_id) AND SITE_CODE = :p_site FOR UPDATE",
        [':p_id' => $id, ':p_site' => $site]
    );
    if (empty($rows)) {
        eppVlFail("This visit is no longer there at your site. Please reload.", [], 404);
    }
    return [
        'date'    => (string)$rows[0]['DT'],
        'inTime'  => (string)($rows[0]['IT'] ?? ''),
        'outTime' => (string)($rows[0]['OT'] ?? ''),
        'meetTo'  => (string)($rows[0]['MEET_TO'] ?? ''),
    ];
}

/** The page data after a change: {date, rows, dates}. */
function eppVlData(string $site, string $fr, string $to, string $date): array
{
    return ['date' => $date, 'rows' => eppVlRows($site, $date), 'dates' => eppVlDates($site, $fr, $to)];
}
