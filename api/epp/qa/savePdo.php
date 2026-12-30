<?php
/*
 * PDO Entry: the holder's changes.
 * Request:  POST { action: "save" | "send", ref ("" = a new complaint), step, ...the step's fields }
 *             step entry  (new / 1):  the complaint; send needs the HCS person -> 2, task "pdo_hcs"
 *             step toQc   (2, HCS):   the complaint + recDate, qcEmp; send -> 4, task "pdo_qc"
 *             step qc     (4, QC):    qcRemark, oplRemark; send -> 6, task "pdo_hcs"
 *             step toMkt  (6, HCS):   mktEmp, action, dmRemark; send -> 8, task "pdo_mkt"
 *             step mkt    (8, Mktg):  sstk, creditNote + cnDate | soNo + invoiceNo + invoiceDate, msgToHcs; send -> 10, "pdo_hcs"
 *             step close  (10, HCS):  newMfgDate, replDate, newBatchNo, replBy (a replacement), closeRemarks; send -> 14 closed
 *           POST { action: "deleteDoc", ref, docId }
 * Response: the complaint, as getPdo.php?ref= ({ pdo, chosen, can, docKinds, docs })
 * Errors:   the fields' names
 */

require_once __DIR__ . "/pdoCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** Collects field checks for one request. */
final class EppPdoIn
{
    public array $errors = [];
    public array $v = [];

    public function __construct(private array $data, private array $sizes)
    {
    }

    public function text(string $k, string $label, bool $req, ?int $max = null, bool $upper = false): string
    {
        $v = eppPdoT($this->data[$k] ?? '');
        if ($upper) {
            $v = mb_strtoupper($v);
        }
        $max ??= $this->sizes[$k] ?? 100;
        if ($v === '' && $req) {
            $this->errors[$k] ??= "Please enter the {$label}.";
        } elseif (mb_strlen($v) > $max) {
            $this->errors[$k] ??= ucfirst($label) . " can be at most {$max} characters.";
        }
        return $this->v[$k] = $v;
    }

    /** A multi-line text (line breaks kept). */
    public function area(string $k, string $label, bool $req): string
    {
        $v = trim(str_replace("\r\n", "\n", (string)($this->data[$k] ?? '')));
        $max = $this->sizes[$k] ?? 1000;
        if ($v === '' && $req) {
            $this->errors[$k] ??= "Please enter the {$label}.";
        } elseif (mb_strlen($v) > $max) {
            $this->errors[$k] ??= ucfirst($label) . " can be at most {$max} characters.";
        }
        return $this->v[$k] = $v;
    }

    public function pick(string $k, string $label, bool $req, array $allowed): string
    {
        $v = eppPdoT($this->data[$k] ?? '');
        if ($v === '') {
            if ($req) {
                $this->errors[$k] ??= "Please choose the {$label}.";
            }
        } elseif ($allowed && !in_array($v, $allowed, true)) {
            $this->errors[$k] ??= "Please choose a valid {$label}.";
        }
        return $this->v[$k] = $v;
    }

    /** A date (YYYY-MM-DD), not after today unless $future. */
    public function date(string $k, string $label, bool $req, bool $future = false): string
    {
        $raw = trim((string)($this->data[$k] ?? ''));
        $v = eppAdiDate($raw);
        if ($raw === '') {
            if ($req) {
                $this->errors[$k] ??= "Please enter the {$label}.";
            }
        } elseif ($v === '') {
            $this->errors[$k] ??= "Please enter a valid {$label}.";
        } elseif (!$future && $v > date('Y-m-d')) {
            $this->errors[$k] ??= ucfirst($label) . " can't be after today.";
        }
        return $this->v[$k] = $v;
    }

