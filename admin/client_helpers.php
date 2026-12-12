<?php

declare(strict_types=1);

function formatPhone(string $phone): string
{
    $phone = preg_replace('/[^\d+]/', '', $phone);
    if (str_starts_with($phone, '0'))   return '+256' . substr($phone, 1);
    if (str_starts_with($phone, '256')) return '+' . $phone;
    if (!str_starts_with($phone, '+'))  return '+256' . $phone;
    return $phone;
}

function creditScore(string $type): float
{
    // Starting score from the business type alone; documents and repayment
    // history add to it once the client is saved (credit_refresh_new_client()).
    require_once dirname(__DIR__) . '/includes/loan_assessment.php';
    return (float)loan_assessment_limit($type, '', '')['score'];
}

function parseAmountRange(string $str): float
{
    // Same reader as the AI recommended amount: plain amounts, k/M, currency
    // words, ranges ("50k-100k", "500,000 to 1M") and open ranges ("Above 2M").
    require_once dirname(__DIR__) . '/includes/loan_assessment.php';
    return loan_assessment_parse_turnover($str)[0];
}

function calcLoanLimit(string $amountLast, string $amountThis, string $businessType): float
{
    // Same loan assessment as the app and website (includes/loan_assessment.php).
    require_once dirname(__DIR__) . '/includes/loan_assessment.php';
    return loan_assessment_limit($businessType, $amountLast, $amountThis)['limit'];
}


const VALID_AMOUNT_RANGES = [
    '10,000 - 50,000',
    '50,000 - 100,000',
    '100,000 - 500,000',
    '500,000 - 1M',
    '1 - 2M',
    'Above 2M',
];

/** Exact <option value="..."> strings from add_client.php's business_period select. */
const VALID_BUSINESS_PERIODS = [
    'Less than 6 months',
    '6 months - 1 year',
    '1 - 2 years',
    '2 - 5 years',
    'More than 5 years',
];

/** Fixed business types from add_client.php's dropdown; "Other" + free text is also accepted. */
const VALID_BUSINESS_TYPES = [
    'Beauty salon', 'Education', 'Electronics', 'Farming', 'Healthcare',
    'Market stall', 'Poultry keeping', 'Restaurant', 'Retail shop',
    'Sell second hand clothes', 'Tailoring', 'Transportation',
];

require_once __DIR__ . '/../includes/districts.php';

/** Uganda districts (includes/districts.php). */
const VALID_DISTRICTS = UGANDA_DISTRICTS;


function matchAllowedValue(string $value, array $allowed): ?string
{
    foreach ($allowed as $option) {
        if (strcasecmp(trim($value), $option) === 0) return $option;
    }
    return null;
}