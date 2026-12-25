<?php
/*
 * Payment > Misc Debit / Credit Note: opens one of a note's documents (paths come from the
 * database; n: its place in the note's documents, see eppMnDocs).
 * Request: GET ?kind=&id=<TRAN_ID>&n=<0..>
 */

require_once __DIR__ . "/mnCommon.php";

try {
    $kind = eppMnKind($_GET['kind'] ?? '');
    eppMnAccess($kind, $empCode);
    $ctx = eppVchContext();
    $mn = eppMnRow($kind, eppItemText($_GET['id'] ?? ''), $ctx['site']);
    if (!$mn) {
        apiResponse(false, "Note not found.", null, 404);
    }
    $n = (string)($_GET['n'] ?? '0');
    $doc = preg_match('/^\d{1,3}$/', $n) ? (eppMnDocs($kind, $mn['TRAN_ID'])[(int)$n] ?? null) : null;
    if (!$doc) {
        apiResponse(false, "Document not found.", null, 404);
    }
    eppUploadSend($doc['path'], basename($doc['name']) ?: "note_{$mn['TRAN_ID']}");
} catch (Throwable $e) {
    eppAcFail($e, "viewMiscNoteDoc", "Unable to open the document.");
}
