<?php
/*
 * The birthday person reacts to a wish they received (header cake popup):
 *
 *   POST { "id": 2680, "action": "like" }                      like the wish
 *   POST { "id": 2680, "action": "unlike" }                    take the like back
 *   POST { "id": 2680, "action": "thank", "message": "Thank you!" }   reply once
 *
 * Only the employee the wish was for, and only while the wishes are shown to them
 * (birthdayRules.php: from the birthday for WISH_SHOW_DAYS days).
 * The colleague who sent the wish gets a header notification for the first like
 * (BW_LIKE) and for the reply (BW_THANKS). The text is shown in parts by
 * parseBirthdayLike() / parseBirthdayThanks() in the frontend's notificationText.js:
 * keep the wording here and there the same.
 *
 * Needs columns LIKED, LIKED_ON, REPLY_MSG, REPLY_ON:
 * sql/eportal/2026-12-19_user_messages_like_reply.sql
 * Response data: { id, liked, reply, reply_on }
 */

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/validateCsrf.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/../../config/emp_func.php";   // getEmpInfoByCode()
require_once __DIR__ . "/birthdayRules.php";

header("Content-Type: application/json");

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    apiResponse(false, "Invalid request method", null, 405);
}

$empCode = $_SESSION["emp_code"] ?? null;
if (!$empCode) {
    apiResponse(false, "Unauthorized Access", null, 401);
}
session_write_close();

const WISH_REPLY_MAX_CHARS = 500; // REPLY_MSG is NVARCHAR2(500)

$input = json_decode(file_get_contents("php://input"), true) ?: [];
$wishId = trim((string)($input["id"] ?? ""));
$action = trim((string)($input["action"] ?? ""));
$reply = trim((string)($input["message"] ?? ""));

if (!ctype_digit($wishId)) {
    apiResponse(false, "Invalid wish.", null, 400);
}
if (!in_array($action, ["like", "unlike", "thank"], true)) {
    apiResponse(false, "Invalid action.", null, 400);
}
if ($action === "thank") {
    if ($reply === "") {
        apiResponse(false, "Please write your reply.", ["field" => "message"], 422);
    }
    if (mb_strlen($reply, "UTF-8") > WISH_REPLY_MAX_CHARS) {
        apiResponse(false, "The reply can be up to " . WISH_REPLY_MAX_CHARS . " characters.", ["field" => "message"], 422);
    }
}

/* Runs one statement on the shared connection, without committing. Returns the statement or throws. */
function bwExec(string $sql, array $binds)
{
    global $sql___func___con;
    $st = @oci_parse($sql___func___con, $sql);
    if (!$st) {
        throw new RuntimeException(oci_error($sql___func___con)["message"] ?? "Parse failed");
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($st, $name, $binds[$name], -1);
    }
    if (!@oci_execute($st, OCI_NO_AUTO_COMMIT)) {
        $err = oci_error($st);
        throw new RuntimeException(($err["code"] ?? "") . ": " . ($err["message"] ?? "Execute failed"), (int)($err["code"] ?? 0));
    }
    return $st;
}

/* Plain text of a stored value, for the notification (no HTML escaping, one line). */
function bwPlain($value): string
{
    // singRec() (getEmpInfoByCode) HTML-escapes values: undo it, the notification is plain text.
    $text = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/\s+/u', ' ', $text));
}