    /** A phone number: digits (a leading + when the column is text), 7 to its size. */
    public function phone(string $k, string $label, bool $req, bool $isText): string
    {
        $v = preg_replace('/[\s-]/', '', (string)($this->data[$k] ?? ''));
        $max = $isText ? ($this->sizes[$k] ?? 15) : 10;
        if ($v === '') {
            if ($req) {
                $this->errors[$k] ??= "Please enter the {$label}.";
            }
        } elseif (!preg_match($isText ? '/^\+?\d+$/' : '/^\d+$/', $v) || strlen(ltrim($v, '+')) < 7 || strlen($v) > $max) {
            $this->errors[$k] ??= "Please enter a valid {$label} (7 to {$max} digits).";
        }
        return $this->v[$k] = $v;
    }

    public function raw(string $k): string
    {
        return trim((string)($this->data[$k] ?? ''));
    }

    public function stop(): void
    {
        if ($this->errors) {
            apiResponse(false, reset($this->errors), null, 400, $this->errors);
        }
    }
}

/** Whether an employee is active (and in $dept when given). */
function eppPdoEmpOk(string $code, string $dept = '', bool $k1Fin = false): bool
{
    $binds = [':p_emp' => $code];
    $extra = '';
    if ($dept !== '') {
        $extra .= " AND E.DEPT_CODE = :p_dept";
        $binds[':p_dept'] = $dept;
    }
    if ($k1Fin) {
        $extra .= " AND E.CADRE = 'K1' AND E.PAY_SITE IN (SELECT SITE_CODE FROM BCS_SITE WHERE FIN_ENTITY = :p_fin)";
        $binds[':p_fin'] = eppPdoFin();
    }
    return (bool)multiRec("SELECT 1 AS OK FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = :p_emp AND E.STATUS = 'A'{$extra}", $binds);
}

/** Checks the complaint's own fields (entry; HCS may correct them at step toQc). Returns the values. */
function eppPdoEntryIn(EppPdoIn $in, bool $sending, array $sizesRaw): array
{
    $isText = is_int($sizesRaw['BCS_PDO']['CONSUMER_CONTACT'] ?? null);
    $isText2 = is_int($sizesRaw['BCS_PDO']['CONSUMER_ALTER_CONTACT'] ?? null);
    $in->text('consName', 'consumer name', true);
    $in->phone('consContact', 'consumer contact', false, $isText);
    $in->phone('consContact2', 'alternate contact', false, $isText2);
    $email = $in->text('consEmail', 'consumer email', false);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $in->errors['consEmail'] ??= "Please enter a valid consumer email.";
    }
    $in->area('consAddress', 'consumer address', true);
    $in->pick('nature', 'nature of complaint', false, EPP_PDO_NATURES);
    $in->pick('source', 'complaint source', true, array_keys(EPP_PDO_SOURCES));
    $in->pick('received', '"physical PDO received"', false, ['Yes', 'No']);
    $in->area('complaint', 'complaint description', true);
    $in->date('compDate', 'complaint date', true);

    $product = $in->pick('product', 'product', $sending, []);
    $division = '';
    if ($product !== '') {
        $item = multiRec("SELECT PHY_ATTRIB_4 FROM BCS_ITEM WHERE ITEM_CODE = :p_item AND STATUS = 'A'", [':p_item' => $product])[0] ?? null;
        if (!$item) {
            $in->errors['product'] ??= "Product {$product} wasn't found.";
        } else {
            $division = EPP_PDO_DIVISIONS[eppPdoT($item['PHY_ATTRIB_4'])] ?? '';
        }
    }
    $in->v['division'] = $division;

    $regions = array_column(eppPdoOptions()['regions'], 'value');
    $in->pick('region', 'region', false, $regions);
    if ($regions === []) {
        $in->text('region', 'region', false, null, true);
    }
    $in->text('hq', 'HQ', false, null, true);
    $mgr = $in->pick('manager', 'concern manager', false, []);
    if ($mgr !== '' && !eppPdoEmpOk($mgr, '', true)) {
        $in->errors['manager'] ??= "Please choose an active concern manager (cadre K1) of this company.";
    }
    $in->text('batchNo', 'product batch', false, null, true);
    $mfg = $in->date('mfgDate', 'MFG date', false);
    $comp = $in->v['compDate'];
    if ($mfg !== '' && $comp !== '' && $mfg > $comp) {
        $in->errors['mfgDate'] ??= "The MFG date can't be after the complaint date.";
    }
    $units = $in->v['units'] = $in->raw('units');
    if ($units !== '' && (!ctype_digit($units) || strlen($units) > 9)) {
        $in->errors['units'] ??= "Please enter the units as a whole number.";
    }
    $in->text('store', 'purchase store name', false);
    $hcs = $in->pick('hcsEmp', 'HCS person the PDO goes to', $sending, []);
    if ($hcs !== '' && !eppPdoEmpOk($hcs, EPP_PDO_DEPT_HCS)) {
        $in->errors['hcsEmp'] ??= "Please choose an active HCS employee.";
    }
    return $in->v;
}

