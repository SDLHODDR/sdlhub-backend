<?php
/*
 * EPP > System > Masters > Development Portal (old development_portal.php / _sv.php).
 *
 * Users raise development points (questions) for EPP / SFM / HRMS, add log entries
 * (comments, with documents) and close them.
 *   BCS_SUPPORT_Q         the point: ID, QDATE, QTYPE, QLABEL, STATUS (N open / C closed), CL_DATE, CHG_BY
 *   BCS_SUPPORT_Q_LOG     its log: QID, QLOG_DATE, QDESCR, CHG_BY (the first entry is the description)
 *   BCS_SUPPORT_Q_LOGDOC  documents of a log entry: QID, QLOGID, DOC_LABEL, DOC_PATH
 *
 * A user sees and works on their own points; EPP administrators (profile 1) see everyone's,
 * as before. CHG_BY holds the user code (= employee code), as in the old EPP.
 */

require_once __DIR__ . "/../masters/eppMasterCommon.php"; // eppHead + eppMasterExec / eppMasterColumnSize
require_once __DIR__ . "/../../config/path.php";            // DOCUMENT_ROOT, documentRootPath()

const DEV_TYPES = ['EPP' => 'EPP', 'SFM' => 'SFM', 'HRMS' => 'HRMS'];
const DEV_STATUS = ['N' => 'Open', 'C' => 'Closed'];

/* Documents: stored under DOCUMENT_ROOT/uploads/epp/dev_portal, served by viewDevPortalDocument.php. */
const DEV_DOC_DIR = "uploads/epp/dev_portal";
const DEV_DOC_LEGACY_DIR = "assets/tran_doc/devlop_portal"; // old EPP uploads (on the old EPP server)
const DEV_DOC_MAX_BYTES = 2 * 1024 * 1024;   // PHP upload_max_filesize on this server is 2M
const DEV_DOC_MAX_FILES = 5;
const DEV_DOC_TYPES = [                      // extension => accepted content types
    'pdf'  => ['application/pdf'],
    'doc'  => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
    'xls'  => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/octet-stream'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
    'jpg'  => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png'  => ['image/png'],
];

/** EPP administrator (profile 1): sees every user's points. */
function devIsAdmin(string $empCode): bool
{
    return (bool)multiRec(
        "SELECT 1 FROM BCS_USER_RIGHTS
          WHERE TRIM(USER_CODE) = :p_emp_code AND PROFILE_ID = 1 AND NVL(STATUS, 'A') = 'A' AND ROWNUM = 1",
        [':p_emp_code' => $empCode]
    );
}

/** User name for a user code, as the old getUser() (BCS_USERS -> BCS_EMPLOYEE). */
const DEV_USER_NAME = "(SELECT TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME)
                          FROM BCS_USERS U JOIN BCS_EMPLOYEE E ON E.EMP_CODE = U.EMP_CODE
                         WHERE U.CODE = %s AND ROWNUM = 1)";

function devUserNameSql(string $column): string
{
    return sprintf(DEV_USER_NAME, $column);
}

/** The point, if the user may see it (own, or administrator); stops with 404 otherwise. */
function devQuestion(string $empCode, $id): array
{
    $id = (int)$id;
    $rows = $id > 0 ? multiRec(
        "SELECT Q.ID, TO_CHAR(Q.QDATE, 'DD-Mon-YYYY') AS QDT, Q.QTYPE, Q.QLABEL, Q.STATUS,
                TO_CHAR(Q.CL_DATE, 'DD-Mon-YYYY') AS CLDT, TO_CHAR(Q.QDATE, 'YYYY-MM-DD') AS QDATE_ISO,
                TRIM(Q.CHG_BY) AS CHG_BY, " . devUserNameSql('Q.CHG_BY') . " AS USER_NAME
           FROM BCS_SUPPORT_Q Q
          WHERE Q.ID = :p_id",
        [':p_id' => $id]
    ) : [];
    $q = $rows[0] ?? null;

    if (!$q || (strtoupper((string)$q['CHG_BY']) !== strtoupper($empCode) && !devIsAdmin($empCode))) {
        apiResponse(false, "Point not found.", null, 404);
    }
    return $q;
}

