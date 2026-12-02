<?php
declare(strict_types=1);

/*
 * Staff net salary from gross (monthly, UGX).
 *
 *   Net = Gross - PAYE - NSSF (employee share)
 *
 * PAYE: Uganda resident individual monthly bands
 *   up to 235,000                 nil
 *   235,001 - 335,000             10% of the amount over 235,000
 *   335,001 - 410,000             10,000 + 20% of the amount over 335,000
 *   above 410,000                 25,000 + 30% of the amount over 410,000
 *   above 10,000,000              plus a further 10% of the amount over 10,000,000
 * NSSF: employee contribution of 5% of gross.
 * Local Service Tax and other deductions (loans, SACCO) are not included.
 *
 * assets/js/net-salary.js uses the same rules in the forms; change both together.
 */

const SALARY_NSSF_EMPLOYEE_RATE = 0.05;

function salary_paye(float $gross): float
{
    if ($gross <= 235000) {
        return 0.0;
    }
    if ($gross <= 335000) {
        return ($gross - 235000) * 0.10;
    }
    if ($gross <= 410000) {
        return 10000 + ($gross - 335000) * 0.20;
    }
    $tax = 25000 + ($gross - 410000) * 0.30;
    if ($gross > 10000000) {
        $tax += ($gross - 10000000) * 0.10;
    }
    return $tax;
}

/** @return array{gross: float, paye: float, nssf: float, net: float} rounded to whole shillings */
function salary_breakdown(float $gross): array
{
    $gross = max(0.0, round($gross));
    $paye = round(salary_paye($gross));
    $nssf = round($gross * SALARY_NSSF_EMPLOYEE_RATE);
    return ['gross' => $gross, 'paye' => $paye, 'nssf' => $nssf, 'net' => max(0.0, $gross - $paye - $nssf)];
}

function salary_net_from_gross(float $gross): float
{
    return salary_breakdown($gross)['net'];
}
