<?php
/*
 * Scheme: the changes. Any change sets the scheme Not Sent (see schemeCommon.php).
 * Request:  POST { action: "save", code, isNew, descr, base, from, upto (YYYY-MM-DD), sites: [site] }   the user's sites
 *           POST { action: "saveItem", code, id ("" = add), series, itemCode, qty, nature C|F, from?, upto? }
 *                  from / upto: the item's own dates, empty = the scheme's
 *           POST { action: "deleteItem", code, id }
 *           POST { action: "send", code }        the "scheme" task
 * Response: { list, scheme, items, sites } (as getScheme.php?code=)
 * Errors:   code, descr, from, upto, sites; series, itemCode, qty, nature, itemFrom, itemUpto; send
 */

require_once __DIR__ . "/schemeCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** Stops with the field errors, if any (nothing saved). */
function eppSchStop(array $e): void
{
    if ($e) {
        global $sql___func___con;
        oci_rollback($sql___func___con);
        apiResponse(false, reset($e), null, 400, $e);
    }
}

/** The scheme row, locked; stops when it isn't there. */
function eppSchRow(string $code): array
{
    $r = $code === '' ? [] : multiRec("SELECT BOM_CODE, DESCR, STATUS FROM BCS_SCHEME_MASTER WHERE BOM_CODE = :p_code", [':p_code' => $code]);
    if (!$r) {
        apiResponse(false, "This scheme wasn't found.", null, 404);
    }
    $b = [':p_code' => $code];
    eppTaskExec("SELECT BOM_CODE FROM BCS_SCHEME_MASTER WHERE BOM_CODE = :p_code FOR UPDATE", $b);
    return $r[0];
}

