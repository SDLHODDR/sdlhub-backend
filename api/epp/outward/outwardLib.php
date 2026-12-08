<?php
/*
 * EPP > Admin > Transaction > Outward (old outward.php / outward_sv.php): letters, couriers and
 * documents sent. Helpers shared by the outward/ and outwardRef/ endpoints (no access check
 * here: outwardCommon.php / outwardRefCommon.php check the screen).
 *
 *   BCS_OUTWARD       the outward: ASON_DATE, DOC_REF (reference from BCS_OUTWARD_REF), DEPT_CODE,
 *                     IOMOD_DESC (mode), OUTWARD_THRU, OUTWARD_FROM_EMP, OUTWARD_TO, PLACE,
 *                     OUTWARD_SUB, REMARKS, receipt / delivery: RECPT_NO, AMOUNT, DLV_STATUS
 *                     (P in process / D delivered / N undelivered), DLV_DESCR;
 *                     SITE_CODE, STATUS (A active / X deleted)
 *   BCS_OUTWARD_DOCS  its documents: DOC_LABEL, DOC_NAME, DOC_PATH, STATUS (D = deleted)
 *   BCS_OUTWARD_REF   reference numbers made on the Outward Reference screen (outward_ref.php)
 *   IDs come from the triggers BI_BCS_OUTWARD / _DOCS.
 *
 * - Outwards belong to the EPP site chosen on entering EPP; the list, receipts and changes
 *   are of that site, as the old page.
 * - Text is saved in capitals. Dates are ISO (YYYY-MM-DD).
 * - Documents: new ones under DOCUMENT_ROOT/uploads/epp/outward, served by
 *   viewOutwardDocument.php; old EPP ones (assets/tran_doc/outward/..., input/tran_doc/outward/...)
 *   open only when EPP_OLD_ROOT in .env points to the old EPP folder on this server.
 */

require_once __DIR__ . "/../item/itemCommon.php";
require_once __DIR__ . "/../../config/path.php";   // DOCUMENT_ROOT, documentRootPath()

const EPP_OUT_PROC = 'outward.php';
const EPP_OUT_DOC_DIR = "uploads/epp/outward";
const EPP_OUT_DOC_LEGACY_DIRS = ["assets/tran_doc/outward", "input/tran_doc/outward"];
const EPP_OUT_DOC_MAX_BYTES = 2 * 1024 * 1024;   // PHP upload_max_filesize on this server is 2M
const EPP_OUT_DOC_MAX_FILES = 10;                 // per save
const EPP_OUT_DOC_MAX_TOTAL = 7 * 1024 * 1024;   // all documents of one save: PHP post_max_size is 8M (room left for the fields)
const EPP_OUT_DOC_TYPES = [                       // extension => accepted content types
    'pdf'  => ['application/pdf'],
    'doc'  => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
    'xls'  => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/octet-stream'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
    'jpg'  => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png'  => ['image/png'],
];
const EPP_OUT_LIST_DAYS = 366;
const EPP_OUT_STATUSES = [
    ['value' => 'P', 'label' => 'INPROCESS'],
    ['value' => 'D', 'label' => 'DELIVERED'],
    ['value' => 'N', 'label' => 'UNDELIVERED'],
];
// Column sizes
const EPP_OUT_MAX = ['to' => 100, 'place' => 100, 'subject' => 500, 'remarks' => 500, 'receiptNo' => 50, 'dlvDescr' => 100];
const EPP_OUT_AMOUNT_MAX = 99999999.99;           // NUMBER(10,2)


/** The EPP site and year: [site, frDate, toDate]; stops when not chosen. */
function eppOutContext(): array
{
    $ctx = $_SESSION['epp_context'] ?? [];
    $site = (string)($ctx['site'] ?? '');
    if ($site === '' || empty($ctx['frDate']) || empty($ctx['toDate'])) {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    return [$site, (string)$ctx['frDate'], (string)$ctx['toDate']];
}

/** ISO date (YYYY-MM-DD) that exists, or ''. */
function eppOutDate($value): string
{
    $value = trim((string)$value);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return '';
    }
    return $value;
}

/** One line of text in capitals (as the old data). */
function eppOutText($value): string
{
    return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string)$value)), 'UTF-8');
}