/** Saves the complaint's own fields (insert when $ref is ''). Returns the REF_NO. */
function eppPdoSaveEntry(string $ref, array $v, string $empCode): string
{
    $by = mb_substr(mb_strtoupper($empCode), 0, 20);
    $n = fn($x) => $x === '' ? null : $x;
    $b = [
        ':p_name' => mb_convert_case($v['consName'], MB_CASE_TITLE), ':p_ph1' => $n($v['consContact']),
        ':p_ph2' => $n($v['consContact2']), ':p_mail' => $n($v['consEmail']), ':p_addr' => $v['consAddress'],
        ':p_nat' => $n($v['nature']), ':p_src' => $v['source'], ':p_rcv' => $n($v['received']), ':p_desc' => $v['complaint'],
        ':p_cdt' => $v['compDate'], ':p_prod' => $n($v['product']), ':p_div' => $n($v['division']), ':p_reg' => $n($v['region']),
        ':p_hq' => $n($v['hq']), ':p_mgr' => $n($v['manager']), ':p_bat' => $n($v['batchNo']), ':p_mfg' => $n($v['mfgDate']),
        ':p_unit' => $n($v['units']), ':p_store' => $n($v['store']), ':p_hcs' => $n($v['hcsEmp']), ':p_chg' => $by,
    ];
    $set = "CONSUMER_NAME = :p_name, CONSUMER_CONTACT = :p_ph1, CONSUMER_ALTER_CONTACT = :p_ph2, CONSUMER_EMAIL = :p_mail,
            CONSUMER_ADDRESS = :p_addr, NATURE_OF_COMPLAINT = :p_nat, COMPLAINT_SOURCE = :p_src, PDO_RECEIVED = :p_rcv,
            COMPLAIN_DESC = :p_desc, COMPLAIN_DATE = TO_DATE(:p_cdt, 'YYYY-MM-DD'), PRODUCT_CODE = :p_prod, PDO_DIVISION = :p_div,
            PDO_REGION = :p_reg, HQ = :p_hq, PDO_CONCERN_MANAGER = :p_mgr, PRODUCT_BATCH_NO = :p_bat,
            PRODUCT_MNF_DATE = TO_DATE(:p_mfg, 'YYYY-MM-DD'), PRODUCT_UNIT = TO_NUMBER(:p_unit), PRODUCT_PURCHASED_FROM = :p_store,
            PDO_FWD_TO_HCS = :p_hcs, CHG_ON = SYSDATE, CHG_BY = :p_chg";
    if ($ref !== '') {
        $b[':p_ref'] = $ref;
        eppTaskExec("UPDATE BCS_PDO SET {$set} WHERE REF_NO = :p_ref", $b);
        return $ref;
    }
    $seq = (string)(multiRec("SELECT TO_CHAR(BCS_PDO_SEQ.NEXTVAL) AS N FROM DUAL", [])[0]['N'] ?? '');
    if ($seq === '') {
        throw new RuntimeException("BCS_PDO_SEQ gave no number.");
    }
    $ref = $seq . date('my') . $v['source'];
    $b += [':p_id' => $seq, ':p_ref' => $ref];
    eppTaskExec(
        "INSERT INTO BCS_PDO (ID, REF_NO, CONSUMER_NAME, CONSUMER_CONTACT, CONSUMER_ALTER_CONTACT, CONSUMER_EMAIL, CONSUMER_ADDRESS,
                              NATURE_OF_COMPLAINT, COMPLAINT_SOURCE, PDO_RECEIVED, COMPLAIN_DESC, COMPLAIN_DATE, PRODUCT_CODE,
                              PDO_DIVISION, PDO_REGION, HQ, PDO_CONCERN_MANAGER, PRODUCT_BATCH_NO, PRODUCT_MNF_DATE, PRODUCT_UNIT,
                              PRODUCT_PURCHASED_FROM, PDO_FWD_TO_HCS, CHG_ON, CHG_BY, PDO_REGISTER_FROM, PDO_REGISTER_DATE, PDO_STATUS)
         VALUES (TO_NUMBER(:p_id), :p_ref, :p_name, :p_ph1, :p_ph2, :p_mail, :p_addr, :p_nat, :p_src, :p_rcv, :p_desc,
                 TO_DATE(:p_cdt, 'YYYY-MM-DD'), :p_prod, :p_div, :p_reg, :p_hq, :p_mgr, :p_bat, TO_DATE(:p_mfg, 'YYYY-MM-DD'),
                 TO_NUMBER(:p_unit), :p_store, :p_hcs, SYSDATE, :p_chg, 'EPP', TRUNC(SYSDATE), 1)",
        $b
    );
    $d = [':p_ref' => $ref, ':p_by' => $by, ':p_by2' => $by];
    eppTaskExec("INSERT INTO BCS_PDO_DETAILS (REF_NO, CREATED_BY, CHG_ON, CHG_BY) VALUES (:p_ref, :p_by, SYSDATE, :p_by2)", $d);
    return $ref;
}

