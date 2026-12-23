<?php
/*
 * EPP > Accounts > Transaction Setup: helpers shared by its screens (A/c Instruction, IBCA
 * Payment / Receipt, Fund Transfer, Statutory Calendar, Expense Setup, PDC). Access is checked
 * by each screen's own common file.
 */

require_once __DIR__ . "/acctCommon.php";

const EPP_TS_STATUSES = [['value' => 'A', 'label' => 'Active'], ['value' => 'N', 'label' => 'Inactive']];

/** A "YYYY-MM-DD" date: the date, '' when empty, false when it isn't one. */
function eppTsDate($value)
{
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return false;
    }
    return $value;
}

/** Stops with the field errors (the first one as the message) when there are any. */
function eppTsErrors(array $errors): void
{
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
}

/** Commits the open transaction, or throws. */
function eppTsCommit(): void
{
    global $sql___func___con;
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
}

/** Rolls back the open transaction. */
function eppTsRollback(): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
}

/** Whether $value is one of [{value, label}]. */
function eppTsIn(string $value, array $options): bool
{
    return $value !== '' && in_array($value, array_column($options, 'value'), true);
}

/** Active accounts [{value, label}], with the codes in $keep even when inactive (marked). */
function eppTsAccounts(array $keep = []): array
{
    return eppTsActiveOrKept(
        "SELECT TRIM(ACCT_CODE) AS V, DESCR AS D, STATUS FROM BCS_ACCOUNTS",
        "STATUS = 'A'",
        "TRIM(ACCT_CODE)",
        $keep
    );
}

/** Active cost centres [{value, label}], with the codes in $keep even when inactive (marked). */
function eppTsCctrs(array $keep = []): array
{
    return eppTsActiveOrKept(
        "SELECT TRIM(CCTR_CODE) AS V, DESCR AS D, STATUS FROM BCS_COSTCTR",
        "STATUS = 'A'",
        "TRIM(CCTR_CODE)",
        $keep
    );
}

/**
 * Rows of $select that are active, or whose code is in $keep: [{value, label: "CODE - DESCR"}].
 * Rows listed only for $keep (not meeting $active) are marked "kept": eppTsPickable allows them
 * only as the record's own value.
 */
function eppTsActiveOrKept(string $select, string $active, string $codeCol, array $keep): array
{
    $keep = array_values(array_unique(array_filter(array_map(fn($k) => trim((string)$k), $keep), fn($k) => $k !== '')));
    $binds = [];
    foreach ($keep as $i => $k) {
        $binds[":p_k{$i}"] = $k;
    }
    $where = "({$active})" . ($binds ? " OR {$codeCol} IN (" . implode(', ', array_keys($binds)) . ")" : '');
    if ($binds) { // which rows are listed only for $keep
        $select = preg_replace('/\s+FROM\s+/i', ", CASE WHEN ({$active}) THEN 1 ELSE 0 END AS LISTED FROM ", $select, 1);
    }
    return array_map(function ($r) {
        $v = trim((string)$r['V']);
        $d = trim((string)($r['D'] ?? ''));
        $label = $v . ($d !== '' && $d !== $v ? " - {$d}" : '');
        $active = trim((string)($r['STATUS'] ?? '')) === 'A';
        return ['value' => $v, 'label' => $label . ($active ? '' : ' (Inactive)')] + ($active ? [] : ['inactive' => true])
            + (isset($r['LISTED']) && (string)$r['LISTED'] === '0' ? ['kept' => true] : []);
    }, multiRec("{$select} WHERE {$where} ORDER BY 1", $binds) ?: []);
}

/**
 * Whether $value may be saved: one of $options and active, or (an inactive one, or one listed
 * only because the record has it: "kept") what the record already has ($kept).
 */
function eppTsPickable(string $value, array $options, array $kept = []): bool
{
    foreach ($options as $o) {
        if ($o['value'] === $value) {
            return (empty($o['inactive']) && empty($o['kept'])) || in_array($value, $kept, true);
        }
    }
    return false;
}

/** The company's sites [{value, label}] (BCS_SITE.FIN_ENTITY). */
function eppTsCompanySites(string $finEntity): array
{
    return array_map(fn($r) => ['value' => trim((string)$r['V']), 'label' => trim((string)$r['V'])], multiRec(
        "SELECT SITE_CODE AS V FROM BCS_SITE WHERE TRIM(FIN_ENTITY) = :p_fin ORDER BY SITE_CODE",
        [':p_fin' => $finEntity]
    ) ?: []);
}

/**
 * Active employees for a picker, with those in $keep even when they have left: [{value: code,
 * label: name}]. Only the name is shown: the employee code is the login ID and is kept private.
 */
function eppTsEmployees(array $keep = []): array
{
    $keep = array_values(array_unique(array_filter(array_map(fn($k) => trim((string)$k), $keep), fn($k) => $k !== '')));
    $binds = [];
    foreach ($keep as $i => $k) {
        $binds[":p_k{$i}"] = $k;
    }
    $rows = multiRec(
        "SELECT TRIM(EMP_CODE) AS V, TRIM(EMP_FNAME || ' ' || EMP_LNAME) AS D, STATUS FROM BCS_EMPLOYEE
          WHERE STATUS = 'A'" . ($binds ? " OR TRIM(EMP_CODE) IN (" . implode(', ', array_keys($binds)) . ")" : '') . "
          ORDER BY 2, 1",
        $binds
    ) ?: [];
    return array_map(function ($r) {
        $active = trim((string)($r['STATUS'] ?? '')) === 'A';
        return [
            'value' => trim((string)$r['V']),
            'label' => (trim((string)$r['D']) ?: 'Employee') . ($active ? '' : ' (Left)'),
        ] + ($active ? [] : ['inactive' => true]);
    }, $rows);
}

/** A checked text: trimmed, single spaces, in capitals unless $upper is false; error when too long or required and empty. */
function eppTsText(array &$errors, string $field, $value, string $label, int $max, bool $required = true, bool $upper = true): string
{
    $text = eppItemText($value, $upper);
    if ($required && $text === '') {
        $errors[$field] = "Please enter the {$label}.";
    } elseif (mb_strlen($text) > $max) {
        $errors[$field] = ucfirst($label) . " can be at most {$max} characters.";
    }
    return $text;
}