/** Errors of a from / to date range (at most EPP_OUT_LIST_DAYS days). */
function eppOutRangeErrors(string $from, string $to): array
{
    $errors = [];
    if ($from === '') {
        $errors['from'] = "Please select the from date.";
    }
    if ($to === '') {
        $errors['to'] = "Please select the to date.";
    }
    if (!$errors && $to < $from) {
        $errors['to'] = "The to date can't be before the from date.";
    }
    if (!$errors && (new DateTime($from))->diff(new DateTime($to))->days >= EPP_OUT_LIST_DAYS) {
        $errors['to'] = "Please choose at most " . EPP_OUT_LIST_DAYS . " days.";
    }
    return $errors;
}

/** Rolls back and answers with field errors (400). */
function eppOutFail(string $message, array $errors = [], int $code = 400): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message, null, $code, $errors);
}

/** Modes (BCS_IO_MODE), by name: [{value, label}] (value in capitals, as saved). */
function eppOutModes(): array
{
    return array_map(fn($r) => ['value' => (string)$r['V'], 'label' => (string)$r['V']], multiRec(
        "SELECT DISTINCT UPPER(TRIM(IOMOD_DESC)) AS V FROM BCS_IO_MODE WHERE IOMOD_DESC IS NOT NULL ORDER BY 1"
    ) ?: []);
}

/** Through (BCS_IO_THRU), by name: [{value, label}]. */
function eppOutThrus(): array
{
    return array_map(fn($r) => ['value' => (string)$r['V'], 'label' => (string)$r['V']], multiRec(
        "SELECT DISTINCT UPPER(TRIM(IOTHRU_DESC)) AS V FROM BCS_IO_THRU WHERE IOTHRU_DESC IS NOT NULL ORDER BY 1"
    ) ?: []);
}

/** Departments (HRMS), by name: [{value, label}]. */
function eppOutDepts(): array
{
    return array_map(fn($r) => ['value' => trim((string)$r['V']), 'label' => trim((string)$r['D'])], multiRec(
        "SELECT DEPT_CODE AS V, DEPT_DESC AS D FROM HRMSLIVE.HR_DEPARTMENT WHERE DEPT_CODE IS NOT NULL ORDER BY DEPT_DESC"
    ) ?: []);
}

/** "Employee From": active employees and the inward employee master, by code: [{value, label}]. */
function eppOutEmpOptions(): array
{
    return eppItemOpts(multiRec(
        "SELECT V, D FROM (
            SELECT EMP_CODE AS V, TRIM(EMP_FNAME || ' ' || EMP_LNAME) AS D FROM BCS_EMPLOYEE WHERE STATUS = 'A'
            UNION
            SELECT EMP_CODE AS V, TRIM(EMP_DESC) AS D FROM BCS_INWARD_EMPMST
         ) WHERE V IS NOT NULL ORDER BY V"
    ));
}

/** Whether a code can be chosen as "Employee From". */
function eppOutEmpValid(string $code): bool
{
    return !empty(multiRec(
        "SELECT 1 AS OK FROM DUAL
          WHERE EXISTS (SELECT 1 FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_c AND STATUS = 'A')
             OR EXISTS (SELECT 1 FROM BCS_INWARD_EMPMST WHERE EMP_CODE = :p_c)",
        [':p_c' => $code]
    ));
}

const EPP_OUT_REF_LIMIT = 50;

/**
 * Reference numbers of the EPP year not used by any outward yet, as the old page, matching
 * $q (part of the number or of "To"), latest first, at most EPP_OUT_REF_LIMIT
 * (with what they fill in): [{value, label, dept, from, to, place, remarks}].
 */
