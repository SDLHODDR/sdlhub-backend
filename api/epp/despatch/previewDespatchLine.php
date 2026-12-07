<?php
/*
 * Despatch correction: works out a line's scheme discount, tax and total for typed rates.
 * Nothing is saved: the tax procedure's rows are rolled back.
 * Request:  POST { despId, lineId, RATE, RATE_CLG }
 * Response: { schemeDisc, taxAmt, total }; field errors as errors: { RATE | RATE_CLG: message }.
 */

require_once __DIR__ . "/despatchCorrectionCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    [$site] = eppDspContext();
    $despId = eppItemText($data['despId'] ?? '');
    $lineId = trim((string)($data['lineId'] ?? ''));
    $rate = trim((string)($data['RATE'] ?? ''));
    $rateClg = trim((string)($data['RATE_CLG'] ?? ''));

    $errors = array_filter([
        'RATE'     => eppDspRateError($rate, 'rate'),
        'RATE_CLG' => eppDspRateError($rateClg, 'clg rate'),
    ]);
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $desp = $despId === '' ? null : eppDspGet($despId, true);
    if (!$desp) {
        apiResponse(false, "This despatch can't be corrected any more. Please reload.", null, 404);
    }
    $line = null;
    foreach ($desp['lines'] as $l) {
        if ($l['id'] === $lineId) {
            $line = $l;
        }
    }
    if (!$line) {
        apiResponse(false, "This line is no longer on the despatch. Please reload.", null, 404);
    }

    [$fin] = eppDspFinEntity($site);
    oci_rollback($sql___func___con);
    $out = eppDspWorkOut($line, $despId, $desp['dateIso'], $fin, $rate, $rateClg, $empCode);
    oci_rollback($sql___func___con);

    apiResponse(true, "OK", array_map(fn($v) => eppDspNum($v), $out));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("previewDespatchLine: " . $e->getMessage());
    $tax = str_starts_with($e->getMessage(), 'TAX:');
    apiResponse(false, $tax ? "Unable to work out the tax of this line." : "Unable to work out the line. Please try again.", null, $tax ? 400 : 500);
}
