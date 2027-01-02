<?php
/*
 * Birthday wishes the logged-in employee received for their latest birthday
 * (old ePortal: cake icon + "You have received birthday wishes" popup in myspace/inc/ui.php).
 *
 * GET -> { count, wishes: [ { from_code, from_name, message, sent_on, profile_image } ] }
 */

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/../../config/path.php"; // profileImageUrl()
require_once __DIR__ . "/birthdayRules.php";

header("Content-Type: application/json");

$empCode = $_SESSION["emp_code"] ?? null;

if (!$empCode) {
    apiResponse(false, "Unauthorized Access", null, 401);
}

session_write_close();

try {

    // Read directly (not multiRec) so messages come back as typed, not HTML-encoded.
    $sql = "
        SELECT
            M.ID,
            M.CREATED_BY,
            INITCAP(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS FROM_NAME,
            M.MESSAGE,
            TO_CHAR(M.CREATED_ON, 'DD-Mon-YYYY HH24:MI') AS SENT_ON,
            CASE WHEN M.READ_ON IS NULL THEN 0 ELSE 1 END AS IS_READ,
            CASE WHEN M.LIKED = 'Y' THEN 1 ELSE 0 END AS IS_LIKED,
            M.REPLY_MSG,
            TO_CHAR(M.REPLY_ON, 'DD-Mon-YYYY HH24:MI') AS REPLY_ON
        FROM EPT_USER_MESSAGES M
        LEFT JOIN EPT_BCS_EMPLOYEE E
            ON E.EMP_CODE = M.CREATED_BY
        JOIN EPT_BCS_EMPLOYEE ME
            ON ME.EMP_CODE = M.CREATED_FOR
        WHERE M.CREATED_FOR = :emp_code
          -- shown from the birthday itself (not before) for WISH_SHOW_DAYS days
          AND TRUNC(SYSDATE) - " . lastBirthdaySql("ME.BIRTH_DATE") . " BETWEEN 0 AND " . WISH_SHOW_DAYS . "
          -- wishes sent for that birthday, including the advance ones
          AND M.CREATED_ON >= " . lastBirthdaySql("ME.BIRTH_DATE") . " - " . WISH_ADVANCE_DAYS . "
        ORDER BY M.CREATED_ON DESC
    ";

    $run = function (string $query) use ($sql___func___con, $empCode) {
        $st = @oci_parse($sql___func___con, $query);
        if (!$st) {
            return [null, oci_error($sql___func___con)];
        }
        oci_bind_by_name($st, ":emp_code", $empCode);
        if (!@oci_execute($st)) {
            $err = oci_error($st);
            oci_free_statement($st);
            return [null, $err];
        }
        return [$st, null];
    };

    [$stmt, $err] = $run($sql);

    // Columns not added yet: still show the wishes.
    //  - LIKED / REPLY_MSG / REPLY_ON (sql/eportal/2026-12-19_user_messages_like_reply.sql):
    //    no likes or replies, and the popup hides those buttons (reactions = false)
    //  - READ_ON (sql/eportal/2026-12-10_user_messages_read_on.sql): all counted as unread
    $reactions = true;
    if (!$stmt && ($err['code'] ?? 0) == 904) {
        $reactions = false;
        $sql = str_replace([
            "CASE WHEN M.LIKED = 'Y' THEN 1 ELSE 0 END AS IS_LIKED,",
            "M.REPLY_MSG,",
            "TO_CHAR(M.REPLY_ON, 'DD-Mon-YYYY HH24:MI') AS REPLY_ON",
        ], ["0 AS IS_LIKED,", "NULL AS REPLY_MSG,", "NULL AS REPLY_ON"], $sql);
        [$stmt, $err] = $run($sql);
    }
    if (!$stmt && ($err['code'] ?? 0) == 904) {
        [$stmt, $err] = $run(str_replace(
            "CASE WHEN M.READ_ON IS NULL THEN 0 ELSE 1 END AS IS_READ",
            "0 AS IS_READ",
            $sql
        ));
    }

    if (!$stmt) {
        logOracleError($err, $sql);
        throw new Exception("Query failed");
    }

    $wishes = [];

    while ($row = oci_fetch_assoc($stmt)) {
        $wishes[] = [
            "id"            => $row["ID"],
            "from_code"     => $row["CREATED_BY"],
            "from_name"     => $row["FROM_NAME"] ?: $row["CREATED_BY"],
            "message"       => dbTextDecode($row["MESSAGE"] ?? ""),   // emojis saved as codes
            "sent_on"       => $row["SENT_ON"],
            "read"          => (int)($row["IS_READ"] ?? 0) === 1,
            "liked"         => (int)($row["IS_LIKED"] ?? 0) === 1,
            "reply"         => dbTextDecode($row["REPLY_MSG"] ?? ""),
            "reply_on"      => $row["REPLY_ON"] ?? "",
            "profile_image" => profileImageUrl($row["CREATED_BY"]),
        ];
    }

    oci_free_statement($stmt);

    apiResponse(true, "Birthday wishes fetched successfully", [
        "count"  => count($wishes),
        "unread" => count(array_filter($wishes, fn($w) => !$w["read"])),
        "reactions" => $reactions,   // false until the like / reply columns exist
        "wishes" => $wishes,
    ]);

} catch (Throwable $e) {

    logOracleError($e);

    apiResponse(false, "Unable to fetch birthday wishes.", null, 500);

} finally {

    if ($sql___func___con) {
        oci_close($sql___func___con);
    }
}
