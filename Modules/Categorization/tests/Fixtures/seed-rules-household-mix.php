<?php

declare(strict_types=1);

// An invented household, weighted so a common counterparty appears more often.
// The EMPLOYER_ / FAMILY_ / P2P_ rows must stay uncategorised once the seed runs.
/**
 * @return list<array{counterparty: string, description: string}>
 */
$rows = [];

$multiply = static function (int $count, string $counterparty, string $description = '') use (&$rows): void {
    for ($i = 0; $i < $count; $i++) {
        $rows[] = ['counterparty' => $counterparty, 'description' => $description];
    }
};

// Universal merchants — categorisable by seed rules.

$multiply(16, 'Google Payment Ireland Ltd.', 'PayPal payment for Google Play');

$multiply(17, 'Thuisbezorgd.nl ThuisBezo Tilburg', 'Food delivery via ICS card');

$multiply(20, 'Flink BV Rotterdam', 'Groceries via ICS card');

// Both forms exercise the starts_with operator.
$multiply(1, 'KOSTEN KASOPNAME 2.00 EUR', 'Cash withdrawal cost on ICS');
$multiply(4, 'GELDMAAT MOLENHOEKWEG 171 TILBURG', 'ATM cash withdrawal');

$multiply(2, 'Netflix International B.V.', 'Monthly subscription');
$multiply(1, 'Audible GmbH', 'Audible subscription');
$multiply(2, 'Spotify AB', 'Spotify Premium');
$multiply(1, 'OpenAI LLC', 'ChatGPT Plus');
$multiply(3, 'Anthropic PBC', 'Claude.ai subscription');
$multiply(4, 'GitHub Inc.', 'GitHub Pro');
$multiply(2, 'Microsoft Payments', 'Microsoft 365 subscription');
$multiply(4, 'Patreon Inc.', 'Patreon membership');
$multiply(5, 'Discord Inc.', 'Discord Nitro');

$multiply(1, 'Eneco Services BV', 'Energy bill');
$multiply(5, 'Vitens NV', 'Water bill');
$multiply(2, 'KPN Mobiel', 'Mobile phone subscription');
$multiply(1, 'Ziggo BV', 'Internet subscription');

$multiply(2, 'Albert Heijn 1234 Tilburg', 'Groceries');
$multiply(4, 'Jumbo Supermarkten Tilburg', 'Groceries');
$multiply(3, 'Lidl Nederland Tilburg', 'Groceries');
$multiply(2, 'Picnic BV', 'Online groceries');

$multiply(4, 'Uber Eats', 'Food delivery');
$multiply(2, 'Deliveroo Netherlands', 'Food delivery');
$multiply(1, 'McDonald\'s Restaurants NL', 'Fast food');

$multiply(2, 'NS Groep NV', 'Train ticket');
$multiply(5, 'NS-International', 'International train booking');
$multiply(5, 'GVB Activa BV', 'Amsterdam public transport');

$multiply(4, 'Shell Tankstation Tilburg', 'Fuel');
$multiply(2, 'BP Nederland', 'Fuel');
$multiply(2, 'Fastned Charging', 'EV charging');
$multiply(1, 'Allego BV', 'EV charging');
$multiply(1, 'AYVENS Lease', 'Lease payment');

$multiply(2, 'Zilveren Kruis Achmea', 'Health insurance premium');
$multiply(2, 'Centraal Beheer Achmea', 'Liability insurance');
$multiply(2, 'Allianz Nederland', 'Insurance premium');

$multiply(2, 'Stichting Dierenlot', 'Monthly donation');
$multiply(3, 'Greenpeace Nederland', 'Monthly donation');
$multiply(3, 'WWF Nederland', 'Monthly donation');
$multiply(2, 'Artsen zonder Grenzen', 'Donation');

$multiply(5, 'Belastingdienst', 'Tax payment');
$multiply(2, 'CJIB Leeuwarden', 'Traffic fine');
$multiply(2, 'BGHU Belastingen', 'Local tax');

$multiply(2, 'International Card Services BV', 'Monthly card settlement');
// One row exercises the description-field rule for transfers-internal.
$multiply(4, 'ASN Bank', 'IDEAL BETALING, DANK U');

// Personal counterparties — every row below must stay uncategorised.

$multiply(2, 'EMPLOYER_01', 'Salaris mei 2026');
$multiply(1, 'EMPLOYER_PENSION_02', 'Pensioenuitkering');
$multiply(3, 'FAMILY_01', 'Bedankt voor het eten');
$multiply(2, 'FAMILY_02', 'Gas / water afrekening shared');
$multiply(2, 'P2P_01', 'Tikkie aan Jansen');
$multiply(1, 'P2P_02', 'Verjaardag cadeau');
$multiply(2, 'P2P_BUDGET_02', 'Spending budget refill');
// Surname-shaped P2P payments — should not match any seed rule.
$multiply(3, 'A.B. van der Linden', 'Maandelijkse overboeking');
$multiply(1, 'J. de Vries', 'Gezamenlijke kosten');
$multiply(3, 'Jansen via Tikkie', 'Tikkie betaling');
$multiply(4, 'DERD GELD BUDGETPOT', 'Budget app top-up');

return $rows;
