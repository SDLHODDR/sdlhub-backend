<?php
/*
 * Sales Forecast: save.
 * Request:  POST { id?, month, series, period }                 the header (new, or a Not Sent one)
 *           POST { id, quantities: { <item>: <qty> } }          Save Details: the quantities of the items that can take one
 *           POST { id, upload: [{ itemCode, quantity }] }       Upload (CSV rows read by the page)
 * Response: the list and the forecast, as getForecast.php
 * Errors:   header: keyed by field; details: keyed by item; upload: keyed by row index
 */

require_once __DIR__ . "/forecastCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSfAccess($empCode, true);
    $site = eppPoSite();
    $by = eppSfBy($empCode);
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $reply = function (string $msg, string $tranId) use ($site) {
        $one = eppSfLoad($tranId);
        apiResponse(true, $msg, ['list' => eppSfList($site), 'forecast' => $one['forecast'] ?? null, 'items' => $one['items'] ?? []]);
    };

    /* ---------- Save Details / Upload */
    if (is_array($data['quantities'] ?? null) || is_array($data['upload'] ?? null)) {
        $one = eppSfEditable($id, $site);
        $rows = [];
        foreach ($one['items'] as $it) {
            $rows[$it['itemCode']] = $it;
        }
        $errors = [];
        $set = []; // item => qty
        if (is_array($data['quantities'] ?? null)) {
            foreach ($data['quantities'] as $item => $raw) {
                $item = mb_strtoupper(trim((string)$item));
                $raw = trim((string)$raw);
                $row = $rows[$item] ?? null;
                if (!$row) {
                    $errors[$item] = "{$item} isn't an item of this series. Please reload.";
                    continue;
                }
                if (!$row['canEdit']) {
                    continue; // its quantity stays as it is
                }
                if ($raw !== '' && !preg_match('/^\d{1,11}$/', $raw)) {
                    $errors[$item] = "{$item}: please enter a whole quantity.";
                    continue;
                }
                $set[$item] = eppSfQty($raw);
            }
        } else {
            $seen = [];
            foreach (array_values($data['upload']) as $i => $r) {
                $item = mb_strtoupper(trim((string)($r['itemCode'] ?? '')));
                $raw = trim((string)($r['quantity'] ?? ''));
                $row = $rows[$item] ?? null;
                if (!$row) {
                    $errors[(string)$i] = "Item {$item} isn't an active item of series {$one['forecast']['series']} here.";
                } elseif (!$row['canEdit']) {
                    $errors[(string)$i] = "{$item}: its BOM " . ($row['bom'] === 'N' ? "isn't confirmed" : "isn't defined") . ".";
                } elseif (!preg_match('/^\d{1,11}$/', $raw) || (int)$raw <= 0) {
                    $errors[(string)$i] = "{$item}: please give a whole quantity above 0.";
                } elseif (isset($seen[$item])) {
                    $errors[(string)$i] = "{$item} is in the file twice.";
                } else {
                    $seen[$item] = true;
                    $set[$item] = (int)$raw;
                }
            }
            if (!$data['upload']) {
                apiResponse(false, "The file has no rows with a quantity.", null, 400);
            }
        }
        if ($errors) {
            global $sql___func___con;
            oci_rollback($sql___func___con);
            $msg = count($errors) === 1 ? reset($errors) : count($errors) . (isset($data['upload']) ? " rows can't be uploaded." : " quantities can't be saved.");
            apiResponse(false, $msg, null, 400, $errors);
        }
        foreach ($set as $item => $qty) {
            eppSfSetQty($id, $item, $qty);
        }
        $b = [':p_id' => $id, ':p_by' => $by];
        eppTaskExec("UPDATE BCS_SALESFORECAST SET CHG_ON = SYSDATE, CHG_BY = :p_by WHERE TRAN_ID = :p_id", $b);
        oci_commit($sql___func___con);
        $n = count($set);
        if (isset($data['upload'])) {
            $reply($n === 1 ? "1 item uploaded." : "{$n} items uploaded.", $id);
        }
        $reply("Quantities saved.", $id);
    }

    /* ---------- the header */
    $month = trim((string)($data['month'] ?? ''));
    $series = mb_strtoupper(trim((string)($data['series'] ?? '')));
    $period = trim((string)($data['period'] ?? ''));
    $p = eppSfPeriods();
    $errors = [];
    if (!in_array($month, array_column($p['months'], 'value'), true)) {
        $errors['month'] = "Please select the transaction month.";
    }
    if (!in_array($period, array_column($p['periods'], 'value'), true)) {
        $errors['period'] = "Please select the period.";
    }
    $old = null;
    if ($id !== '') {
        $old = eppSfEditable($id, $site);
        if ($old['forecast']['items'] > 0) {
            $series = $old['forecast']['series']; // fixed once it has items
        }
    }
    if (!in_array($series, array_column(eppSfSeries($site), 'value'), true)) {
        $errors['series'] = "Please select a sellable item series.";
    }
    if (!$errors && multiRec(
        "SELECT TRAN_ID FROM BCS_SALESFORECAST
          WHERE SITE_CODE = :p_site AND TRAN_DATE = TO_DATE(:p_m, 'YYYYMM') AND PRD_CODE = :p_prd AND ITEM_SER = :p_ser
            AND (:p_id IS NULL OR TRAN_ID <> :p_id2) AND ROWNUM = 1",
        [':p_site' => $site, ':p_m' => $month, ':p_prd' => $period, ':p_ser' => $series, ':p_id' => $id === '' ? null : $id, ':p_id2' => $id]
    )) {
        $errors['period'] = "A forecast of series {$series} for this month and period already exists.";
    }
    if ($errors) {
        if ($old) {
            global $sql___func___con;
            oci_rollback($sql___func___con);
        }
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    $descr = mb_substr("SALES FORECAST {$series}-{$period}", 0, 50);
    if ($old) {
        $b = [':p_m' => $month, ':p_prd' => $period, ':p_ser' => $series, ':p_d' => $descr, ':p_by' => $by, ':p_id' => $id];
        eppTaskExec(
            "UPDATE BCS_SALESFORECAST SET TRAN_DATE = TO_DATE(:p_m, 'YYYYMM'), PRD_CODE = :p_prd, ITEM_SER = :p_ser, DESCR = :p_d,
                    CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_ID = :p_id AND CONFIRMED = 'N'",
            $b
        );
        oci_commit($sql___func___con);
        $reply("Sales forecast {$id} updated.", $id);
    }
    [$year] = eppPoYear();
    $newId = eppSfT(multiRec(
        "SELECT utility_proc.get_tranId(:p_s, :p_yr, 'SF') AS NO FROM DUAL",
        [':p_s' => $site, ':p_yr' => $year]
    )[0]['NO'] ?? '');
    if ($newId === '') {
        error_log("saveForecast: utility_proc.get_tranId('{$site}', '{$year}', 'SF') returned no number");
        apiResponse(false, "Unable to generate the forecast number for {$site} (transaction series SF). Please check its number series set-up.", null, 500);
    }
    $b = [':p_id' => $newId, ':p_m' => $month, ':p_site' => $site, ':p_prd' => $period, ':p_ser' => $series, ':p_d' => $descr, ':p_by' => $by];
    eppTaskExec(
        "INSERT INTO BCS_SALESFORECAST (TRAN_ID, TRAN_DATE, SITE_CODE, PRD_CODE, ITEM_SER, CONFIRMED, DESCR, CHG_ON, CHG_BY)
         VALUES (:p_id, TO_DATE(:p_m, 'YYYYMM'), :p_site, :p_prd, :p_ser, 'N', :p_d, SYSDATE, :p_by)",
        $b
    );
    oci_commit($sql___func___con);
    $reply("Sales forecast {$newId} saved. Please enter the quantities.", $newId);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveForecast: " . $e->getMessage());
    apiResponse(false, "Unable to save the sales forecast. Please try again.", null, 500);
}
