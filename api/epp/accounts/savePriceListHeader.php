<?php
/*
 * Price lists: saves a list's header (BCS_PRICE_LIST; ID from the trigger).
 * Request:  POST { kind, list, isNew, ratio }
 * Response: { code, lists }; field errors come back as errors: { list | ratio: message }.
 *
 *   base      one of the MRP lists that has no header yet; BASE 'B'
 *   special   a new code; BASE 'S', RATIO 100 (as the old page)
 *   derived   a new code, or a saved one to change its ratio (required); BASE 'D'
 *   budgeted  a new code; BASE 'G'
 * A new header is Active and confirmed, of the company of the chosen EPP site (base: of the list).
 * The old Price List page saved it with CONFIRM/STATUS swapped ('A'/'Y'); here it is 'Y'/'A',
 * which the derived lists' procedure needs.
 */

require_once __DIR__ . "/priceListCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$kind = eppPlKind($empCode, $data['kind'] ?? '');

try {
    $code = eppItemText($data['list'] ?? '');
    $isNew = !empty($data['isNew']) && $kind !== 'base';
    $ratio = trim((string)($data['ratio'] ?? ''));
    $max = eppPlSizes()['BCS_PRICE_LIST']['PRICE_LIST'] ?? 5;
    $saved = multiRec("SELECT BASE FROM BCS_PRICE_LIST WHERE PRICE_LIST = :p_pl", [':p_pl' => $code])[0] ?? null;

    $errors = [];
    if ($code === '') {
        $errors['list'] = "Please enter the price list.";
    } elseif ($isNew) {
        if (!preg_match('/^[A-Z0-9]+$/', $code)) {
            $errors['list'] = "Price list can have only letters and digits.";
        } elseif (mb_strlen($code) > $max) {
            $errors['list'] = "Price list can be at most {$max} characters.";
        } elseif ($saved) {
            $errors['list'] = "This price list already exists.";
        }
    } else {
        $list = eppPlList($empCode, $kind, $code);
        if ($kind !== 'derived' && $list['saved']) {
            $errors['list'] = "This price list is already saved.";
        }
    }
    if ($kind === 'derived') {
        if ($ratio === '') {
            $errors['ratio'] = "Please enter the ratio.";
        } elseif ($err = eppItemNumError($ratio, [15, 4], 'ratio')) {
            $errors['ratio'] = $err;
        } elseif ((float)$ratio > 100) {
            $errors['ratio'] = "Ratio can be at most 100.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $by = eppAcBy($empCode, eppPlSizes()['BCS_PRICE_LIST']['CHG_BY'] ?? 10);
    $binds = [':p_pl' => $code, ':p_by' => $by, ':p_ratio' => $kind === 'special' ? '100' : $ratio];
    $ratioSql = eppItemNumSql(':p_ratio');
    if (!$isNew && $kind === 'derived' && $saved) {
        eppItemExec(
            "UPDATE BCS_PRICE_LIST SET RATIO = {$ratioSql}, CONFIRM = 'Y', STATUS = 'A', CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE PRICE_LIST = :p_pl AND BASE = 'D'",
            $binds
        );
    } else {
        $fin = $kind === 'base' ? eppPlFinEntity($code) : '';
        if ($fin === '') {
            [, $fin] = eppAcSite();
        }
        if ($fin === '') {
            apiResponse(false, "The company of your EPP site isn't set.", null, 400);
        }
        $binds[':p_base'] = EPP_PL_KINDS[$kind]['base'];
        $binds[':p_fin'] = $fin;
        try {
            $added = eppItemExec(
                "INSERT INTO BCS_PRICE_LIST (ID, PRICE_LIST, BASE, FINENT, RATIO, CONFIRM, CONF_BY, STATUS, CHG_ON, CHG_BY)
                 SELECT NULL, :p_pl, :p_base, :p_fin, {$ratioSql}, 'Y', :p_by, 'A', SYSDATE, :p_by FROM DUAL
                  WHERE NOT EXISTS (SELECT 1 FROM BCS_PRICE_LIST WHERE PRICE_LIST = :p_pl)",
                $binds
            );
        } catch (RuntimeException $e) {
            $added = $e->getCode() === 1 ? 0 : -1;
            if ($added < 0) {
                throw $e;
            }
        }
        if ($added !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This price list already exists.", null, 400, ['list' => "This price list already exists."]);
        }
    }
    oci_commit($sql___func___con);

    apiResponse(true, $isNew || $kind === 'base' ? "Price list saved successfully." : "Price list updated successfully.", [
        'code'  => $code,
        'lists' => eppPlLists($empCode, $kind),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "savePriceListHeader", "Unable to save. Please try again.");
}
