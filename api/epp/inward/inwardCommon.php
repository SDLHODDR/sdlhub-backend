<?php
/*
 * EPP > Admin > Transaction > Inward (old inward.php / inward_sv.php): letters, couriers and
 * documents received. Helpers shared by the inward/ endpoints.
 *
 *   BCS_INWARD       the inward: ASON_DATE, REF_NO, IOMOD_DESC (mode), INWARD_THRU, INWARD_FROM,
 *                    PLACE, REMARKS, SITE_CODE, STATUS (A active / X deleted)
 *   BCS_INWARD_DET   its addressee and subject (one row): INWARD_TO, INWARD_SUB
 *   BCS_INWARD_DOCS  its documents: DOC_NAME, DOC_PATH, STATUS (D = deleted)
 *   IDs come from the triggers BI_BCS_INWARD / _DET / _DOCS.
 *
 * - Access: users whose EPP profiles have the screen (BCS_SUBMENU.PROC inward.php).
 * - New inwards get the EPP site chosen on entering EPP. The list shows every site's
 *   inwards, as the old page did (with the site shown).
 * - Text is saved in capitals, as the old page did. Dates are ISO (YYYY-MM-DD).
 * - Documents: new ones under DOCUMENT_ROOT/uploads/epp/inward, served by
 *   viewInwardDocument.php; old EPP ones (assets/tran_doc/inward/...) open only when
 *   EPP_OLD_ROOT in .env points to the old EPP folder on this server.
 */

require_once __DIR__ . "/../item/itemCommon.php";
require_once __DIR__ . "/../../config/path.php";   // DOCUMENT_ROOT, documentRootPath()

const EPP_INW_PROC = 'inward.php';
const EPP_INW_DOC_DIR = "uploads/epp/inward";
const EPP_INW_DOC_LEGACY_DIR = "assets/tran_doc/inward";
const EPP_INW_DOC_MAX_BYTES = 2 * 1024 * 1024;   // PHP upload_max_filesize on this server is 2M
const EPP_INW_DOC_MAX_FILES = 10;                 // per save
const EPP_INW_DOC_MAX_TOTAL = 7 * 1024 * 1024;   // all documents of one save: PHP post_max_size is 8M (room left for the fields)
const EPP_INW_DOC_TYPES = [                       // extension => accepted content types
    'pdf'  => ['application/pdf'],
    'doc'  => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
    'xls'  => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/octet-stream'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
    'jpg'  => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png'  => ['image/png'],
];
const EPP_INW_LIST_DAYS = 366;
// Column sizes
const EPP_INW_MAX = ['refNo' => 50, 'from' => 100, 'place' => 100, 'subject' => 300, 'remarks' => 500];

eppItemAccess($empCode, EPP_INW_PROC, 'Inward', null, true);

/** The EPP site chosen on entering EPP; stops when not chosen. */
function eppInwSite(): string
{
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    return $site;
}

/** ISO date (YYYY-MM-DD) that exists, or ''. */
function eppInwDate($value): string
{
    $value = trim((string)$value);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return '';
    }
    return $value;
}

/** One line of text in capitals (as the old page saved it). */
function eppInwText($value): string
{
    return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string)$value)), 'UTF-8');
}

/** Rolls back and answers with field errors (400). */
function eppInwFail(string $message, array $errors = [], int $code = 400): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message, null, $code, $errors);
}

/** Modes (BCS_IO_MODE), by name: [{value, label}] (value in capitals, as saved). */
function eppInwModes(): array
{
    return array_map(fn($r) => ['value' => (string)$r['V'], 'label' => (string)$r['V']], multiRec(
        "SELECT DISTINCT UPPER(TRIM(IOMOD_DESC)) AS V FROM BCS_IO_MODE WHERE IOMOD_DESC IS NOT NULL ORDER BY 1"
    ) ?: []);
}

/** Through (BCS_IO_THRU), by name: [{value, label}]. */
function eppInwThrus(): array
{
    return array_map(fn($r) => ['value' => (string)$r['V'], 'label' => (string)$r['V']], multiRec(
        "SELECT DISTINCT UPPER(TRIM(IOTHRU_DESC)) AS V FROM BCS_IO_THRU WHERE IOTHRU_DESC IS NOT NULL ORDER BY 1"
    ) ?: []);
}

