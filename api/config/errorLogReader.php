<?php
/*
 * Reads one day's application error log, as written by logOracleError() / writeErrorLog()
 * (config/logger.php): each portal's schema has an ERROR_LOG package whose READ procedure
 * returns that day's file (<yyyymmdd>.txt) from the schema's own Oracle directory:
 *
 *   EPORTAL  -> EPORTAL_LOG_DIR   (ePortal > Reports > Application Error Logs)
 *   EPPLIVE  -> EPP_LOG_DIR       (EPP > System > Reports > Error Log)
 *
 * ERROR_LOG.READ only opens the file for reading. The file holds entries like:
 *
 *   Error at : 14:23:53
 *   Login User : 00575
 *   Line No  : <backtrace>Message  : <message> | File : x.php | SQL : <query...>
 *   ------------------------------------------------------------
 *
 * errorLogReadDay() returns the page's reply:
 *   { status, logDate (dd-Mon-yyyy), total, logs: [{ id, time, user, line, message, help, file,
 *     sql, errorCode }] newest first, message }
 * and throws an Exception (code 422 = a known setup problem, shown to the user as it is).
 */

function errorLogReadDay($conn, string $selectedDate, string $dirName): array
{
    $dt = DateTime::createFromFormat("Y-m-d", $selectedDate);
    if (!$dt || $dt->format("Y-m-d") !== $selectedDate) {
        throw new Exception("Invalid date. Expected YYYY-MM-DD.");
    }

    $oracleDate  = $dt->format("d-m-Y");
    $displayDate = $dt->format("d-M-Y");

    /* ---------- error_log.read ---------- */

    $nval = null;
    $vval = null;

    $stmt = oci_parse($conn, "
        BEGIN
            error_log.read(TO_DATE(:pDate, 'DD-MM-YYYY'), :nval, :vval);
        END;
    ");
    if (!$stmt) {
        $e = oci_error($conn);
        throw new Exception("Procedure parse error: " . ($e["message"] ?? "Unknown error"));
    }

    oci_bind_by_name($stmt, ":pDate", $oracleDate, 20);
    oci_bind_by_name($stmt, ":nval", $nval, 20, SQLT_INT);
    // error_log.read fills this with the day's log and stops, without an error, when it is
    // full: with 4000 the last query was cut and later errors were missing. 32767 is the most
    // PL/SQL allows.
    oci_bind_by_name($stmt, ":vval", $vval, 32767);

    if (!oci_execute($stmt)) {
        $e = oci_error($stmt);
        oci_free_statement($stmt);
        throw new Exception("error_log.read failed: " . ($e["message"] ?? "Unknown error"));
    }
    oci_free_statement($stmt);

    /* ---------- procedure status ---------- */

    // No log file for that date simply means nothing was logged that day.
    // error_log.read reports it as "File Not Found"; show an empty list
    // with a friendly message instead of an error.
    if ((int)$nval !== 0 && trim((string)$vval) === "File Not Found") {
        return [
            "status"  => true,
            "logDate" => $displayDate,
            "total"   => 0,
            "logs"    => [],
            "message" => "No errors were logged on " . $displayDate . ".",
        ];
    }

    // The Oracle directory is missing, not granted to this schema, or points to a folder that
    // does not exist on the DB server. A setup problem, not a code one: say what to fix.
    if ((int)$nval !== 0 && trim((string)$vval) === "Invalid Path") {
        throw new Exception(
            "The error log folder is not set up on the database server "
            . "(Oracle directory {$dirName} is missing or not granted). Please contact the DBA.",
            422   // known setup problem: sent as a normal reply so the page can show it
        );
    }

    if ((int)$nval !== 0) {
        throw new Exception(!empty(trim((string)$vval)) ? trim($vval) : "Unable to read log file.");
    }

    if (empty(trim((string)$vval))) {
        return ["status" => true, "logDate" => $displayDate, "total" => 0, "logs" => [], "message" => ""];
    }

    $logs = errorLogParse((string)$vval);

    return [
        "status"  => true,
        "logDate" => $displayDate,
        "total"   => count($logs),
        "logs"    => array_reverse($logs),
        "message" => "",
    ];
}

/* One finished entry: the fields the page expects, and the ORA- code from its message. */
function errorLogFinish(array $current, int $id): array
{
    $current["line"] = $current["line"] ?? "";
    $current["message"] = $current["message"] ?? "";
    $current["file"] = $current["file"] ?? "";
    $current["sql"] = $current["sql"] ?? "";

    preg_match('/ORA-\d+/i', $current["message"], $err);
    $current["errorCode"] = $err[0] ?? "";
    $current["id"] = $id;
    unset($current["readingSql"]);

    return $current;
}

/* The day's file -> its entries, oldest first. */
function errorLogParse(string $text): array
{
    $logs = [];
    $current = [];
    $id = 1;

    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
        $line = trim($line);

        if ($line === "" || preg_match('/^-{5,}$/', $line)) {
            continue;
        }

        // Error time: a new entry starts
        if (preg_match('/^Error at\s*:\s*(.*)$/i', $line, $m)) {
            if (!empty($current)) {
                $logs[] = errorLogFinish($current, $id++);
            }
            $current = ["time" => trim($m[1])];
            continue;
        }

        if (preg_match('/^Login User\s*:\s*(.*)$/i', $line, $m)) {
            $current["user"] = trim($m[1]);
            continue;
        }

        // Line No + Message on one line
        if (preg_match('/^Line No\s*:\s*(.*?)\s+Message\s*:\s*(.*)$/i', $line, $m)) {
            $current["line"] = trim($m[1]);
            $current["message"] = trim($m[2]);
            $current["file"] = $current["file"] ?? "";
            $current["sql"] = $current["sql"] ?? "";
            continue;
        }

        if (preg_match('/^Line No\s*:\s*(.*)$/i', $line, $m)) {
            $current["line"] = trim($m[1]);
            continue;
        }

        if (preg_match('/^Message\s*:\s*(.*)$/i', $line, $m)) {
            $current["message"] = trim($m[1]);
            continue;
        }

        // Help + File + SQL
        if (preg_match('/^Help\s*:\s*(.*?)\s*\|\s*File\s*:\s*(.*?)\s*\|\s*SQL\s*:\s*(.*)$/i', $line, $m)) {
            $current["help"] = trim($m[1]);
            $current["file"] = trim($m[2]);
            $current["sql"] = trim($m[3]);
            $current["readingSql"] = true;
            continue;
        }

        // The query runs on over the next lines
        if (!empty($current["readingSql"])) {
            if (!isset($current["sql"]) || $current["sql"] === "") {
                $current["sql"] = $line;
            } else {
                $current["sql"] .= PHP_EOL . $line;
            }
            continue;
        }

        if (strpos($line, "| SQL :") !== false) {
            $parts = explode("| SQL :", $line, 2);
            $current["sql"] = trim($parts[1] ?? "");
            $current["readingSql"] = true;
            continue;
        }
    }

    if (!empty($current)) {
        $logs[] = errorLogFinish($current, $id++);
    }

    return $logs;
}
