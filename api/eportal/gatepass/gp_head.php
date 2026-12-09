<?php
// Shared start-up (session, $data, $empCode, label maps)
require_once __DIR__ . "/../common/moduleHead.php";

/* Status of the Outdoor Duty task itself (used by getTable.php) */
$statusAuthColorMap = [
    'O' => 'warning',
    'C' => 'success',
    'X' => 'danger',
];

$statusAuthTextMap = [
    'O' => 'Open',
    'C' => 'Close',
    'X' => 'Cancel',
];

/*
 * Rich-text (SDLtextEditor) HTML cleaned for storing and mailing: simple formatting tags,
 * plus the formatting part of inline styles (bold, italic, underline, colour, size,
 * alignment) and <font size/color/face>. Everything else is removed: scripts, links,
 * event handlers, classes, url() / expression() styles.
 * Same rules as src/shared/utils/safeHtml.js (display side).
 */
const GP_HTML_TAGS = ['b', 'strong', 'i', 'em', 'u', 's', 'strike', 'del', 'p', 'div', 'span', 'br', 'ul', 'ol', 'li',
    'h1', 'h2', 'h3', 'pre', 'code', 'blockquote', 'font', 'sub', 'sup'];
const GP_STYLE_PROPS = ['font-weight', 'font-style', 'text-decoration', 'text-decoration-line', 'text-align',
    'color', 'background-color', 'font-size'];

function gpCleanStyle(string $style): string
{
    $keep = [];
    foreach (explode(';', $style) as $decl) {
        if (strpos($decl, ':') === false) continue;
        [$prop, $val] = array_map('trim', explode(':', $decl, 2));
        $prop = strtolower($prop);
        if (!in_array($prop, GP_STYLE_PROPS, true)) continue;
        // plain values only: words, numbers, units, #hex, rgb()/rgba()
        if (!preg_match('/^(#[0-9a-f]{3,8}|rgba?\([0-9.,\s%]+\)|[a-z0-9.\s%-]+)$/i', $val)) continue;
        $keep[] = $prop . ': ' . $val;
    }
    return implode('; ', $keep);
}

function gpCleanNode(DOMNode $node): void
{
    for ($child = $node->firstChild; $child !== null; $child = $next) {
        $next = $child->nextSibling;
        if ($child instanceof DOMComment) {
            $node->removeChild($child);
            continue;
        }
        if (!($child instanceof DOMElement)) continue;

        $tag = strtolower($child->tagName);
        if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'template', 'noscript'], true)) {
            $node->removeChild($child);
            continue;
        }
        gpCleanNode($child);

        if (!in_array($tag, GP_HTML_TAGS, true)) {
            while ($child->firstChild) {           // keep the text, drop the tag
                $node->insertBefore($child->firstChild, $child);
            }
            $node->removeChild($child);
            continue;
        }

        $style = gpCleanStyle((string)$child->getAttribute('style'));
        $font = [];
        if ($tag === 'font') {
            foreach (['size' => '/^[1-7]$/', 'color' => '/^(#[0-9a-f]{3,8}|[a-z]+)$/i', 'face' => '/^[a-z0-9 ,\'"-]+$/i'] as $a => $re) {
                $v = trim((string)$child->getAttribute($a));
                if ($v !== '' && preg_match($re, $v)) $font[$a] = $v;
            }
        }
        while ($child->attributes->length) {
            $child->removeAttribute($child->attributes->item(0)->name);
        }
        if ($style !== '') $child->setAttribute('style', $style);
        foreach ($font as $a => $v) $child->setAttribute($a, $v);
    }
}

function gpCleanHtml(string $html): string
{
    if (trim($html) === '') return '';
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="gp-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('gp-root');
    if (!$root) return '';
    gpCleanNode($root);
    $out = '';
    foreach ($root->childNodes as $n) {
        $out .= $doc->saveHTML($n);
    }
    $out = trim($out);
    return gpHtmlText($out) === '' ? '' : $out;   // formatting with no text = empty
}