/** Everything the screen shows for one point: details, log (newest first) with documents. */
function devQuestionData(string $empCode, array $q): array
{
    $log = multiRec(
        "SELECT L.ID, TO_CHAR(L.QLOG_DATE, 'DD-Mon-YYYY') AS LDT, L.QDESCR, TRIM(L.CHG_BY) AS CHG_BY,
                " . devUserNameSql('L.CHG_BY') . " AS USER_NAME
           FROM BCS_SUPPORT_Q_LOG L
          WHERE L.QID = :p_id
          ORDER BY L.ID DESC",
        [':p_id' => $q['ID']]
    );
    $docs = multiRec(
        "SELECT ID, QLOGID, NVL(DOC_LABEL, DOC_PATH) AS LBL, DOC_PATH
           FROM BCS_SUPPORT_Q_LOGDOC
          WHERE QID = :p_id
          ORDER BY ID",
        [':p_id' => $q['ID']]
    );
    $docsByLog = [];
    foreach ($docs as $d) {
        $docsByLog[(string)$d['QLOGID']][] = [
            "id"   => (int)$d['ID'],
            "name" => basename((string)$d['LBL']),
        ];
    }

    $first = $log ? end($log) : null; // oldest entry = the description
    $isOwner = strtoupper((string)$q['CHG_BY']) === strtoupper($empCode);
    $canWork = $isOwner || devIsAdmin($empCode);

    return [
        "id"          => (int)$q['ID'],
        "date"        => $q['QDT'],
        "dateIso"     => $q['QDATE_ISO'],
        "type"        => $q['QTYPE'],
        "title"       => (string)$q['QLABEL'],
        "description" => (string)($first['QDESCR'] ?? ''),
        "status"      => $q['STATUS'],
        "statusText"  => DEV_STATUS[$q['STATUS']] ?? (string)$q['STATUS'],
        "closedOn"    => $q['CLDT'],
        "user"        => $q['USER_NAME'] ?: $q['CHG_BY'],
        "canAddLog"   => $canWork,
        "canClose"    => $canWork && $q['STATUS'] === 'N',
        "log"         => array_map(fn($l) => [
            "id"          => (int)$l['ID'],
            "date"        => $l['LDT'],
            "description" => (string)$l['QDESCR'],
            "user"        => $l['USER_NAME'] ?: $l['CHG_BY'],
            "documents"   => $docsByLog[(string)$l['ID']] ?? [],
        ], $log),
    ];
}

/** Cleans a text field and checks it against its column size; returns [value, error]. */
function devText($value, string $table, string $column, string $label, bool $required = true): array
{
    $value = trim(str_replace("\r\n", "\n", (string)$value));
    if ($required && $value === '') {
        return [$value, "Please enter the " . strtolower($label) . "."];
    }
    $max = eppMasterColumnSize($table, $column);
    if ($max && mb_strlen($value) > $max) {
        return [$value, "{$label} can be at most {$max} characters."];
    }
    return [$value, ''];
}

/**
 * The uploaded documents (field "documents[]"), checked: [{tmp, name, ext}].
 * Ends the request with a message when one isn't acceptable.
 */
function devUploadedDocuments(): array
{
    $files = $_FILES['documents'] ?? null;
    if (!$files || !is_array($files['name'] ?? null)) {
        return [];
    }

    $tooBig = "Each document must not be larger than 2 MB.";
    $allowed = "Only PDF, Word, Excel, JPG and PNG files are allowed.";
    $out = [];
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
            apiResponse(false, "A document could not be uploaded. Please try again.", null, 400,
                ['documents' => "A document could not be uploaded."]);
        }
        $original = basename((string)$name);
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if (!isset(DEV_DOC_TYPES[$ext])) {
            apiResponse(false, $allowed, null, 400, ['documents' => $allowed]);
        }
        if (($files['size'][$i] ?? 0) > DEV_DOC_MAX_BYTES) {
            apiResponse(false, $tooBig, null, 400, ['documents' => $tooBig]);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        if (!in_array($mime, DEV_DOC_TYPES[$ext], true)) {
            apiResponse(false, $allowed, null, 400, ['documents' => $allowed]);
        }
        $out[] = ['tmp' => $tmp, 'name' => $original, 'ext' => $ext];
    }

    if (count($out) > DEV_DOC_MAX_FILES) {
        $msg = "Please attach at most " . DEV_DOC_MAX_FILES . " documents.";
        apiResponse(false, $msg, null, 400, ['documents' => $msg]);
    }
    return $out;
}

/**
 * Stores checked documents for a log entry (files + BCS_SUPPORT_Q_LOGDOC rows, not committed).
 * $stored collects the saved file paths so the caller can delete them if the save fails.
 */
