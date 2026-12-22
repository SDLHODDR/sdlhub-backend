<?php
/*
 * Maintenance > Birthday & Anniversary Greetings (EPT_BDAY_GREETING, EPT_BDAY_GREETING_SEEN).
 * The popup an employee sees on their birthday or work anniversary (birthday/myGreeting.php).
 * Kinds (greetingType): B = Birthday, W = Work anniversary.
 *
 * GET  -> { rows (each with greetingType), today: { B: {...}, W: {...} }, defaults: { B, W } }
 *         today.<kind>: { inUse: { id, title } | null, people: [{ empCode, name, dept, years, seenOn }] }
 *         inUse null = no greeting covers today: the built-in default is shown.
 * POST { id?, greetingType, title, message (editor HTML), signedBy, showFrom, showTo (YYYY-MM-DD), status: A|C }
 *      Active greetings of a kind may not overlap (one greeting per kind and day).
 * POST { action: 'delete', id } -> delete; refused once someone has thanked on it (close it instead).
 */
require_once __DIR__ . "/mastersCommon.php";
require_once __DIR__ . "/../common/richText.php";
require_once __DIR__ . "/../common/birthdayGreeting.php";
header('Content-Type: application/json');

mastersRequireMenu('eportal/birthday-greetings', $empCode);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $rows = multiRec("
            SELECT G.ID, G.GREETING_TYPE, G.TITLE, G.MESSAGE, G.SIGNED_BY, G.STATUS,
                   TO_CHAR(G.SHOW_FROM, 'YYYY-MM-DD') AS SHOW_FROM,
                   TO_CHAR(G.SHOW_TO, 'YYYY-MM-DD') AS SHOW_TO,
                   CASE WHEN G.STATUS <> 'A' THEN 'CLOSED'
                        WHEN TRUNC(SYSDATE) < G.SHOW_FROM THEN 'SCHEDULED'
                        WHEN TRUNC(SYSDATE) > G.SHOW_TO THEN 'ENDED'
                        ELSE 'LIVE' END AS STATE,
                   (SELECT COUNT(*) FROM EPT_BDAY_GREETING_SEEN S WHERE S.GREETING_ID = G.ID) AS SEEN_COUNT,
                   (SELECT TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) FROM EPT_BCS_EMPLOYEE E WHERE E.EMP_CODE = G.CREATED_BY) AS CREATED_NAME,
                   G.CREATED_BY,
                   TO_CHAR(G.CREATED_ON, 'DD-Mon-YYYY HH24:MI') AS CREATED_ON
              FROM EPT_BDAY_GREETING G
             ORDER BY G.SHOW_FROM DESC, G.ID DESC") ?: [];

        // Today's birthdays / work anniversaries and whether they have thanked
        $today = [];
        foreach (array_keys(BDG_TYPES) as $type) {
            $people = multiRec("
                SELECT E.EMP_CODE, E.EMP_FNAME, E.EMP_LNAME, " . bdgYearsSql('E') . " AS YEARS,
                       (SELECT MAX(D.DEPT_DESC) FROM EPT_HR_EMP_OFFICE_DET O
                          JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = O.DEPT_ID
                         WHERE O.EMP_CODE = E.EMP_CODE
                           AND O.EFFEC_FROM = (SELECT MAX(O2.EFFEC_FROM) FROM EPT_HR_EMP_OFFICE_DET O2
                                                WHERE O2.EMP_CODE = O.EMP_CODE AND O2.EFFEC_FROM <= SYSDATE)) AS DEPT_DESC,
                       (SELECT TO_CHAR(MAX(S.SEEN_ON), 'HH24:MI') FROM EPT_BDAY_GREETING_SEEN S
                         WHERE S.EMP_CODE = E.EMP_CODE AND S.GREETING_TYPE = :typ AND S.BDAY_DATE = TRUNC(SYSDATE)) AS SEEN_ON
                  FROM EPT_BCS_EMPLOYEE E
                 WHERE E.STATUS = 'A' AND " . bdgIsTodaySql($type, 'E') . "
                 ORDER BY E.EMP_FNAME, E.EMP_LNAME", [':typ' => $type]) ?: [];
            $inUse = bdgTodayGreeting($type);
            $today[$type] = [
                'inUse'  => $inUse['ID'] ? ['id' => $inUse['ID'], 'title' => $inUse['TITLE']] : null,
                'people' => array_map(fn($p) => [
                    'empCode' => $p['EMP_CODE'],
                    'name'    => bdgNames($p['EMP_FNAME'], $p['EMP_LNAME'])[1],
                    'dept'    => (string)$p['DEPT_DESC'],
                    'years'   => $type === BDG_ANNIVERSARY ? (int)$p['YEARS'] : null,
                    'seenOn'  => $p['SEEN_ON'],
                ], $people),
            ];
        }

        apiResponse(true, "Birthday greetings loaded.", [
            'rows' => array_map(fn($r) => [
                'id'           => $r['ID'],
                'greetingType' => $r['GREETING_TYPE'],
                'title'     => (string)$r['TITLE'],
                'message'   => (string)$r['MESSAGE'],
                'signedBy'  => (string)$r['SIGNED_BY'],
                'showFrom'  => $r['SHOW_FROM'],
                'showTo'    => $r['SHOW_TO'],
                'status'    => $r['STATUS'],
                'state'     => $r['STATE'],
                'seenCount' => (int)$r['SEEN_COUNT'],
                'createdBy' => ucwords(mb_strtolower(trim((string)$r['CREATED_NAME']))) ?: $r['CREATED_BY'],
                'createdOn' => $r['CREATED_ON'],
            ], $rows),
            'today'    => $today,
            'defaults' => array_map(fn($d) => ['title' => $d['TITLE'], 'message' => $d['MESSAGE'], 'signedBy' => $d['SIGNED_BY']], BDG_DEFAULTS),
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        apiResponse(false, "Invalid request method.", null, 405);
    }

    if (($data['action'] ?? '') === 'delete') {
        $id = trim((string)($data['id'] ?? ''));
        if (!ctype_digit($id)) {
            apiResponse(false, "Invalid greeting.", null, 422);
        }
        $row = singRec("
            SELECT G.ID, (SELECT COUNT(*) FROM EPT_BDAY_GREETING_SEEN S WHERE S.GREETING_ID = G.ID) AS SEEN
              FROM EPT_BDAY_GREETING G WHERE G.ID = :id", [':id' => $id]);
        if (empty($row['ID'])) {
            apiResponse(false, "This greeting no longer exists.", null, 404);
        }
        if ((int)$row['SEEN'] > 0) {
            apiResponse(false, "This greeting has already been thanked by {$row['SEEN']} employee(s), so it cannot be deleted. Edit it and set the status to Closed instead.", null, 409);
        }
        startQry();
        // The check again in the statement: a "Thank you!" in between keeps it.
        executeQry("
            DELETE FROM EPT_BDAY_GREETING G
             WHERE G.ID = :id
               AND NOT EXISTS (SELECT 1 FROM EPT_BDAY_GREETING_SEEN S WHERE S.GREETING_ID = G.ID)", '', '', [':id' => $id]);
        if (!endQry()) {
            apiResponse(false, "Unable to delete the greeting. Please try again.", null, 500);
        }
        apiResponse(true, "Greeting deleted.");
    }

    $id       = trim((string)($data['id'] ?? ''));
    $type     = (string)($data['greetingType'] ?? BDG_BIRTHDAY);
    $title    = trim((string)($data['title'] ?? ''));
    $message  = gpCleanHtml((string)($data['message'] ?? ''));   // simple formatting only
    $signedBy = trim((string)($data['signedBy'] ?? ''));
    $showFrom = trim((string)($data['showFrom'] ?? ''));
    $showTo   = trim((string)($data['showTo'] ?? ''));
    $status   = (string)($data['status'] ?? 'A');

    $errors = [];
    if ($id !== '' && !ctype_digit($id)) $errors['id'] = "Invalid greeting.";
    if (!isset(BDG_TYPES[$type])) $errors['greetingType'] = "Select the kind of greeting.";
    if ($title === '') $errors['title'] = "Enter the title.";
    elseif (mastersTooLong($title, 200)) $errors['title'] = "Title can be at most 200 characters.";
    if ($message === '') $errors['message'] = "Enter the message.";
    elseif (mastersTooLong($message, 4000)) $errors['message'] = "Message is too long with its formatting (at most 4000 characters). Shorten it or remove some formatting.";
    if (mastersTooLong($signedBy, 100)) $errors['signedBy'] = "Signature can be at most 100 characters.";
    if (!mastersIsDate($showFrom)) $errors['showFrom'] = "Select the first date it is used.";
    if (!mastersIsDate($showTo)) $errors['showTo'] = "Select the last date it is used.";
    elseif (empty($errors['showFrom']) && $showTo < $showFrom) $errors['showTo'] = "Must be on or after the From date.";
    if (!in_array($status, ['A', 'C'], true)) $errors['status'] = "Select the status.";

    $old = null;
    if ($id !== '' && empty($errors['id'])) {
        $old = singRec("SELECT ID FROM EPT_BDAY_GREETING WHERE ID = :id", [':id' => $id]);
        if (empty($old['ID'])) {
            apiResponse(false, "This greeting no longer exists.", null, 404);
        }
    }

    // One greeting per day: an active one may not overlap another active one.
    if (!$errors && $status === 'A') {
        $clash = singRec("
            SELECT TITLE, TO_CHAR(SHOW_FROM, 'DD-Mon-YYYY') AS FR, TO_CHAR(SHOW_TO, 'DD-Mon-YYYY') AS TT FROM (
                SELECT G.TITLE, G.SHOW_FROM, G.SHOW_TO
                  FROM EPT_BDAY_GREETING G
                 WHERE G.STATUS = 'A'
                   AND G.GREETING_TYPE = :typ
                   AND G.ID <> NVL(:id, -1)
                   AND G.SHOW_FROM <= TO_DATE(:todt, 'YYYY-MM-DD')
                   AND G.SHOW_TO >= TO_DATE(:fr, 'YYYY-MM-DD')
                 ORDER BY G.SHOW_FROM)
             WHERE ROWNUM = 1", [':id' => $id !== '' ? $id : null, ':typ' => $type, ':fr' => $showFrom, ':todt' => $showTo]);
        if (!empty($clash['FR'])) {
            $clash = plainRec($clash);
            $errors['showFrom'] = "Overlaps “{$clash['TITLE']}” ({$clash['FR']} to {$clash['TT']}). Change the dates or close that greeting.";
        }
    }
    if ($errors) {
        apiResponse(false, "Please correct the highlighted fields.", null, 422, $errors);
    }

    $binds = [
        ':typ'   => $type,
        ':title' => $title,
        ':msg'   => $message,
        ':sign'  => $signedBy !== '' ? $signedBy : null,
        ':fr'    => $showFrom,
        ':todt'  => $showTo,
        ':st'    => $status,
        ':chgby' => $empCode,
    ];

    startQry();
    if ($old) {
        executeQry("
            UPDATE EPT_BDAY_GREETING
               SET GREETING_TYPE = :typ, TITLE = :title, MESSAGE = :msg, SIGNED_BY = :sign,
                   SHOW_FROM = TO_DATE(:fr, 'YYYY-MM-DD'), SHOW_TO = TO_DATE(:todt, 'YYYY-MM-DD'),
                   STATUS = :st, CHG_BY = :chgby, CHG_ON = SYSDATE
             WHERE ID = :id", '', '', $binds + [':id' => $id]);
    } else {
        executeQry("
            INSERT INTO EPT_BDAY_GREETING (GREETING_TYPE, TITLE, MESSAGE, SIGNED_BY, SHOW_FROM, SHOW_TO, STATUS, CREATED_BY, CREATED_ON)
            VALUES (:typ, :title, :msg, :sign, TO_DATE(:fr, 'YYYY-MM-DD'), TO_DATE(:todt, 'YYYY-MM-DD'), :st, :chgby, SYSDATE)",
            '', '', $binds);
    }
    if (!endQry()) {
        apiResponse(false, "Unable to save the greeting. Please try again.", null, 500);
    }
    apiResponse(true, $old ? "Greeting updated." : "Greeting saved.");
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'birthdayGreetings.php');
    apiResponse(false, "Unable to process the request.", null, 500);
}
