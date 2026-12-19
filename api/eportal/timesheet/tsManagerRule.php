<?php
/*
 * Who an employee's reporting manager is, for the Daily Timesheet
 * (manager picker and the report's employee list).
 *
 * HRMS is the source, the same as leave requests (ept_hr_get_emp_mgr).
 * EPT_BCS_EMPLOYEE.REPORT_TO is only a fallback for employees HRMS has no
 * manager for: on live it is out of date for about half the employees
 * (e.g. SOs moved under a new area manager still show the old one).
 *
 * No side effects, so any API can include it.
 */

/** SQL expression: the manager's EMP_CODE of the EPT_BCS_EMPLOYEE row aliased $alias. */
function tsManagerOfSql($alias = 'E')
{
    return "NVL(ept_hr_get_emp_mgr({$alias}.EMP_CODE, SYSDATE), {$alias}.REPORT_TO)";
}
