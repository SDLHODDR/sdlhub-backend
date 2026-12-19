<?php
/*
 * Who an employee's reporting manager is, for the Daily Timesheet
 * (manager picker, report's employee list, report menu and access).
 *
 * HRMS is the source, the same as leave requests (ept_hr_get_emp_mgr).
 * EPT_BCS_EMPLOYEE.REPORT_TO is only a fallback for employees HRMS has no
 * manager for: on live it is out of date for about half the employees
 * (e.g. SOs moved under a new area manager still show the old one).
 *
 * No side effects, so getMenu.php can include it as well as tsCommon.php.
 */

/** SQL expression: the manager's EMP_CODE of the EPT_BCS_EMPLOYEE row aliased $alias. */
function tsManagerOfSql($alias = 'E')
{
    return "NVL(ept_hr_get_emp_mgr({$alias}.EMP_CODE, SYSDATE), {$alias}.REPORT_TO)";
}

/**
 * SQL condition, true when :EMP_CODE is a reporting manager: the manager of an
 * active employee, or picked as reporting manager on a timesheet task.
 * The cheap task check runs first; the HRMS lookup only when it finds nothing.
 */
function tsIsManagerSql()
{
    return "EXISTS (SELECT 1 FROM EPT_TIMESHEET_TASK WHERE REPORT_TO = :EMP_CODE)
             OR EXISTS (SELECT 1 FROM EPT_BCS_EMPLOYEE M WHERE M.STATUS = 'A'
                          AND " . tsManagerOfSql('M') . " = :EMP_CODE)";
}
