<?php
/*
 * My Documents: opens one of the signed-in employee's documents (HR_EMP_DOCS).
 *
 * GET ?id=<HR_EMP_DOCS.ID>
 *
 * Only the employee's own documents. DOC_PATH is relative, e.g.
 * input/emp_docs/Relieving_Letter_231.pdf or input/emp_docs/05510/05510_PAN.pdf.
 *  1. Documents generated / uploaded through SDL Hub are on this server under
 *     HRMS_DOC_ROOT: streamed from there.
 *  2. Older ones are on the legacy HRMS server under the same relative path:
 *     fetched from there and passed through (the browser never sees that URL).
 *  3. Not on either server (e.g. the FY 22-23 bulk increment letters, whose
 *     files were never kept with HRMS): a short "not available" page instead of
 *     a raw 404, so the preview pane says what happened.
 */

require_once __DIR__ . "/../config/session.php";
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/path.php";

$sql___func___con = db_eportal();
require_once __DIR__ . "/../config/functions.php";

function notAvailable($status, $title, $text)
{
    http_response_code($status);
    header("Content-Type: text/html; charset=utf-8");
    $t = htmlspecialchars($title, ENT_QUOTES);
    $x = htmlspecialchars($text, ENT_QUOTES);
    echo <<<HTML
<!doctype html><html><head><meta charset="utf-8"><title>{$t}</title>
<style>
  body{margin:0;height:100vh;display:flex;align-items:center;justify-content:center;
       font-family:Nunito,system-ui,-apple-system,"Segoe UI",sans-serif;background:#fafbfc;color:#374151}
  .box{text-align:center;max-width:420px;padding:24px}
  .ic{width:56px;height:56px;border-radius:50%;background:#fff3e6;color:#d9630b;display:inline-flex;
      align-items:center;justify-content:center;font-size:28px;font-weight:700;margin-bottom:12px}
  h1{font-size:18px;margin:0 0 6px;color:#1f2937} p{margin:0;font-size:14px;line-height:1.5;color:#6b7280}
</style></head><body><div class="box"><div class="ic">!</div><h1>{$t}</h1><p>{$x}</p></div></body></html>
HTML;
    exit;
}

if (empty($_SESSION["emp_code"])) {
    notAvailable(401, "Session expired", "Please sign in again to view your documents.");
}
$empCode = (string)$_SESSION["emp_code"];
session_write_close();

$id = trim((string)($_GET["id"] ?? ""));
if (!preg_match('/^\d+$/', $id)) {
    notAvailable(400, "Invalid document", "The document link is not valid.");
}

/* ---------- The document, only if it is this employee's ---------- */

$doc = singRec("
    SELECT HED.DOC_PATH
    FROM EPT_HR_EMP_DOCS HED
    WHERE HED.ID = :id
      AND HED.EMP_ID = (SELECT ID FROM EPT_HR_EMPLOYEE_INFO WHERE EMP_CODE = :emp)
", [":id" => $id, ":emp" => $empCode]);

// singRec() HTML-encodes values; DOC_PATH is a plain path.
$path = trim(html_entity_decode((string)($doc["DOC_PATH"] ?? ""), ENT_QUOTES, "UTF-8"));
if ($path === "") {
    notAvailable(404, "Document not found", "This document is not in your documents list.");
}

// Only files under input/emp_docs (sub-folders allowed), plain names, no "..".
$prefix = EMP_DOCS_DIR . "/";
$rel = substr(ltrim($path, "/"), strlen($prefix));
if (strpos(ltrim($path, "/"), $prefix) !== 0 || $rel === "" || strpos($rel, "..") !== false
    || !preg_match('#^[A-Za-z0-9 _.()/-]+$#', $rel)) {
    notAvailable(400, "Invalid document", "The document path is not valid.");
}

$fileName = basename($rel);

/* ---------- 1. On this server ---------- */

$base = realpath(hrmsDocPath(EMP_DOCS_DIR));
$full = $base ? realpath($base . "/" . $rel) : false;

if ($full !== false && strpos($full, $base . "/") === 0 && is_file($full)) {
    header("Content-Type: " . (mime_content_type($full) ?: "application/octet-stream"));
    header("Content-Length: " . filesize($full));
    header('Content-Disposition: inline; filename="' . $fileName . '"');
    header("Cache-Control: private, no-store");
    readfile($full);
    exit;
}

/* ---------- 2. On the legacy HRMS server ---------- */

$url = HRMS_LEGACY_DOC_URL . $prefix . implode("/", array_map("rawurlencode", explode("/", $rel)));

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_TIMEOUT        => 30,
]);
$body = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
$err  = curl_error($ch);
curl_close($ch);

if ($body !== false && $code === 200 && stripos($type, "text/html") === false) {
    header("Content-Type: " . ($type ?: "application/octet-stream"));
    header("Content-Length: " . strlen($body));
    header('Content-Disposition: inline; filename="' . $fileName . '"');
    header("Cache-Control: private, no-store");
    echo $body;
    exit;
}

/* ---------- 3. Nowhere ---------- */

error_log("viewMyDocument: {$path} not found here or on legacy HRMS (HTTP {$code}" . ($err ? ", {$err}" : "") . ")");
notAvailable(404, "Document not available",
    "The file for this document could not be found on the server. Please contact HR for a copy.");
