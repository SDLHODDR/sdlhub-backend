<?php
/*
 * Outdoor Duty: opens one file attached to the Post Meeting Remarks.
 *
 * GET ?id=<EPT_EMPLOYEE_GPASS.ID>&n=<position in POST_REMARKS_DOC, from 0>
 *
 * The files are under HRMS_DOC_ROOT, outside the web root, so they are streamed from here.
 * Who may open them: gp_access.php. Also linked from the mail to the manager (gp_save.php).
 */

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/path.php";

function viewAttachmentFail(int $code, string $message): void
{
    http_response_code($code);
    header("Content-Type: text/plain; charset=UTF-8");
    exit($message);
}

if (empty($_SESSION["emp_code"])) {
    viewAttachmentFail(401, "Please log in to SDL Hub, then open this link again.");
}
$empCode = (string)$_SESSION["emp_code"];
session_write_close();

$id = (string)($_GET["id"] ?? "");
$n  = (string)($_GET["n"] ?? "0");
if (!preg_match('/^\d{1,15}$/', $id) || !preg_match('/^\d$/', $n)) {
    viewAttachmentFail(400, "The attachment link is not valid.");
}

$sql___func___con = db_eportal();
require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/gp_access.php";

// Same answer for "no such request" and "not yours".
$gp = gpViewableRequest($id, $empCode);
if (!$gp) {
    viewAttachmentFail(404, "Attachment not found.");
}

// singRec() HTML-encodes values. Several paths are separated by "|" (gp_save.php).
$docs = html_entity_decode((string)($gp["POST_REMARKS_DOC"] ?? ""), ENT_QUOTES | ENT_HTML5, "UTF-8");
$file = basename(trim(explode("|", $docs)[(int)$n] ?? ""));
if ($file === "") {
    viewAttachmentFail(404, "Attachment not found.");
}

$base = realpath(hrmsDocPath(GATEPASS_DOCS_DIR));
$full = $base ? realpath($base . "/" . $file) : false;
if ($full === false || strpos($full, $base . "/") !== 0 || !is_file($full)) {
    error_log("viewAttachment: " . $file . " of outdoor duty " . $id . " is not on this server");
    viewAttachmentFail(404, "This attachment could not be found on the server.");
}

// PDF, pictures and videos open in the browser; everything else is downloaded.
$mime = mime_content_type($full) ?: "application/octet-stream";
$inline = $mime === "application/pdf" || in_array($mime, ["image/jpeg", "image/png"], true) || strpos($mime, "video/") === 0;
$name = preg_replace('/^gatepass_[0-9a-f]{16}_/', "", $file);

header("Content-Type: " . $mime);
header("Content-Length: " . filesize($full));
header("Content-Disposition: " . ($inline ? "inline" : "attachment") . '; filename="' . str_replace(['"', "\\"], "", $name) . '"');
header("Cache-Control: private, no-store");
header("X-Content-Type-Options: nosniff");
readfile($full);
exit;