function eppOutRefs(string $fr, string $to, string $q): array
{
    $rows = multiRec(
        "SELECT * FROM (
            SELECT R.DOC_REF, TRIM(R.DEPT_CODE) AS DEPT_CODE, TRIM(R.OUTWARD_FROM) AS OUTWARD_FROM, R.OUTWARD_TO, R.PLACE, R.REMARKS
              FROM BCS_OUTWARD_REF R
             WHERE R.OUTWARD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
               AND R.DOC_REF IS NOT NULL
               AND (:p_q IS NULL OR UPPER(R.DOC_REF) LIKE :p_q ESCAPE '\\' OR UPPER(R.OUTWARD_TO) LIKE :p_q ESCAPE '\\')
               AND NOT EXISTS (SELECT 1 FROM BCS_OUTWARD O WHERE O.DOC_REF = R.DOC_REF)
             ORDER BY R.OUTWARD_DATE DESC, R.ID DESC
         ) WHERE ROWNUM <= " . EPP_OUT_REF_LIMIT,
        [':p_fr' => $fr, ':p_to' => $to, ':p_q' => $q === '' ? null : '%' . addcslashes(mb_strtoupper($q), '%_\\') . '%']
    ) ?: [];
    return array_map(fn($r) => [
        'value'   => (string)$r['DOC_REF'],
        'label'   => (string)$r['DOC_REF'] . (trim((string)($r['OUTWARD_TO'] ?? '')) !== '' ? ' - ' . mb_strtoupper(trim((string)$r['OUTWARD_TO'])) : ''),
        'dept'    => (string)($r['DEPT_CODE'] ?? ''),
        'from'    => (string)($r['OUTWARD_FROM'] ?? ''),
        'to'      => trim((string)($r['OUTWARD_TO'] ?? '')),
        'place'   => trim((string)($r['PLACE'] ?? '')),
        'remarks' => trim((string)($r['REMARKS'] ?? '')),
    ], $rows);
}

/** Whether a reference number exists and no other outward uses it. */
function eppOutRefFree(string $ref, string $id): bool
{
    return !empty(multiRec(
        "SELECT 1 AS OK FROM BCS_OUTWARD_REF R
          WHERE R.DOC_REF = :p_ref AND ROWNUM = 1
            AND NOT EXISTS (SELECT 1 FROM BCS_OUTWARD O WHERE O.DOC_REF = R.DOC_REF AND O.ID <> NVL(TO_NUMBER(:p_id), -1))",
        [':p_ref' => $ref, ':p_id' => $id === '' ? null : $id]
    ));
}

/** Active documents of outwards: {outwardId: [{id, name}]}. */
function eppOutDocs(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('strval', $ids), 'ctype_digit')));
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $rows = multiRec(
            "SELECT ID, OUTWARD_ID, NVL(DOC_NAME, DOC_PATH) AS NM, DOC_PATH
               FROM BCS_OUTWARD_DOCS
              WHERE OUTWARD_ID IN (" . implode(',', $chunk) . ") AND NVL(STATUS, 'A') <> 'D' AND DOC_PATH IS NOT NULL
              ORDER BY ID"
        ) ?: [];
        foreach ($rows as $r) {
            $name = basename((string)$r['NM']);
            if (!pathinfo($name, PATHINFO_EXTENSION)) {
                $name .= '.' . pathinfo((string)$r['DOC_PATH'], PATHINFO_EXTENSION); // old names have no extension
            }
            $out[(string)$r['OUTWARD_ID']][] = ['id' => (string)$r['ID'], 'name' => $name];
        }
    }
    return $out;
}

/** Outward row SELECT (O = BCS_OUTWARD). */
const EPP_OUT_SELECT = "SELECT O.ID, TO_CHAR(O.ASON_DATE, 'YYYY-MM-DD') AS DT, O.DOC_REF, TRIM(O.DEPT_CODE) AS DEPT_CODE,
            (SELECT MAX(D.DEPT_DESC) FROM HRMSLIVE.HR_DEPARTMENT D WHERE D.DEPT_CODE = O.DEPT_CODE) AS DEPT_NAME,
            O.IOMOD_DESC, O.OUTWARD_THRU, TRIM(O.OUTWARD_FROM_EMP) AS FROM_EMP,
            NVL((SELECT MAX(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME)) FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = O.OUTWARD_FROM_EMP),
                (SELECT MAX(M.EMP_DESC) FROM BCS_INWARD_EMPMST M WHERE M.EMP_CODE = O.OUTWARD_FROM_EMP)) AS FROM_NAME,
            O.OUTWARD_TO, O.PLACE, O.OUTWARD_SUB, O.REMARKS, O.RECPT_NO, TO_CHAR(O.AMOUNT, 'FM99999990.00') AS AMOUNT,
            O.DLV_STATUS, O.DLV_DESCR, O.SITE_CODE
       FROM BCS_OUTWARD O";

