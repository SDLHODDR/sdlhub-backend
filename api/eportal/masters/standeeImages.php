<?php
/*
 * Maintenance > Standee Image Master (EPT_STANDEE_IMG): images shown on the reception
 * standee / digital board while SYSDATE is between EFFEC_FROM and EFFEC_TO.
 * GET  -> list (latest first)
 * POST multipart { id?, descr, fromDate: YYYY-MM-DD, toDate: YYYY-MM-DD, status: A|C, image? }
 *      image is required for a new standee, optional on edit (keeps the current one).
 *
 * FILE_PATH keeps the old form "assets/standee/<file>"; the file is stored in STANDEE_PATH.
 * The image is shown for whole days: from 00:00 on the first day to 23:59:59 on the last.
 */
require_once __DIR__ . "/mastersCommon.php";
header('Content-Type: application/json');

mastersRequireMenu('eportal/standee-image-master', $empCode);

const STANDEE_MAX_BYTES = 5 * 1024 * 1024;

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $rows = multiRec("
            SELECT S.ID, S.FILE_PATH, S.DESCR, S.STATUS,
                   TO_CHAR(S.EFFEC_FROM, 'YYYY-MM-DD') AS FROM_DATE,
                   TO_CHAR(S.EFFEC_TO, 'YYYY-MM-DD') AS TO_DATE,
                   CASE WHEN S.STATUS = 'A' AND SYSDATE BETWEEN S.EFFEC_FROM AND S.EFFEC_TO THEN 'Y' ELSE 'N' END AS ON_BOARD,
                   TO_CHAR(S.CHG_ON, 'DD-Mon-YYYY') AS CHG_ON
              FROM EPT_STANDEE_IMG S
             ORDER BY S.EFFEC_FROM DESC NULLS LAST, S.ID DESC");
        apiResponse(true, "Standee images loaded.", $rows);
    }

    $id       = trim((string)($data['id'] ?? ''));
    $descr    = trim((string)($data['descr'] ?? ''));
    $fromDate = trim((string)($data['fromDate'] ?? ''));
    $toDate   = trim((string)($data['toDate'] ?? ''));
    $status   = (string)($data['status'] ?? 'A');
    $upload   = $_FILES['image'] ?? null;
    $hasFile  = $upload && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

    $errors = [];
    if ($id !== '' && !ctype_digit($id)) $errors['id'] = "Invalid standee.";
    if ($descr === '') $errors['descr'] = "Enter a description.";
    elseif (mastersTooLong($descr, 100)) $errors['descr'] = "Description can be at most 100 characters.";
    if (!mastersIsDate($fromDate)) $errors['fromDate'] = "Select the first day to show it.";
    if (!mastersIsDate($toDate)) $errors['toDate'] = "Select the last day to show it.";
    elseif (empty($errors['fromDate']) && $toDate < $fromDate) $errors['toDate'] = "Last day cannot be before the first day.";
    if (!in_array($status, ['A', 'C'], true)) $errors['status'] = "Select the status.";

    $ext = null;
    if ($hasFile) {
        if (($upload['error'] ?? 0) !== UPLOAD_ERR_OK) {
            $errors['image'] = in_array($upload['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? "The image is too large for the server's upload limit."
                : "The image could not be received. Please try again.";
        } elseif ($upload['size'] > STANDEE_MAX_BYTES) {
            $errors['image'] = "The image can be at most 5 MB.";
        } else {
            $info = @getimagesize($upload['tmp_name']);
            $exts = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
            if (!$info || !isset($exts[$info[2]])) {
                $errors['image'] = "Choose a JPG, PNG or WebP image.";
            } else {
                $ext = $exts[$info[2]];
            }
        }
    } elseif ($id === '') {
        $errors['image'] = "Choose the standee image.";
    }
    if ($errors) {
        apiResponse(false, "Please correct the highlighted fields.", null, 422, $errors);
    }

    $current = null;
    if ($id !== '') {
        $current = singRec("SELECT ID, FILE_PATH FROM EPT_STANDEE_IMG WHERE ID = :id", [':id' => $id]);
        if (empty($current['ID'])) {
            apiResponse(false, "This standee no longer exists.", null, 404);
        }
    }

    /* Save the new image (unique name, so old board links / other rows keep working). */
    $filePath = $current['FILE_PATH'] ?? null;
    if ($hasFile) {
        if (empty($_ENV['STANDEE_PATH'])) {
            error_log("standeeImages: STANDEE_PATH is not set in config/env.php");
            apiResponse(false, "Standee folder is not configured on the server. Please contact IT.", null, 500);
        }
        $dir = rtrim((string)$_ENV['STANDEE_PATH'], '/') . '/';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            error_log("standeeImages: cannot create folder {$dir}");
            apiResponse(false, "Standee folder is missing on the server. Please contact IT.", null, 500);
        }
        if (!is_writable($dir)) {
            error_log("standeeImages: folder {$dir} is not writable");
            apiResponse(false, "Standee folder is not writable on the server. Please contact IT.", null, 500);
        }
        $base = preg_replace('/[^A-Za-z0-9_-]+/', '_', pathinfo((string)$upload['name'], PATHINFO_FILENAME));
        $base = trim(substr((string)$base, 0, 60), '_') ?: 'standee';
        $fileName = $base . '_' . date('YmdHis') . '.' . $ext;
        if (!move_uploaded_file($upload['tmp_name'], $dir . $fileName)) {
            error_log("standeeImages: move to {$dir}{$fileName} failed: " . (error_get_last()['message'] ?? ''));
            apiResponse(false, "Unable to save the image. Please try again.", null, 500);
        }
        @chmod($dir . $fileName, 0664);
        $filePath = 'assets/standee/' . $fileName;
    }

    $binds = [
        ':path'  => (string)$filePath,
        ':descr' => $descr,
        ':fr'    => $fromDate,
        ':todt'    => $toDate,
        ':st'    => $status,
        ':chgby'    => $empCode,
    ];

    startQry();
    if ($id !== '') {
        executeQry("
            UPDATE EPT_STANDEE_IMG
               SET FILE_PATH = :path, DESCR = :descr,
                   EFFEC_FROM = TO_DATE(:fr, 'YYYY-MM-DD'),
                   EFFEC_TO = TO_DATE(:todt, 'YYYY-MM-DD') + (86399 / 86400),
                   STATUS = :st, CHG_ON = SYSDATE, CHG_BY = :chgby
             WHERE ID = :id", '', '', $binds + [':id' => $id]);
    } else {
        executeQry("
            INSERT INTO EPT_STANDEE_IMG (ID, FILE_PATH, DESCR, EFFEC_FROM, EFFEC_TO, STATUS, CHG_ON, CHG_BY)
            VALUES (:id, :path, :descr, TO_DATE(:fr, 'YYYY-MM-DD'), TO_DATE(:todt, 'YYYY-MM-DD') + (86399 / 86400), :st, SYSDATE, :chgby)",
            '', '', $binds + [':id' => mastersNewId('EPT_STANDEE_IMG')]);
    }
    if (!endQry()) {
        if (!empty($fileName) && is_file($dir . $fileName)) @unlink($dir . $fileName);   // don't leave an orphan image
        apiResponse(false, "Unable to save the standee. Please try again.", null, 500);
    }
    apiResponse(true, $id !== '' ? "Standee updated." : "Standee added.");
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'standeeImages.php');
    apiResponse(false, "Unable to process the request.", null, 500);
}