/** "To": active employees and the inward employee master, by code: [{value, label}]. */
function eppInwToOptions(): array
{
    return eppItemOpts(multiRec(
        "SELECT V, D FROM (
            SELECT EMP_CODE AS V, TRIM(EMP_FNAME || ' ' || EMP_LNAME) AS D FROM BCS_EMPLOYEE WHERE STATUS = 'A'
            UNION
            SELECT EMP_CODE AS V, TRIM(EMP_DESC) AS D FROM BCS_INWARD_EMPMST
         ) WHERE V IS NOT NULL ORDER BY V"
    ));
}

/** Whether a code can be chosen as "To": an active employee or in the inward employee master. */
function eppInwToValid(string $code): bool
{
    return !empty(multiRec(
        "SELECT 1 AS OK FROM DUAL
          WHERE EXISTS (SELECT 1 FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_c AND STATUS = 'A')
             OR EXISTS (SELECT 1 FROM BCS_INWARD_EMPMST WHERE EMP_CODE = :p_c)",
        [':p_c' => $code]
    ));
}

/** The name of a "To" code (any employee, or the inward master). */
const EPP_INW_TO_NAME = "NVL((SELECT MAX(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME)) FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = D.INWARD_TO),
                            (SELECT MAX(M.EMP_DESC) FROM BCS_INWARD_EMPMST M WHERE M.EMP_CODE = D.INWARD_TO))";

/** Active documents of inwards: {inwardId: [{id, name}]}. */
function eppInwDocs(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('strval', $ids), 'ctype_digit')));
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $rows = multiRec(
            "SELECT ID, INWARD_ID, NVL(DOC_NAME, DOC_PATH) AS NM, DOC_PATH
               FROM BCS_INWARD_DOCS
              WHERE INWARD_ID IN (" . implode(',', $chunk) . ") AND NVL(STATUS, 'A') <> 'D' AND DOC_PATH IS NOT NULL
              ORDER BY ID"
        ) ?: [];
        foreach ($rows as $r) {
            $name = basename((string)$r['NM']);
            if (!pathinfo($name, PATHINFO_EXTENSION)) {
                $name .= '.' . pathinfo((string)$r['DOC_PATH'], PATHINFO_EXTENSION); // old names have no extension
            }
            $out[(string)$r['INWARD_ID']][] = ['id' => (string)$r['ID'], 'name' => $name];
        }
    }
    return $out;
}

/** Inward row SELECT (I = BCS_INWARD, D = its BCS_INWARD_DET row). */
const EPP_INW_SELECT = "SELECT I.ID, TO_CHAR(I.ASON_DATE, 'YYYY-MM-DD') AS DT, I.REF_NO, I.IOMOD_DESC, I.INWARD_THRU,
            I.INWARD_FROM, I.PLACE, I.REMARKS, I.SITE_CODE, TRIM(D.INWARD_TO) AS INWARD_TO, D.INWARD_SUB,
            " . EPP_INW_TO_NAME . " AS TO_NAME
       FROM BCS_INWARD I
       LEFT JOIN (SELECT INWARD_ID, MAX(INWARD_TO) AS INWARD_TO, MAX(INWARD_SUB) AS INWARD_SUB
                    FROM BCS_INWARD_DET GROUP BY INWARD_ID) D ON D.INWARD_ID = I.ID";

/** A DB row as the page's record. */
function eppInwRecord(array $r, array $docs): array
{
    $id = (string)$r['ID'];
    return [
        'id'      => $id,
        'date'    => (string)$r['DT'],
        'refNo'   => trim((string)($r['REF_NO'] ?? '')),
        'mode'    => trim((string)($r['IOMOD_DESC'] ?? '')),
        'thru'    => trim((string)($r['INWARD_THRU'] ?? '')),
        'from'    => trim((string)($r['INWARD_FROM'] ?? '')),
        'to'      => (string)($r['INWARD_TO'] ?? ''),
        'toName'  => trim((string)($r['TO_NAME'] ?? '')),
        'place'   => trim((string)($r['PLACE'] ?? '')),
        'subject' => trim((string)($r['INWARD_SUB'] ?? '')),
        'remarks' => trim((string)($r['REMARKS'] ?? '')),
        'site'    => trim((string)($r['SITE_CODE'] ?? '')),
        'docs'    => $docs[$id] ?? [],
    ];
}

