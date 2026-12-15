<?php
/*
 * BOM: the form's lists, a BOM, the table view, item searches. Requests and responses as getBomStd.php, plus:
 *   setup  activities, processes, templates (each { value, label }, a template also its process)
 *   bom    bom.status N | T | Y, a line's activity and rate, days[].time / clean, maps
 * Also open to who may authorize BOMs.
 */

require_once __DIR__ . "/bomCommon.php";
require __DIR__ . "/getBomStd.php";