/** A DB row as the page's record. */
function eppOutRecord(array $r, array $docs): array
{
    $id = (string)$r['ID'];
    $t = fn($k) => trim((string)($r[$k] ?? ''));
    return [
        'id'        => $id,
        'date'      => (string)$r['DT'],
        'docRef'    => $t('DOC_REF'),
        'dept'      => $t('DEPT_CODE'),
        'deptName'  => $t('DEPT_NAME'),
        'mode'      => $t('IOMOD_DESC'),
        'thru'      => $t('OUTWARD_THRU'),
        'fromEmp'   => $t('FROM_EMP'),
        'fromName'  => $t('FROM_NAME'),
        'to'        => $t('OUTWARD_TO'),
        'place'     => $t('PLACE'),
        'subject'   => $t('OUTWARD_SUB'),
        'remarks'   => $t('REMARKS'),
        'receiptNo' => $t('RECPT_NO'),
        'amount'    => $t('AMOUNT'),
        'dlvStatus' => $t('DLV_STATUS'),
        'dlvDescr'  => $t('DLV_DESCR'),
        'site'      => $t('SITE_CODE'),
        'docs'      => $docs[$id] ?? [],
    ];
}

/** One active outward of the site as the page's record, or null. */
function eppOutGet(string $id, string $site): ?array
{
    if ($id === '' || !ctype_digit($id)) {
        return null;
    }
    $rows = multiRec(
        EPP_OUT_SELECT . " WHERE O.ID = TO_NUMBER(:p_id) AND O.STATUS = 'A' AND O.SITE_CODE = :p_site",
        [':p_id' => $id, ':p_site' => $site]
    );
    if (empty($rows)) {
        return null;
    }
    return eppOutRecord($rows[0], eppOutDocs([$id]));
}

/**
 * Stops with a clear message when the request was larger than PHP's post_max_size: PHP then
 * drops every field and file, which would otherwise show as "required field" errors.
 */
function eppOutStopIfPostTooBig(): void
{
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > 0 && empty($_POST) && empty($_FILES)) {
        $msg = "The documents are too large to send together. All documents together can be at most "
            . (EPP_OUT_DOC_MAX_TOTAL / 1024 / 1024) . " MB.";
        apiResponse(false, $msg, null, 413, ['documents' => $msg]);
    }
}

/** Checked uploaded documents (field documents[]): [{tmp, name, ext}]; stops on a bad file. */
function eppOutUploadedDocuments(): array
{
    $files = $_FILES['documents'] ?? null;
    if (!$files || !is_array($files['name'] ?? null)) {
        return [];
    }
    $tooBig = "Each document must not be larger than 2 MB.";
    $allowed = "Only PDF, Word, Excel, JPG and PNG files are allowed.";
    $out = [];
    $total = 0;
    foreach ($files['name'] as $i => $name) {
        $error = $files['error'][$i] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            apiResponse(false, $tooBig, null, 400, ['documents' => $tooBig]);
        }
        $tmp = $files['tmp_name'][$i] ?? '';
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
            apiResponse(false, "A document could not be uploaded. Please try again.", null, 400, ['documents' => "A document could not be uploaded."]);
        }
        $original = basename((string)$name);
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if (!isset(EPP_OUT_DOC_TYPES[$ext])) {
            apiResponse(false, $allowed, null, 400, ['documents' => $allowed]);
        }
        if (($files['size'][$i] ?? 0) > EPP_OUT_DOC_MAX_BYTES) {
            apiResponse(false, $tooBig, null, 400, ['documents' => $tooBig]);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        if (!in_array($mime, EPP_OUT_DOC_TYPES[$ext], true)) {
            apiResponse(false, $allowed, null, 400, ['documents' => $allowed]);
        }
        $out[] = ['tmp' => $tmp, 'name' => $original, 'ext' => $ext];
        $total += (int)($files['size'][$i] ?? 0);
    }
    if (count($out) > EPP_OUT_DOC_MAX_FILES) {
        $msg = "Please attach at most " . EPP_OUT_DOC_MAX_FILES . " documents at a time.";
        apiResponse(false, $msg, null, 400, ['documents' => $msg]);
    }
    if ($total > EPP_OUT_DOC_MAX_TOTAL) {
        $msg = "All documents together can be at most " . (EPP_OUT_DOC_MAX_TOTAL / 1024 / 1024) . " MB. Please attach fewer or smaller files.";
        apiResponse(false, $msg, null, 400, ['documents' => $msg]);
    }
    return $out;
}