function devStoreDocuments(array $docs, int $qid, int $logId, string $empCode, array &$stored): void
{
    if (!$docs) {
        return;
    }
    $relativeDir = DEV_DOC_DIR . '/' . date('Y/m');
    $dir = documentRootPath($relativeDir);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Unable to create the folder " . $relativeDir);
    }
    $labelMax = eppMasterColumnSize('BCS_SUPPORT_Q_LOGDOC', 'DOC_LABEL') ?: 100;

    foreach ($docs as $doc) {
        // Stored under a random name: the uploaded name can't overwrite or reach other files.
        $relativePath = $relativeDir . '/dev_' . bin2hex(random_bytes(12)) . '.' . $doc['ext'];
        if (!move_uploaded_file($doc['tmp'], documentRootPath($relativePath))) {
            throw new RuntimeException("Unable to store the uploaded document.");
        }
        $stored[] = $relativePath;

        $binds = [
            ':p_qid' => $qid, ':p_log_id' => $logId, ':p_label' => mb_substr($doc['name'], 0, $labelMax),
            ':p_path' => $relativePath, ':p_emp_code' => $empCode,
        ];
        eppMasterExec(
            "INSERT INTO BCS_SUPPORT_Q_LOGDOC (QID, QLOGID, DOC_LABEL, DOC_PATH, CHG_ON, CHG_BY)
             VALUES (:p_qid, :p_log_id, :p_label, :p_path, SYSDATE, :p_emp_code)",
            $binds
        );
    }
}

/** Removes files stored by a save that failed. */
function devDeleteStored(array $stored): void
{
    foreach ($stored as $path) {
        if (strpos($path, DEV_DOC_DIR . '/') === 0 && strpos($path, '..') === false && is_file(documentRootPath($path))) {
            @unlink(documentRootPath($path));
        }
    }
}

/** Adds a log entry (not committed); returns its ID. */
function devAddLog(int $qid, string $text, string $empCode): int
{
    $binds = [':p_qid' => $qid, ':p_descr' => $text, ':p_emp_code' => $empCode, ':p_new_id' => null];
    eppMasterExec(
        "INSERT INTO BCS_SUPPORT_Q_LOG (QID, QLOG_DATE, QDESCR, CHG_ON, CHG_BY)
         VALUES (:p_qid, SYSDATE, :p_descr, SYSDATE, :p_emp_code)
         RETURNING ID INTO :p_new_id",
        $binds,
        [':p_new_id']
    );
    return (int)$binds[':p_new_id'];
}

/**
 * WHERE clause + binds for the List tab filters (also used by the report):
 * { from, to (YYYY-MM-DD), type, status, pointNo }. pointNo alone ignores the rest (as before).
 * A user gets their own points; administrators everyone's. Stops with 400 on bad filters.
 */
function devListWhere(string $empCode, array $src): array
{
    $isoDate = function ($value, string $label) {
        $value = trim((string)$value);
        $d = DateTime::createFromFormat('Y-m-d', $value);
        if (!$d || $d->format('Y-m-d') !== $value) {
            apiResponse(false, "Please select a valid {$label}.", null, 400);
        }
        return $value;
    };

    $pointNo = trim((string)($src['pointNo'] ?? ''));
    $where = [];
    $binds = [];

    if ($pointNo !== '') {
        if (!ctype_digit($pointNo)) {
            apiResponse(false, "Point No must be a number.", null, 400, ['pointNo' => "Point No must be a number."]);
        }
        $where[] = "Q.ID = :p_id";
        $binds[':p_id'] = (int)$pointNo;
    } else {
        $from = $isoDate($src['from'] ?? '', 'from date');
        $to = $isoDate($src['to'] ?? '', 'to date');
        if ($from > $to) {
            apiResponse(false, "From Date can't be after To Date.", null, 400, ['to' => "To Date can't be before From Date."]);
        }
        $where[] = "Q.QDATE >= TO_DATE(:p_from, 'YYYY-MM-DD') AND Q.QDATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1";
        $binds += [':p_from' => $from, ':p_to' => $to];

        $type = strtoupper(trim((string)($src['type'] ?? '')));
        if ($type !== '') {
            if (!isset(DEV_TYPES[$type])) apiResponse(false, "Invalid type.", null, 400);
            $where[] = "Q.QTYPE = :p_type";
            $binds[':p_type'] = $type;
        }
        $status = strtoupper(trim((string)($src['status'] ?? '')));
        if ($status !== '') {
            if (!isset(DEV_STATUS[$status])) apiResponse(false, "Invalid status.", null, 400);
            $where[] = "Q.STATUS = :p_status";
            $binds[':p_status'] = $status;
        }
    }

    if (!devIsAdmin($empCode)) {
        $where[] = "TRIM(Q.CHG_BY) = :p_emp_code";
        $binds[':p_emp_code'] = $empCode;
    }

    return [implode(" AND ", $where), $binds];
}