try {
    eppSchAccess($empCode, true);
    $site = eppSchSite();
    $action = (string)($data['action'] ?? '');
    $code = mb_strtoupper(eppSchT($data['code'] ?? ''));
    $sizes = eppSchSizes();
    $by = eppSchBy($empCode);
    $message = '';

    if ($action === 'save') {
        $isNew = !empty($data['isNew']);
        $e = [];
        if ($isNew) {
            if ($code === '') {
                $e['code'] = "Please enter the scheme code.";
            } elseif (mb_strlen($code) > $sizes['code'] || !preg_match('/^[A-Z0-9][A-Z0-9_\-\/]*$/', $code)) {
                $e['code'] = "The scheme code can be at most {$sizes['code']} letters, digits, - _ or /.";
            } elseif (multiRec("SELECT 1 AS OK FROM BCS_SCHEME_MASTER WHERE BOM_CODE = :p_code", [':p_code' => $code])) {
                $e['code'] = "This scheme code already exists.";
            }
        } else {
            eppSchRow($code);
        }
        $descr = eppSchT($data['descr'] ?? '');
        $from = eppSchDate($data['from'] ?? '');
        $upto = eppSchDate($data['upto'] ?? '');
        if ($descr === '') {
            $e['descr'] = "Please enter the description.";
        } elseif (mb_strlen($descr) > $sizes['descr']) {
            $e['descr'] = "The description can be at most {$sizes['descr']} characters.";
        }
        if ($from === '') {
            $e['from'] = "Please select the effective from date.";
        }
        if ($upto === '') {
            $e['upto'] = "Please select the valid upto date.";
        } elseif ($from !== '' && $upto < $from) {
            $e['upto'] = "Valid upto can't be before effective from.";
        }
        $mine = array_column(eppSchUserSites($empCode), 'value');
        $sites = array_values(array_unique(array_map(fn($s) => mb_strtoupper(eppSchT($s)), is_array($data['sites'] ?? null) ? $data['sites'] : [])));
        $bad = array_diff($sites, $mine);
        $others = $isNew ? [] : array_values(array_diff(eppSchSites($code), $mine));
        if ($bad) {
            $e['sites'] = "You don't have site " . implode(', ', $bad) . ".";
        } elseif (!$sites && !$others) {
            $e['sites'] = "Please select the sites.";
        }
        eppSchStop($e);

        $b = [':p_code' => $code, ':p_d' => $descr, ':p_base' => !empty($data['base']) ? 'Y' : null, ':p_fr' => $from, ':p_to' => $upto, ':p_by' => $by];
        if ($isNew) {
            $b[':p_site'] = $site;
            eppTaskExec(
                "INSERT INTO BCS_SCHEME_MASTER (BOM_CODE, DESCR, SUB_TYPE, EFF_FROM, VALID_UPTO, SITE_CODE, ACTIVE, CONFIRMED, STATUS,
                                                CHG_DATE, CHG_USER, CHG_TERM)
                 VALUES (:p_code, :p_d, :p_base, TO_DATE(:p_fr, 'YYYY-MM-DD'), TO_DATE(:p_to, 'YYYY-MM-DD'), :p_site, 'A', 'N', 'N',
                         SYSDATE, :p_by, '.')",
                $b
            );
        } else {
            eppTaskExec(
                "UPDATE BCS_SCHEME_MASTER SET DESCR = :p_d, SUB_TYPE = :p_base, EFF_FROM = TO_DATE(:p_fr, 'YYYY-MM-DD'),
                        VALID_UPTO = TO_DATE(:p_to, 'YYYY-MM-DD'), CHG_DATE = SYSDATE, CHG_USER = :p_by
                  WHERE BOM_CODE = :p_code",
                $b
            );
        }
        // The user's sites as selected; the scheme's other sites stay.
        foreach ($mine as $s) {
            $b = [':p_code' => $code, ':p_site' => $s];
            eppTaskExec("DELETE FROM BCS_SCHEME_SITES WHERE SCHEME_CODE = :p_code AND SITE_CODE = :p_site", $b);
        }
        foreach ($sites as $s) {
            $b = [':p_code' => $code, ':p_site' => $s];
            eppTaskExec("INSERT INTO BCS_SCHEME_SITES (SCHEME_CODE, SITE_CODE) VALUES (:p_code, :p_site)", $b);
        }
        if ($isNew) {
            $message = "Scheme saved. Please add its items.";
        } else {
            eppSchChanged($code, $empCode);
            $message = "Scheme updated.";
        }
    } elseif ($action === 'saveItem') {
        eppSchRow($code);
        $id = eppSchT($data['id'] ?? '');
        $items = eppSchItems($code, $site);
        $old = null;
        if ($id !== '') {
            $old = array_column($items, null, 'id')[$id] ?? null;
            if (!$old) {
                apiResponse(false, "This item isn't on the scheme. Please reload.", null, 404);
            }
        }
        $series = mb_strtoupper(eppSchT($data['series'] ?? ''));
        $item = mb_strtoupper(eppSchT($data['itemCode'] ?? ''));
        $qty = eppSchT($data['qty'] ?? '');
        $nature = mb_strtoupper(eppSchT($data['nature'] ?? ''));
        $from = eppSchDate($data['from'] ?? '');
        $upto = eppSchDate($data['upto'] ?? '');
        $e = [];
        $unchanged = $old && $old['itemCode'] === $item;
        if ($item === '') {
            $e['itemCode'] = "Please select the item.";
        } elseif (!$unchanged && !in_array($item, array_column(eppSchItemOptions($site, $series), 'value'), true)) {
            $e['itemCode'] = "Please select an active item of the series.";
        }
        if (!preg_match('/^\d{1,11}$/', $qty)) {
            $e['qty'] = "Please enter the quantity (a whole number).";
        }
        if (!isset(EPP_SCH_NATURE[$nature])) {
            $e['nature'] = "Please select the type.";
        }
        if (trim((string)($data['from'] ?? '')) !== '' && $from === '') {
            $e['itemFrom'] = "Please enter a valid date.";
        }
        if (trim((string)($data['upto'] ?? '')) !== '' && $upto === '') {
            $e['itemUpto'] = "Please enter a valid date.";
        } elseif ($from !== '' && $upto !== '' && $upto < $from) {
            $e['itemUpto'] = "Valid upto can't be before effective from.";
        }
        if (!isset($e['itemCode']) && !isset($e['nature'])) {
            foreach ($items as $i) {
                if ($i['id'] !== $id && $i['itemCode'] === $item && $i['nature'] === $nature) {
                    $e['nature'] = "{$item} is already on the scheme as " . EPP_SCH_NATURE[$nature] . ".";
                }
            }
        }
        eppSchStop($e);
        $b = [':p_item' => $item, ':p_qty' => $qty, ':p_nat' => $nature, ':p_fr' => $from === '' ? null : $from, ':p_to' => $upto === '' ? null : $upto];
        if ($old) {
            $b[':p_id'] = $id;
            $b[':p_code'] = $code;
            eppTaskExec(
                "UPDATE BCS_SCHEME_DETAILS SET ITEM_CODE = :p_item, ITEM_REF = :p_item, QTY_PER = TO_NUMBER(:p_qty), NATURE = :p_nat,
                        EFF_FROM = TO_DATE(:p_fr, 'YYYY-MM-DD'), VALID_UPTO = TO_DATE(:p_to, 'YYYY-MM-DD')
                  WHERE ID = :p_id AND BOM_CODE = :p_code",
                $b
            );
            $message = "Item updated.";
        } else {
            $b[':p_code'] = $code;
            eppTaskExec(
                "INSERT INTO BCS_SCHEME_DETAILS (BOM_CODE, ITEM_CODE, ITEM_REF, QTY_PER, NATURE, EFF_FROM, VALID_UPTO)
                 VALUES (:p_code, :p_item, :p_item, TO_NUMBER(:p_qty), :p_nat, TO_DATE(:p_fr, 'YYYY-MM-DD'), TO_DATE(:p_to, 'YYYY-MM-DD'))",
                $b
            );
            $message = "Item added.";
        }
        eppSchChanged($code, $empCode);
    } elseif ($action === 'deleteItem') {
        eppSchRow($code);
        $b = [':p_code' => $code, ':p_id' => eppSchT($data['id'] ?? '')];
        if ($b[':p_id'] === '' || eppTaskExec("DELETE FROM BCS_SCHEME_DETAILS WHERE BOM_CODE = :p_code AND ID = :p_id", $b) < 1) {
            apiResponse(false, "This item isn't on the scheme. Please reload.", null, 404);
        }
        eppSchChanged($code, $empCode);
        $message = "Item removed.";
    } elseif ($action === 'send') {
        $row = eppSchRow($code);
        $status = eppSchStatus($row['STATUS']);
        if ($status === 'A') {
            eppSchStop(['send' => "This scheme has no changes to authorize."]);
        }
        if ($status === 'T' && eppVndOpenTask(EPP_SCH_TASK, $code) !== '') {
            eppSchStop(['send' => "This scheme is already sent for authorization."]);
        }
        if (!eppSchItems($code, $site)) {
            eppSchStop(['send' => "Please add the items before sending it."]);
        }
        if (!eppSchSites($code)) {
            eppSchStop(['send' => "Please select the sites before sending it."]);
        }
        $b = [':p_code' => $code];
        eppTaskExec("UPDATE BCS_SCHEME_MASTER SET STATUS = 'T', CONFIRMED = 'N' WHERE BOM_CODE = :p_code", $b);
        if (eppTaskRaise(EPP_SCH_TASK, $code, 'SCHEME - ' . $code . ' - ' . eppSchT($row['DESCR']), $empCode) === null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "The scheme authorization task isn't set up. Please contact IT.", null, 500);
        }
        $message = "Sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }

    oci_commit($sql___func___con);
    apiResponse(true, $message, ['list' => eppSchList()] + (eppSchLoad($code, $site) ?? []));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveScheme: " . $e->getMessage());
    apiResponse(false, "Unable to save the scheme. Please try again.", null, 500);
}
