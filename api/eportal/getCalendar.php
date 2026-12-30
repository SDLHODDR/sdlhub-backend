<?php

require_once "gatepass/gp_head.php";
require_once __DIR__ . "/../config/guest.php";   // personHolidayGroup(): a guest's holidays are their sponsor's

try {

    $calendarData = [];

    /* =========================
    FETCH MAIN MENUS
    ========================= */
    $colArr=array('S'=>'#1E90FF','O'=>'#FFAD5B','H'=>'#FFA0A0',  'W' => '#E0E0E0' );							
    $textcolArr=array('S'=>'#1E90FF','O'=>'#003','H'=>'#003', 'W' => '#000');	

    $sqlHoliday=multiRec("select 
        to_char(HOL_DATE,'yyyy-mm-dd') DAYDATE, 
        to_char(HOL_DATE,'mm') MONTH, 
        hol_type, 
        initcap(descr) descr
        from EPT_bcs_holidays 
        where hol_grp = :hol_grp
            and HOL_DATE between TRUNC(SYSDATE, 'YYYY') and ADD_MONTHS(TRUNC(SYSDATE, 'YYYY'), 12) - 1", [':hol_grp' => personHolidayGroup((string)$empCode)]);

    foreach($sqlHoliday as $res)
    {
        $calendarData[]=[
            'title'               => $res['DESCR'],
            'date'                => $res['DAYDATE'],
            'HOL_TYPE'            => $res['HOL_TYPE'], 
            'HOL_TYPE_COLOR'      => $colArr[$res['HOL_TYPE']],
            'HOL_TYPE_TEXT_COLOR' => $textcolArr[$res['HOL_TYPE']], 
            'flag'                => true
        ];
    }

    if($calendarData || !empty($calendarData)){
        apiResponse(
            true,
            "Calendar data fetched successfully.",
            $calendarData
        );
    } else {
        apiResponse(false, "Unable to fetch calendar data.", null, 404);
    }
} catch (Throwable $e) {
    logOracleError($e);
    apiResponse(false, "Unable to fetch calendar data.", null, 500);
} finally {
    if ($sql___func___con) {
        oci_close($sql___func___con);
    }
}