/** Runs an UPDATE of BCS_PDO_DETAILS ($set uses the binds) and stamps the complaint's change. */
function eppPdoSaveDetails(string $ref, string $set, array $binds, string $empCode): void
{
    $by = mb_substr(mb_strtoupper($empCode), 0, 20);
    $binds += [':p_ref' => $ref, ':p_chg' => $by];
    eppTaskExec("UPDATE BCS_PDO_DETAILS SET {$set}, CHG_ON = SYSDATE, CHG_BY = :p_chg WHERE REF_NO = :p_ref", $binds);
    $p = [':p_ref' => $ref, ':p_chg' => $by];
    eppTaskExec("UPDATE BCS_PDO SET CHG_ON = SYSDATE, CHG_BY = :p_chg WHERE REF_NO = :p_ref", $p);
}

function eppPdoSetStatus(string $ref, int $status, bool $end = false): void
{
    $b = [':p_st' => (string)$status, ':p_ref' => $ref];
    eppTaskExec("UPDATE BCS_PDO SET PDO_STATUS = TO_NUMBER(:p_st)" . ($end ? ", PDO_END_DATE = TRUNC(SYSDATE)" : "") . " WHERE REF_NO = :p_ref", $b);
}

/** The Hub task's description. */
function eppPdoDesc(string $ref): string
{
    $r = eppPdoRow($ref);
    $product = eppPdoT($r['PRODUCT_NAME'] ?? '') ?: eppPdoT($r['PRODUCT_CODE'] ?? '');
    return "PDO {$ref} - " . eppPdoT($r['CONSUMER_NAME'] ?? '') . ($product === '' ? '' : " - {$product}");
}