/**
 * Stores checked documents of an outward (files + BCS_OUTWARD_DOCS rows, not committed).
 * The label is the subject, as the old page. $stored collects the saved file paths so the
 * caller can delete them if the save fails. $status: 'R' for those added on Outward Reference.
 */
function eppOutStoreDocuments(array $docs, string $outwardId, string $label, array &$stored, ?string $status = null): void
{
    if (!$docs) {
        return;
    }
    $relativeDir = EPP_OUT_DOC_DIR . '/' . date('Y/m');
    $dir = documentRootPath($relativeDir);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Unable to create the folder " . $relativeDir);
    }
    foreach ($docs as $doc) {
        // Stored under a random name: the uploaded name can't overwrite or reach other files.
        $relativePath = $relativeDir . '/out_' . bin2hex(random_bytes(12)) . '.' . $doc['ext'];
        if (!move_uploaded_file($doc['tmp'], documentRootPath($relativePath))) {
            throw new RuntimeException("Unable to store the uploaded document.");
        }
        $stored[] = $relativePath;
        $b = [
            ':p_id'    => $outwardId,
            ':p_label' => mb_substr($label, 0, 500),
            ':p_path'  => $relativePath,
            ':p_name'  => mb_substr($doc['name'], 0, 500),
            ':p_st'    => $status,
        ];
        eppItemExec(
            "INSERT INTO BCS_OUTWARD_DOCS (OUTWARD_ID, DOC_LABEL, DOC_PATH, DOC_NAME, STATUS)
             VALUES (TO_NUMBER(:p_id), :p_label, :p_path, :p_name, :p_st)",
            $b
        );
    }
}

/** Removes files stored by a save that failed. */
function eppOutDeleteStored(array $stored): void
{
    foreach ($stored as $path) {
        if (strpos($path, EPP_OUT_DOC_DIR . '/') === 0 && strpos($path, '..') === false && is_file(documentRootPath($path))) {
            @unlink(documentRootPath($path));
        }
    }
}

/**
 * Sends a document of an active outward of the site (inline) and exits; 404 when missing.
 * $extraWhere / $extraBinds narrow it further (e.g. the reference screen's departments).
 * The file path comes from the database, never from the request.
 */
function eppOutSendDocument(int $docId, string $site, string $extraWhere = '', array $extraBinds = []): void
{
    $rows = $docId > 0 ? multiRec(
        "SELECT D.DOC_NAME, D.DOC_PATH FROM BCS_OUTWARD_DOCS D
           JOIN BCS_OUTWARD O ON O.ID = D.OUTWARD_ID AND O.SITE_CODE = :p_site
          WHERE D.ID = :p_id AND NVL(D.STATUS, 'A') <> 'D' {$extraWhere}",
        [':p_id' => $docId, ':p_site' => $site] + $extraBinds
    ) : [];
    $doc = $rows[0] ?? null;
    if (!$doc) {
        apiResponse(false, "Document not found.", null, 404);
    }

    $path = str_replace('\\', '/', (string)$doc['DOC_PATH']);
    $fullPath = '';
    if (strpos($path, '..') === false) {
        if (strpos($path, EPP_OUT_DOC_DIR . '/') === 0) {
            $fullPath = documentRootPath($path);
        } elseif (!empty($_ENV['EPP_OLD_ROOT'])) {
            foreach (EPP_OUT_DOC_LEGACY_DIRS as $legacy) {
                if (strpos($path, $legacy . '/') === 0) {
                    $fullPath = rtrim($_ENV['EPP_OLD_ROOT'], '/') . '/' . $path;
                    break;
                }
            }
        }
    }
    if ($fullPath === '' || !is_file($fullPath)) {
        apiResponse(false, "This document is not available here.", null, 404);
    }

    $name = basename((string)($doc['DOC_NAME'] ?: $fullPath));
    if (!pathinfo($name, PATHINFO_EXTENSION)) {
        $name .= '.' . pathinfo($fullPath, PATHINFO_EXTENSION); // old names have no extension
    }
    $asciiName = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);

    header_remove('Content-Type');
    header('Content-Type: ' . (mime_content_type($fullPath) ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($fullPath));
    header("Content-Disposition: inline; filename=\"{$asciiName}\"; filename*=UTF-8''" . rawurlencode($name));
    header('X-Content-Type-Options: nosniff');
    readfile($fullPath);
    exit;
}
