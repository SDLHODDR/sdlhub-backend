<?php
/*
 * Development Portal: the List tab.
 * Request:  GET ?from=YYYY-MM-DD&to=YYYY-MM-DD&type=&status=&pointNo=
 *           pointNo given: just that point (other filters ignored, as before)
 * Response: { rows: [{ id, date, type, title, description, user, status, statusText }] }
 * A user sees their own points; administrators see everyone's.
 */

require_once __DIR__ . "/devPortalCommon.php";

try {
    [$whereSql, $binds] = devListWhere($empCode, $_GET);

    $rows = multiRec(
        "SELECT Q.ID, TO_CHAR(Q.QDATE, 'DD-Mon-YYYY') AS QDT, Q.QTYPE, Q.QLABEL, Q.STATUS,
                TRIM(Q.CHG_BY) AS CHG_BY, " . devUserNameSql('Q.CHG_BY') . " AS USER_NAME,
                (SELECT MIN(L.QDESCR) KEEP (DENSE_RANK FIRST ORDER BY L.ID)
                   FROM BCS_SUPPORT_Q_LOG L WHERE L.QID = Q.ID) AS QDESCR
           FROM BCS_SUPPORT_Q Q
          WHERE {$whereSql}
          ORDER BY Q.ID DESC",
        $binds
    );

    apiResponse(true, "List loaded.", [
        "rows" => array_map(fn($r) => [
            "id"          => (int)$r['ID'],
            "date"        => $r['QDT'],
            "type"        => $r['QTYPE'],
            "title"       => (string)$r['QLABEL'],
            "description" => (string)$r['QDESCR'],
            "user"        => $r['USER_NAME'] ?: $r['CHG_BY'],
            "status"      => $r['STATUS'],
            "statusText"  => DEV_STATUS[$r['STATUS']] ?? (string)$r['STATUS'],
        ], $rows),
    ]);
} catch (Throwable $e) {
    error_log("getDevPortalList: " . $e->getMessage());
    apiResponse(false, "Unable to load the list.", null, 500);
}
