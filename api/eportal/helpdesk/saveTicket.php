<?php
/*
 * Raise a helpdesk ticket.
 * Request (multipart/form-data): deskId, category, priority, title, description (HTML), documents[]
 * Response: { id, no }
 * The ticket goes to the desk's manager (bell + mail), who assigns it.
 */

require_once __DIR__ . "/hdCommon.php";

$stored = [];
try {
    $me = (string)$empCode;
    $in = !empty($_POST) ? $_POST : ($data ?? []);

    $deskId = trim((string)($in['deskId'] ?? ''));
    $category = trim((string)($in['category'] ?? ''));
    $priority = trim((string)($in['priority'] ?? ''));
    $title = hdText($in['title'] ?? '', HD_TITLE_MAX, 'title', 'title', true);
    $descr = gpCleanHtml((string)($in['description'] ?? ''));

    $errors = [];
    $desks = array_column(hdDeskOptions(), 'label', 'value');
    if ($deskId === '' || !isset($desks[$deskId])) $errors['deskId'] = "Please select the department.";
    if (!masterDataIsActiveCode(MASTER_HD_CATEGORY, $category)) $errors['category'] = "Please select the category.";
    if (!isset(HD_DUE_HOURS[$priority])) $errors['priority'] = "Please select the priority.";
    $descrText = trim(gpHtmlText($descr));
    if ($descrText === '') $errors['description'] = "Please describe the problem.";
    elseif (mb_strlen($descrText) > HD_DESCR_MAX) $errors['description'] = "Description can be at most " . HD_DESCR_MAX . " characters.";
    elseif (strlen($descr) > 4000) $errors['description'] = "Description has too much formatting. Please shorten it.";
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $files = hdUploadedFiles();
    $hours = HD_DUE_HOURS[$priority];

    startQry();
    $id = executeQry(
        "INSERT INTO EPT_HD_TICKET (ID, DESK_ID, CATEGORY, PRIORITY, TITLE, DESCR, STATUS, RAISED_BY, RAISED_DEPT, RAISED_ON, DUE_ON, REOPEN_COUNT, CHG_BY, CHG_ON)
         VALUES (NULL, :desk, :cat, :pri, :title, :descr, 'N', :me, :dept, SYSDATE, SYSDATE + :hours / 24, 0, :me, SYSDATE)
         RETURNING ID INTO :tid", 'tid', '', [
            ':desk' => $deskId, ':cat' => $category, ':pri' => $priority, ':title' => $title, ':descr' => $descr,
            ':me' => $me, ':dept' => hdEmpDept($me) ?: null, ':hours' => (string)$hours,
        ]
    );
    if (!$id) {
        endQry();
        throw new RuntimeException("ticket insert failed");
    }
    $logId = hdLog((string)$id, 'RAISE', null, 'N', '', false, $me);
    $stored = hdStoreFiles($files, (string)$id, $logId, false, $me);

    $t = hdTicket((string)$id) ?: ['ID' => $id, 'TITLE' => $title, 'MANAGER_CODE' => ''];
    hdNotify([$t['MANAGER_CODE']], $me, $t, 'New',
        "New ticket from " . hdName($me) . " (" . masterDataLabel(MASTER_HD_PRIORITY, $priority) . " priority). Please assign it.",
        $descrText);

    if (!endQry()) {
        throw new RuntimeException("ticket save rolled back");
    }
    apiResponse(true, "Ticket " . hdNo($id) . " raised. The " . $desks[$deskId] . " helpdesk will take it up.", ['id' => (string)$id, 'no' => hdNo($id)]);
} catch (Throwable $e) {
    hdRemoveFiles($stored);
    error_log("helpdesk saveTicket: " . $e->getMessage());
    apiResponse(false, "Unable to raise the ticket. Nothing was saved.", null, 500);
}
