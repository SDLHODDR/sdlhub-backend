<?php
/*
 * Address Book: add or change a contact.
 * Request:  POST multipart { id ("" = add), LIST_OWNER, TITLE, NAME, COMPANY, MOBILE_1, MOBILE_2,
 *           PHONE_1, PHONE_2, EMAIL, ADDRESS, AREA, STATE, CITY, PIN, SPEED_DIAL, REMARK, PHOTO (file) }
 * Required, as the old page: list owner, title, name, state, city.
 * Response: { id, rows: [contacts] }; field errors as errors: { FIELD: message }.
 */

require_once __DIR__ . "/addBookCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_ADB_PROC, EPP_ADB_SCREEN, null, true);
$fin = eppAdbFinEntity();
$in = $_POST ?: $data;

$id = trim((string)($in['id'] ?? ''));
if ($id !== '' && !ctype_digit($id)) {
    apiResponse(false, "Contact not found.", null, 404);
}

$sizes = eppAdbSizes();
$v = [];
$errors = [];
foreach (EPP_ADB_TEXT as $k) {
    $v[$k] = $k === 'EMAIL' ? mb_strtolower(trim((string)($in[$k] ?? ''))) : eppItemText($in[$k] ?? '');
    if (isset($sizes[$k]) && mb_strlen($v[$k]) > $sizes[$k]) {
        $errors[$k] = "At most {$sizes[$k]} characters.";
    }
}
foreach (EPP_ADB_NUMS as $k => $max) {
    $v[$k] = preg_replace('/\s+/', '', (string)($in[$k] ?? ''));
    if ($v[$k] !== '' && !preg_match('/^\d{1,' . $max . '}$/', $v[$k])) {
        $errors[$k] = "Digits only, at most {$max}.";
    }
}
foreach (EPP_ADB_PICKS as $k) {
    $v[$k] = trim((string)($in[$k] ?? ''));
    if ($v[$k] !== '' && !ctype_digit($v[$k])) {
        $errors[$k] = "Invalid value.";
    }
}
if ($v['PIN'] !== '' && !preg_match('/^\d+$/', $v['PIN'])) {
    $errors['PIN'] = "Digits only.";
}
if ($v['EMAIL'] !== '' && !isset($errors['EMAIL']) && !filter_var($v['EMAIL'], FILTER_VALIDATE_EMAIL)) {
    $errors['EMAIL'] = "Please enter a valid e-mail.";
}
$need = ['LIST_OWNER' => "Please select the list owner.", 'TITLE' => "Please select the title.", 'NAME' => "Please enter the name.",
    'STATE' => "Please select the state.", 'CITY' => "Please enter the city."];
foreach ($need as $k => $msg) {
    if ($v[$k] === '' && !isset($errors[$k])) {
        $errors[$k] = $msg;
    }
}
// Picks must be from the lists.
$opts = eppAdbOptions();
foreach (['LIST_OWNER' => 'owners', 'TITLE' => 'titles', 'STATE' => 'states'] as $k => $list) {
    if ($v[$k] !== '' && !isset($errors[$k]) && !in_array($v[$k], array_column($opts[$list], 'value'), true)) {
        $errors[$k] = "Please select from the list.";
    }
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}
$photo = eppUploadFiles('PHOTO', EPP_UPLOAD_IMAGES, 1)[0] ?? null;

$old = null;
if ($id !== '') {
    $old = multiRec("SELECT PHOTO FROM BCS_ADD_BOOK WHERE ID = :p_id AND FIN_ENTITY = :p_fin", [':p_id' => $id, ':p_fin' => $fin]);
    if (!$old) {
        apiResponse(false, "This contact is not in your company's address book.", null, 404);
    }
}

$stored = '';
try {
    $binds = [];
    foreach (array_merge(EPP_ADB_TEXT, array_keys(EPP_ADB_NUMS), EPP_ADB_PICKS) as $k) {
        $binds[":p_" . strtolower($k)] = $v[$k];
    }
    $binds[':p_fin'] = $fin;
    $binds[':p_by'] = mb_substr(mb_strtoupper($empCode), 0, 20);
    $cols = "TITLE = TO_NUMBER(:p_title), NAME = :p_name, COMPANY = :p_company, MOBILE_1 = TO_NUMBER(:p_mobile_1),
             MOBILE_2 = TO_NUMBER(:p_mobile_2), PHONE_1 = TO_NUMBER(:p_phone_1), PHONE_2 = TO_NUMBER(:p_phone_2),
             CITY = :p_city, AREA = :p_area, STATE = TO_NUMBER(:p_state), PIN = :p_pin, LIST_OWNER = TO_NUMBER(:p_list_owner),
             EMAIL = :p_email, SPEED_DIAL = :p_speed_dial, REMARK = :p_remark, ADDRESS = :p_address,
             FIN_ENTITY = :p_fin, CHG_ON = SYSDATE, CHG_BY = :p_by";

    if ($id !== '') {
        $binds[':p_id'] = $id;
        eppItemExec("UPDATE BCS_ADD_BOOK SET {$cols} WHERE ID = :p_id", $binds);
        $msg = "Contact updated.";
    } else {
        $binds[':p_new'] = '';
        $stmt = oci_parse($sql___func___con,
            "INSERT INTO BCS_ADD_BOOK (TITLE, NAME, COMPANY, MOBILE_1, MOBILE_2, PHONE_1, PHONE_2, CITY, AREA, STATE, PIN,
                                       LIST_OWNER, EMAIL, SPEED_DIAL, REMARK, ADDRESS, FIN_ENTITY, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_title), :p_name, :p_company, TO_NUMBER(:p_mobile_1), TO_NUMBER(:p_mobile_2),
                     TO_NUMBER(:p_phone_1), TO_NUMBER(:p_phone_2), :p_city, :p_area, TO_NUMBER(:p_state), :p_pin,
                     TO_NUMBER(:p_list_owner), :p_email, :p_speed_dial, :p_remark, :p_address, :p_fin, SYSDATE, :p_by)
             RETURNING ID INTO :p_new");
        foreach ($binds as $name => $value) {
            if ($name === ':p_new') {
                oci_bind_by_name($stmt, $name, $binds[$name], 40);
            } else {
                oci_bind_by_name($stmt, $name, $binds[$name]);
            }
        }
        if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
            throw new RuntimeException(oci_error($stmt)['message'] ?? 'Unable to save.');
        }
        oci_free_statement($stmt);
        $id = trim((string)$binds[':p_new']);
        $msg = "Contact saved.";
    }

    if ($photo) {
        $stored = eppUploadStore($photo, 'addbook', '');
        if (strlen($stored) > ($sizes['PHOTO'] ?? 50)) {
            throw new RuntimeException("Photo path too long: {$stored}");
        }
        $pb = [':p_photo' => $stored, ':p_id' => $id];
        eppItemExec("UPDATE BCS_ADD_BOOK SET PHOTO = :p_photo WHERE ID = :p_id", $pb);
    }

    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    if ($photo && $old) {
        eppUploadDelete([eppAdbStr($old[0]['PHOTO'])]);
    }
    apiResponse(true, $msg, ['id' => $id, 'rows' => eppAdbList($fin)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    eppUploadDelete([$stored]);
    error_log("saveAddBook: " . $e->getMessage());
    apiResponse(false, "Unable to save the contact.", null, 500);
}
