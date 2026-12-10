<?php
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'])) { http_response_code(403); exit; }
require_once __DIR__ . "/../config/db.php";
$sql___func___con = db_eportal();
require_once __DIR__ . "/../config/functions.php";
header('Content-Type: text/plain');
print_r(multiRec("SELECT STATUS, COUNT(*) C, SUM(CASE WHEN ROOM_ID IS NULL THEN 1 ELSE 0 END) NOROOM, SUM(CASE WHEN START_TIME IS NULL OR END_TIME IS NULL THEN 1 ELSE 0 END) NOTIME FROM EPT_CONF_ROOM_TRAN WHERE CHG_ON > SYSDATE-60 OR START_TIME > SYSDATE-60 GROUP BY STATUS", []));
print_r(multiRec("SELECT ID, ROOM_ID, STATUS, TO_CHAR(START_TIME,'YYYY-MM-DD HH24:MI') ST, TO_CHAR(END_TIME,'YYYY-MM-DD HH24:MI') EN, TO_CHAR(BOOK_DATE,'YYYY-MM-DD') BD, BOOK_BY_EMP FROM EPT_CONF_ROOM_TRAN WHERE BOOK_BY_EMP='00575' ORDER BY ID DESC FETCH FIRST 10 ROWS ONLY", []));