/* The visible text of stored rich-text HTML. */
function gpHtmlText(string $html): string
{
    $text = html_entity_decode(strip_tags(preg_replace('#<(br|/p|/div|/li)\b[^>]*>#i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(str_replace("\xC2\xA0", ' ', $text));
}

/* One Outdoor Duty request, or [] when the id is unknown. */
function gpRequest($id): array
{
    return singRec("SELECT * FROM EPT_EMPLOYEE_GPASS WHERE ID = :id", [':id' => (string)$id]);
}

/* The employee's reporting manager (organogram parent when HR has none set). */
function gpManagerOf($empCode): string
{
    $row = singRec("SELECT hr_get_emp_mgr(:emp_code, SYSDATE) EMP_CODE FROM DUAL", [':emp_code' => (string)$empCode]);
    return (string)(!empty($row['EMP_CODE']) ? $row['EMP_CODE'] : findParentOrgEmp($empCode));
}

/* Official e-mail address of an employee ('' when none). */
function gpOfficeEmail($empCode): string
{
    $row = singRec("SELECT EMAIL_ID_OFF FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :emp_code", [':emp_code' => (string)$empCode]);
    return (string)($row['EMAIL_ID_OFF'] ?? '');
}

/*
 * Outdoor Duty flow (task ids in EPT_USER_TASKS, TRAN_CODE = request ID):
 *   1. employee sends the request          -> 349 for the manager (approve / reject)
 *   2. manager approves                     -> 22 for the employee (post meeting remarks)
 *   3. employee submits post meeting remarks -> 21 for the approver (review), mailed
 *   4. approver opens it and "Mark as Read" -> 21 closed (read = closed 21, AUTH_ON = read on)
 *   5. employee "Close Task"                -> 22 closed (only after step 4)
 */
const GP_TASK_APPROVE = '349';
const GP_TASK_POST_REMARKS = '22';
const GP_TASK_REVIEW = '21';

/* Inserts one open task; returns its ID (executeQry marks the transaction failed on error). */
function gpInsertTask(string $taskId, array $gpass, string $createdBy, ?string $forEmp, string $desc)
{
    return executeQry("
        INSERT INTO EPT_USER_TASKS (ID, TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, AUTH_BY, AUTH_ON, REMARKS,
            TRAN_CODE, REF_TASK_ID, TASK_TYPE, UDF_1, TRAN_DESC, SITE_CODE, EMP_CODE_FOR, CHG_ON, UDF_2, TASK_GRP_DESC, IP_ADDR)
        VALUES (NULL, :task_id, SYSDATE, :created_by, SYSDATE + 2, 'O', NULL, NULL, NULL,
            :tran_code, NULL, 'A', NULL, :tran_desc, :site_code, :emp_code_for, SYSDATE, NULL, :emp_name, NULL)
        RETURNING ID INTO :newId", 'newId', '', [
        ':task_id'      => $taskId,
        ':created_by'   => $createdBy,
        ':tran_code'    => (string)$gpass['ID'],
        ':tran_desc'    => $desc,
        ':site_code'    => (string)($_SESSION['eptSiteCode'] ?? ''),
        ':emp_code_for' => $forEmp,
        ':emp_name'     => getEmpInfoByCode($gpass['EMP_CODE']),
    ]);
}

/* Number of open tasks of one kind for a request. */
function gpOpenTaskCount(string $taskId, $requestId): int
{
    $row = singRec("SELECT COUNT(*) CNT FROM EPT_USER_TASKS WHERE TASK_ID = :task_id AND TRAN_CODE = :id AND STATUS = 'O'",
        [':task_id' => $taskId, ':id' => (string)$requestId]);
    return (int)($row['CNT'] ?? 0);
}

/* Step 1: the manager's approval task. Returns its ID. */
function gpCreateAuthTask(array $gpass, string $manager, string $empCode)
{
    return gpInsertTask(GP_TASK_APPROVE, $gpass, $empCode, $manager, 'Outdoor DATED ' . $gpass['GPASS_DATE']);
}

/* Step 2: the employee's post meeting remarks task (once per request). */
function gpCreatePostRemarksTask(array $gpass, string $approver)
{
    if (gpOpenTaskCount(GP_TASK_POST_REMARKS, $gpass['ID']) > 0) {
        return true;
    }
    return gpInsertTask(GP_TASK_POST_REMARKS, $gpass, $approver, (string)$gpass['EMP_CODE'],
        'Outdoor DATED ' . $gpass['GPASS_DATE'] . ' Post Meeting Remarks');
}

/* Step 3: the approver's review task for the submitted post meeting remarks (once). */
function gpCreateReviewTask(array $gpass, string $reviewer, string $createdBy)
{
    if ($reviewer === '' || gpOpenTaskCount(GP_TASK_REVIEW, $gpass['ID']) > 0) {
        return true;
    }
    return gpInsertTask(GP_TASK_REVIEW, $gpass, $createdBy, $reviewer, 'Review Outdoor Duty Post Remarks');
}

/* Mail to the manager about an Outdoor Duty request; $extraRows: label => text (escaped here). */
function gpMailManager(array $gpass, string $manager, string $empCode, string $intro, array $extraRows = [], string $status = 'Pending Approval')
{
    global $decodeOT;
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

    $rows = [
        'Employee'     => getEmpInfoByCode($gpass['EMP_CODE']),
        'Outdoor Date' => $gpass['GPASS_DATE'],
        'Out Type'     => $decodeOT[$gpass['OUT_TYPE']] ?? $gpass['OUT_TYPE'],
        'Remarks'      => $gpass['REMARKS'],
    ] + $extraRows;

    $body = $intro . '<br><br>';
    foreach ($rows as $label => $value) {
        // Post OD Document is a built link; Post OD Remarks is HTML already cleaned by gpCleanHtml().
        $raw = in_array($label, ['Post OD Document', 'Post OD Remarks'], true);
        $body .= '<b>' . $h($label) . ' :</b> ' . ($raw ? $value : $h($value)) . '<br><br>';
    }
    if ($status !== '') {
        $body .= '<b>Status :</b> <b>' . $h($status) . '</b><br><br>';
    }
    $body .= '<br>Regards<br>Admin';

    return queueEportalMail(
        'Outdoor Duty Request Of ' . getEmpInfoByCode($gpass['EMP_CODE']) . ' dated ' . $gpass['GPASS_DATE'],
        $body,
        gpOfficeEmail($manager),
        'attendance@sdlindia.com',
        'Outdoor Duty',
        $empCode
    );
}