/** One active inward as the page's record, or null. */
function eppInwGet(string $id): ?array
{
    if ($id === '' || !ctype_digit($id)) {
        return null;
    }
    $rows = multiRec(EPP_INW_SELECT . " WHERE I.ID = TO_NUMBER(:p_id) AND I.STATUS = 'A'", [':p_id' => $id]);
    if (empty($rows)) {
        return null;
    }
    return eppInwRecord($rows[0], eppInwDocs([$id]));
}

/**
 * Stops with a clear message when the request was larger than PHP's post_max_size: PHP then
 * drops every field and file, which would otherwise show as "required field" errors.
 */
function eppInwStopIfPostTooBig(): void
{
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > 0 && empty($_POST) && empty($_FILES)) {
        $msg = "The documents are too large to send together. All documents together can be at most "
            . (EPP_INW_DOC_MAX_TOTAL / 1024 / 1024) . " MB.";
        apiResponse(false, $msg, null, 413, ['documents' => $msg]);
    }
}

/** Checked uploaded documents (field documents[]): [{tmp, name, ext}]; stops on a bad file. */
function eppInwUploadedDocuments(): array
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
        if (!isset(EPP_INW_DOC_TYPES[$ext])) {
            apiResponse(false, $allowed, null, 400, ['documents' => $allowed]);
        }
        if (($files['size'][$i] ?? 0) > EPP_INW_DOC_MAX_BYTES) {
            apiResponse(false, $tooBig, null, 400, ['documents' => $tooBig]);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        if (!in_array($mime, EPP_INW_DOC_TYPES[$ext], true)) {
            apiResponse(false, $allowed, null, 400, ['documents' => $allowed]);
        }
        $out[] = ['tmp' => $tmp, 'name' => $original, 'ext' => $ext];
        $total += (int)($files['size'][$i] ?? 0);
    }
    if (count($out) > EPP_INW_DOC_MAX_FILES) {
        $msg = "Please attach at most " . EPP_INW_DOC_MAX_FILES . " documents at a time.";
        apiResponse(false, $msg, null, 400, ['documents' => $msg]);
    }
    if ($total > EPP_INW_DOC_MAX_TOTAL) {
        $msg = "All documents together can be at most " . (EPP_INW_DOC_MAX_TOTAL / 1024 / 1024) . " MB. Please attach fewer or smaller files.";
        apiResponse(false, $msg, null, 400, ['documents' => $msg]);
    }
    return $out;
}

/**
 * Stores checked documents of an inward (files + BCS_INWARD_DOCS rows, not committed).
 * $stored collects the saved file paths so the caller can delete them if the save fails.
 */
function eppInwStoreDocuments(array $docs, string $inwardId, array &$stored): void
{
    if (!$docs) {
        return;
    }
    $relativeDir = EPP_INW_DOC_DIR . '/' . date('Y/m');
    $dir = documentRootPath($relativeDir);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Unable to create the folder " . $relativeDir);
    }
    foreach ($docs as $doc) {
        // Stored under a random name: the uploaded name can't overwrite or reach other files.
        $relativePath = $relativeDir . '/inw_' . bin2hex(random_bytes(12)) . '.' . $doc['ext'];
        if (!move_uploaded_file($doc['tmp'], documentRootPath($relativePath))) {
            throw new RuntimeException("Unable to store the uploaded document.");
        }
        $stored[] = $relativePath;
        $b = [':p_id' => $inwardId, ':p_path' => $relativePath, ':p_name' => mb_substr($doc['name'], 0, 500)];
        eppItemExec(
            "INSERT INTO BCS_INWARD_DOCS (INWARD_ID, DOC_PATH, DOC_NAME) VALUES (TO_NUMBER(:p_id), :p_path, :p_name)",
            $b
        );
    }
}

/** Removes files stored by a save that failed. */
function eppInwDeleteStored(array $stored): void
{
    foreach ($stored as $path) {
        if (strpos($path, EPP_INW_DOC_DIR . '/') === 0 && strpos($path, '..') === false && is_file(documentRootPath($path))) {
            @unlink(documentRootPath($path));
        }
    }
}