try {
    // The wish, locked, only when it is for the logged-in employee and still shown to them.
    $st = bwExec("
        SELECT M.ID, M.CREATED_BY, M.MESSAGE, M.LIKED, TO_CHAR(M.LIKED_ON, 'YYYY-MM-DD') LIKED_ON, M.REPLY_MSG
          FROM EPT_USER_MESSAGES M
          JOIN EPT_BCS_EMPLOYEE ME ON ME.EMP_CODE = M.CREATED_FOR
         WHERE M.ID = :id
           AND M.CREATED_FOR = :emp_code
           AND TRUNC(SYSDATE) - " . lastBirthdaySql("ME.BIRTH_DATE") . " BETWEEN 0 AND " . WISH_SHOW_DAYS . "
           AND M.CREATED_ON >= " . lastBirthdaySql("ME.BIRTH_DATE") . " - " . WISH_ADVANCE_DAYS . "
           FOR UPDATE OF M.LIKED", [":id" => $wishId, ":emp_code" => (string)$empCode]);
    $wish = oci_fetch_assoc($st) ?: [];
    oci_free_statement($st);

    if (!$wish) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This wish can no longer be answered.", null, 404);
    }

    $me = bwPlain(getEmpInfoByCode($empCode));
    $wishText = bwPlain($wish["MESSAGE"] ?? "");
    $liked = ($wish["LIKED"] ?? "") === "Y";
    $replyText = dbTextDecode($wish["REPLY_MSG"] ?? "");   // emojis saved as codes
    $notify = null; // [type, text] for the colleague

    if ($action === "like" || $action === "unlike") {
        $liked = $action === "like";
        bwExec("UPDATE EPT_USER_MESSAGES
                   SET LIKED = :liked, LIKED_ON = CASE WHEN :liked2 = 'Y' THEN NVL(LIKED_ON, SYSDATE) ELSE LIKED_ON END
                 WHERE ID = :id", [":liked" => $liked ? "Y" : "N", ":liked2" => $liked ? "Y" : "N", ":id" => $wishId]);
        // Told once: liking again after taking it back does not notify again.
        if ($liked && empty($wish["LIKED_ON"])) {
            $notify = ["BW_LIKE", "Birthday wish liked: {$me} liked your birthday wish. Your wish: {$wishText}"];
        }
    } else {
        if ($replyText !== "") {
            oci_rollback($sql___func___con);
            apiResponse(false, "You have already thanked this colleague.", null, 409);
        }
        // Live's character set (Windows-1252) saves emojis as "¿": keep them as codes (birthdayWishes.php decodes).
        $stored = dbNotificationText($reply, 100000);
        if (mb_strlen($stored, "UTF-8") > WISH_REPLY_MAX_CHARS) {
            oci_rollback($sql___func___con);
            apiResponse(false, "The reply is too long with its emojis. Please shorten it.", ["field" => "message"], 422);
        }
        bwExec("UPDATE EPT_USER_MESSAGES SET REPLY_MSG = :reply, REPLY_ON = SYSDATE WHERE ID = :id",
            [":reply" => $stored, ":id" => $wishId]);
        $replyText = $reply;
        $notify = ["BW_THANKS", "Birthday thanks: {$me} replied to your birthday wish: " . bwPlain($reply) . " | Your wish: {$wishText}"];
    }

    $sender = trim((string)$wish["CREATED_BY"]);
    if ($notify && $sender !== "" && $sender !== trim((string)$empCode)) {
        bwExec("
            INSERT INTO EPT_NOTIFICATION (ID, EMP_CODE, ASON_DATE, ATTN_TYPE, DESCR, VIEWED_ON)
            VALUES (NULL, :emp_code, SYSDATE, :attn_type, :descr, NULL)", [
            ":emp_code"  => $sender,
            ":attn_type" => $notify[0],                         // the column holds 10 characters
            ":descr"     => dbNotificationText($notify[1]), // emojis kept as codes: see dbNotificationText()
        ]);
    }

    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException("Commit failed");
    }

    $messages = ["like" => "Liked.", "unlike" => "Like removed.", "thank" => "Your thanks has been sent!"];
    apiResponse(true, $messages[$action], [
        "id"    => $wishId,
        "liked" => $liked,
        "reply" => $replyText,
    ]);
} catch (Throwable $e) {
    @oci_rollback($sql___func___con);
    if ($e->getCode() === 904) {
        // Columns not added yet (sql/eportal/2026-12-19_user_messages_like_reply.sql)
        apiResponse(false, "Likes and replies are not available yet.", null, 409);
    }
    logOracleError(["message" => $e->getMessage(), "file" => $e->getFile(), "line" => $e->getLine()], "birthdayWishReact.php");
    apiResponse(false, "Unable to save your reaction.", null, 500);
} finally {
    if ($sql___func___con) {
        oci_close($sql___func___con);
    }
}
