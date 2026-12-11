<?php
/*
 * Maintenance > Thumb Machine Master (EPT_MACHINE_MASTER).
 * GET  -> list
 * POST { id, name, isNew } -> add (isNew) or rename a machine.
 *
 * ID is the machine's controller number (EPT_BCS_MATRIX_ATTD.MASTERCONTROLLERID), so it is
 * entered by the user, must be unique and cannot be changed later. The attendance log shows
 * MACHINE_NAME as the punch location. No delete: past punches refer to the machine.
 */
require_once __DIR__ . "/mastersCommon.php";
header('Content-Type: application/json');

mastersRequireMenu('eportal/thumb-machine-master', $empCode);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $rows = multiRec("
            SELECT M.ID, M.MACHINE_NAME, TO_CHAR(M.CHG_ON, 'DD-Mon-YYYY') AS CHG_ON, M.CHG_BY,
                   INITCAP(E.FNAME || ' ' || E.LNAME) AS CHG_BY_NAME
              FROM EPT_MACHINE_MASTER M
              LEFT JOIN EPT_HR_EMPLOYEE_INFO E ON E.EMP_CODE = M.CHG_BY
             ORDER BY M.ID");
        apiResponse(true, "Machines loaded.", $rows);
    }

    $idRaw = trim((string)($data['id'] ?? ''));
    $name  = trim((string)($data['name'] ?? ''));
    $isNew = !empty($data['isNew']);

    $errors = [];
    if (!ctype_digit($idRaw) || (int)$idRaw < 1 || strlen($idRaw) > 10) {
        $errors['id'] = "Enter the machine ID (a whole number).";
    }
    if ($name === '') {
        $errors['name'] = "Enter the machine name.";
    } elseif (mastersTooLong($name, 100)) {
        $errors['name'] = "Machine name can be at most 100 characters.";
    }
    if ($errors) {
        apiResponse(false, "Please correct the highlighted fields.", null, 422, $errors);
    }

    $exists = singRec("SELECT ID FROM EPT_MACHINE_MASTER WHERE ID = :id", [':id' => $idRaw]);
    if ($isNew && !empty($exists['ID'])) {
        apiResponse(false, "Machine ID $idRaw already exists.", null, 409, ['id' => "Machine ID $idRaw already exists."]);
    }
    if (!$isNew && empty($exists['ID'])) {
        apiResponse(false, "This machine no longer exists.", null, 404);
    }

    startQry();
    if ($isNew) {
        executeQry("INSERT INTO EPT_MACHINE_MASTER (ID, MACHINE_NAME, CHG_ON, CHG_BY) VALUES (:id, :name, SYSDATE, :chgby)", '', '',
            [':id' => $idRaw, ':name' => $name, ':chgby' => $empCode]);
    } else {
        executeQry("UPDATE EPT_MACHINE_MASTER SET MACHINE_NAME = :name, CHG_ON = SYSDATE, CHG_BY = :chgby WHERE ID = :id", '', '',
            [':id' => $idRaw, ':name' => $name, ':chgby' => $empCode]);
    }
    if (!endQry()) {
        apiResponse(false, "Unable to save the machine. Please try again.", null, 500);
    }
    apiResponse(true, $isNew ? "Machine added." : "Machine updated.");
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'thumbMachines.php');
    apiResponse(false, "Unable to process the request.", null, 500);
}