try {
    $access = eppPdoAccess($empCode);
    $action = (string)($data['action'] ?? '');
    $ref = mb_strtoupper(trim((string)($data['ref'] ?? '')));
    $sizes = eppPdoSizes();
    $sizesRaw = eppVndSizes(['BCS_PDO', 'BCS_PDO_DETAILS', 'BCS_PDO_DOC']);
    if (empty($sizesRaw['BCS_PDO_DETAILS']) || empty($sizesRaw['BCS_PDO_DOC'])) {
        apiResponse(false, "PDO Entry isn't set up yet (BCS_PDO_DETAILS / BCS_PDO_DOC are missing).", null, 409);
    }

    // ---- remove an attachment
    if ($action === 'deleteDoc') {
        $loaded = $ref === '' ? null : eppPdoLoad($ref, $empCode);
        if (!$loaded) {
            apiResponse(false, "PDO {$ref} wasn't found.", null, 404);
        }
        $docId = trim((string)($data['docId'] ?? ''));
        $doc = ctype_digit($docId) ? (multiRec(
            "SELECT DOC_KIND, DOC_PATH FROM BCS_PDO_DOC WHERE ID = TO_NUMBER(:p_id) AND REF_NO = :p_ref",
            [':p_id' => $docId, ':p_ref' => $ref]
        )[0] ?? null) : null;
        if (!$doc) {
            apiResponse(false, "This attachment no longer exists.", null, 404);
        }
        if (!in_array(eppPdoT($doc['DOC_KIND']), $loaded['docKinds'], true)) {
            apiResponse(false, "You can't remove this attachment.", null, 403);
        }
        $b = [':p_id' => $docId];
        eppTaskExec("DELETE FROM BCS_PDO_DOC WHERE ID = TO_NUMBER(:p_id)", $b);
        oci_commit($sql___func___con);
        $full = eppPdoDocPath(trim((string)$doc['DOC_PATH']));
        if ($full !== '' && is_file($full)) {
            @unlink($full);
        }
        apiResponse(true, "Attachment removed.", eppPdoLoad($ref, $empCode));
    }

    if (!in_array($action, ['save', 'send'], true)) {
        apiResponse(false, "Invalid action.", null, 400);
    }
    $sending = $action === 'send';
    $step = (string)($data['step'] ?? '');

    if ($sending) {
        foreach (EPP_PDO_TASKS as $g) {
            if (!eppTaskMaster($g)) {
                apiResponse(false, "The PDO tasks aren't set up yet (task '{$g}' is missing in BCS_TASK_MASTER).", null, 409);
            }
        }
    }

    // ---- the part this user holds
    $r = null;
    if ($ref === '') {
        if ($access !== 'edit') {
            apiResponse(false, "You can't register a PDO.", null, 403);
        }
        $can = 'entry';
    } else {
        $lock = [':p_ref' => $ref];
        if (eppTaskExec("UPDATE BCS_PDO SET PDO_STATUS = PDO_STATUS WHERE REF_NO = :p_ref", $lock) !== 1) {
            apiResponse(false, "PDO {$ref} wasn't found.", null, 404);
        }
        $r = eppPdoRow($ref);
        $can = eppPdoCan($r, $empCode);
        if ($can === '') {
            apiResponse(false, (int)$r['STATUS'] === 14
                ? "PDO {$ref} is closed: it can't be changed."
                : "PDO {$ref} isn't with you now, so you can't change it. Please reload.", null, 409);
        }
    }
    if ($step !== $can) {
        apiResponse(false, "PDO {$ref} has moved on to another step. Please reload.", null, 409);
    }

    $in = new EppPdoIn($data, $sizes);
    $msg = '';

    switch ($can) {
        case 'entry':
            $v = eppPdoEntryIn($in, $sending, $sizesRaw);
            $in->stop();
            $ref = eppPdoSaveEntry($ref, $v, $empCode);
            $msg = "PDO {$ref} saved.";
            if ($sending) {
                eppPdoSetStatus($ref, 2);
                eppPdoCloseTasks($ref, $empCode);
                eppPdoRaise('hcs', $ref, eppPdoDesc($ref), $v['hcsEmp'], $empCode);
                $msg = "PDO {$ref} sent to HCS.";
            }
            break;

        case 'toQc':
            $v = eppPdoEntryIn($in, true, $sizesRaw);
            $rec = $in->date('recDate', 'PDO received date', false);
            $qc = $in->pick('qcEmp', 'QC person', $sending, []);
            if ($qc !== '' && !eppPdoEmpOk($qc, EPP_PDO_DEPT_QC)) {
                $in->errors['qcEmp'] ??= "Please choose an active QC employee.";
            }
            if ($rec !== '' && $v['compDate'] !== '' && $rec < $v['compDate']) {
                $in->errors['recDate'] ??= "The received date can't be before the complaint date.";
            }
            $in->stop();
            eppPdoSaveEntry($ref, $v, $empCode);
            eppPdoSaveDetails($ref, "PDO_REC_DATE = TO_DATE(:p_rec, 'YYYY-MM-DD'), PDO_FWD_TO_QC = :p_qc, CHG_BY_HCS = :p_hby"
                . ($sending ? ", PDO_FW_TO_QC_DATE = TRUNC(SYSDATE)" : ""),
                [':p_rec' => $rec === '' ? null : $rec, ':p_qc' => $qc === '' ? null : $qc, ':p_hby' => mb_strtoupper($empCode)], $empCode);
            $msg = "PDO {$ref} saved.";
            if ($sending) {
                eppPdoSetStatus($ref, 4);
                eppPdoCloseTasks($ref, $empCode);
                eppPdoRaise('qc', $ref, eppPdoDesc($ref), $qc, $empCode);
                $msg = "PDO {$ref} forwarded to QC.";
            }
            break;

        case 'qc':
            $qcRemark = $in->area('qcRemark', 'SDL QC observation', $sending);
            $opl = $in->area('oplRemark', 'OPL QC observation', false);
            $in->stop();
            eppPdoSaveDetails($ref, "QC_REMARK_TO_HCS = :p_qr, OPL_QC_REMARK = :p_opl, CHG_BY_QC = :p_qby"
                . ($sending ? ", QC_REMARK_DATE = TRUNC(SYSDATE)" : ""),
                [':p_qr' => $qcRemark === '' ? null : $qcRemark, ':p_opl' => $opl === '' ? null : $opl, ':p_qby' => mb_strtoupper($empCode)], $empCode);
            $msg = "PDO {$ref} saved.";
            if ($sending) {
                eppPdoSetStatus($ref, 6);
                eppPdoCloseTasks($ref, $empCode);
                eppPdoRaise('hcs', $ref, eppPdoDesc($ref), eppPdoT($r['PDO_FWD_TO_HCS']), $empCode);
                $msg = "PDO {$ref} sent back to HCS.";
            }
            break;

        case 'toMkt':
            $mkt = $in->pick('mktEmp', 'Marketing person', $sending, []);
            if ($mkt !== '' && !eppPdoEmpOk($mkt)) {
                $in->errors['mktEmp'] ??= "Please choose an active employee.";
            }
            $act = $in->pick('action', 'HCS remark to Marketing', $sending, EPP_PDO_ACTIONS);
            $dm = $in->area('dmRemark', 'remark for DM', false);
            $in->stop();
            eppPdoSaveDetails($ref, "PDO_FWD_TO_MRKT = :p_mkt, HCS_REMARK_TO_MRKT = :p_act, REMARK_DM = :p_dm, CHG_BY_HCS = :p_hby"
                . ($sending ? ", SENT_TO_MRKT_DATE = TRUNC(SYSDATE)" : ""),
                [':p_mkt' => $mkt === '' ? null : $mkt, ':p_act' => $act === '' ? null : $act, ':p_dm' => $dm === '' ? null : $dm,
                 ':p_hby' => mb_strtoupper($empCode)], $empCode);
            $msg = "PDO {$ref} saved.";
            if ($sending) {
                eppPdoSetStatus($ref, 8);
                eppPdoCloseTasks($ref, $empCode);
                eppPdoRaise('mkt', $ref, eppPdoDesc($ref), $mkt, $empCode);
                $msg = "PDO {$ref} forwarded to Marketing.";
            }
            break;

        case 'mkt':
            $replace = eppPdoT($r['HCS_REMARK_TO_MRKT']) === 'Provide Replacement';
            $sstk = $in->pick('sstk', 'super stockist', $sending, []);
            if ($sstk !== '' && !multiRec("SELECT 1 AS OK FROM BCS_CUSTOMER WHERE CUST_CODE = :p_c AND STATUS = 'A'", [':p_c' => $sstk])) {
                $in->errors['sstk'] ??= "Please choose an active super stockist.";
            }
            $cn = $in->text('creditNote', 'credit note', $sending && !$replace, null, true);
            $cnDate = $in->date('cnDate', 'credit note date', $sending && !$replace);
            $so = $in->text('soNo', 'sales order number', $sending && $replace, null, true);
            $inv = $in->text('invoiceNo', 'invoice number', $sending && $replace, null, true);
            $invDate = $in->date('invoiceDate', 'invoice date', $sending && $replace);
            $msgHcs = $in->area('msgToHcs', 'message to HCS', false);
            $in->stop();
            $nul = fn($x) => $x === '' ? null : $x;
            eppPdoSaveDetails($ref, "SSTK = :p_sstk, CREDIT_NOTE = :p_cn, CREDIT_NOTE_DATE = TO_DATE(:p_cnd, 'YYYY-MM-DD'), SALES_ORDER_NO = :p_so,
                                     INVOICE_NO = :p_inv, INVOICE_DATE = TO_DATE(:p_invd, 'YYYY-MM-DD'), MSG_TO_HCS = :p_msg, CHG_BY_MRKT = :p_mby"
                . ($sending ? ", MRKT_REMARK_DATE = TRUNC(SYSDATE)" : ""),
                [':p_sstk' => $nul($sstk), ':p_cn' => $replace ? null : $nul($cn), ':p_cnd' => $replace ? null : $nul($cnDate),
                 ':p_so' => $replace ? $nul($so) : null, ':p_inv' => $replace ? $nul($inv) : null, ':p_invd' => $replace ? $nul($invDate) : null,
                 ':p_msg' => $nul($msgHcs), ':p_mby' => mb_strtoupper($empCode)], $empCode);
            $msg = "PDO {$ref} saved.";
            if ($sending) {
                eppPdoSetStatus($ref, 10);
                eppPdoCloseTasks($ref, $empCode);
                eppPdoRaise('hcs', $ref, eppPdoDesc($ref), eppPdoT($r['PDO_FWD_TO_HCS']), $empCode);
                $msg = "PDO {$ref} sent back to HCS.";
            }
            break;

        case 'close':
            $replace = eppPdoT($r['HCS_REMARK_TO_MRKT']) === 'Provide Replacement';
            $newMfg = $in->date('newMfgDate', 'MFG date of the replacement', $sending && $replace);
            $replDate = $in->date('replDate', 'replacement date', $sending && $replace);
            $newBatch = $in->text('newBatchNo', 'new product batch number', $sending && $replace, null, true);
            $replBy = $in->pick('replBy', '"replacement given by"', $sending && $replace, []);
            if ($replBy !== '' && !eppPdoEmpOk($replBy, EPP_PDO_DEPT_QC)) {
                $in->errors['replBy'] ??= "Please choose an active QC employee.";
            }
            $closeRem = $in->area('closeRemarks', 'closing remarks', $sending);
            $in->stop();
            $nul = fn($x) => $x === '' ? null : $x;
            eppPdoSaveDetails($ref, "NEW_PRD_MFG_DATE = TO_DATE(:p_nmfg, 'YYYY-MM-DD'), REPLACEMENT_DATE = TO_DATE(:p_rdt, 'YYYY-MM-DD'),
                                     NEW_PRODUCT_BATCH_NO = :p_nbat, REPLACEMENT_GIVEN_BY = :p_rby, CLOSE_REMARKS = :p_crem, CHG_BY_HCS = :p_hby"
                . ($sending ? ", FWD_HCS_TO_SFM_DATE = TRUNC(SYSDATE)" : ""),
                [':p_nmfg' => $nul($newMfg), ':p_rdt' => $nul($replDate), ':p_nbat' => $nul($newBatch), ':p_rby' => $nul($replBy),
                 ':p_crem' => $nul($closeRem), ':p_hby' => mb_strtoupper($empCode)], $empCode);
            $msg = "PDO {$ref} saved.";
            if ($sending) {
                eppPdoSetStatus($ref, 14, true);
                eppPdoCloseTasks($ref, $empCode);
                $msg = "PDO {$ref} closed.";
            }
            break;
    }

    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppPdoLoad($ref, $empCode));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("savePdo: " . $e->getMessage());
    apiResponse(false, "Unable to save the PDO. Please try again.", null, 500);
}
