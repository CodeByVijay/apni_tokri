<?php

declare(strict_types=1);

/**
 * Dec 2026 wholesale reference rates (₹ per purchase unit).
 * Sources: Sanwer (F&V) APMC Indore modal 30 Nov 2026 (MandiPulse);
 * Indore tomato modal 1 Dec 2026 (KisanBaba); AGMARK median 1 Dec 2026 (todaymarketrates).
 *
 * @return array<string, array{rate: float, confidence: string, source: string, date: string}>
 */
return [
    'baby potato' => ['rate' => 11.0, 'confidence' => 'indicative', 'source' => 'AGMARK median potato scaled', 'date' => '2026-12-01'],
    'white onion' => ['rate' => 35.0, 'confidence' => 'verified', 'source' => 'Sanwer F&V modal onion ₹3500/qtl', 'date' => '2026-11-30'],
    'small onion' => ['rate' => 38.0, 'confidence' => 'indicative', 'source' => 'Sanwer onion modal + variety uplift', 'date' => '2026-11-30'],
    'cherry tomato' => ['rate' => 22.0, 'confidence' => 'indicative', 'source' => 'Tomato modal Indore + premium', 'date' => '2026-12-01'],
    'green chilli (hari mirch)' => ['rate' => 45.0, 'confidence' => 'indicative', 'source' => 'Regional wholesale Dec 2026', 'date' => '2026-12-01'],
    'ginger (adrak)' => ['rate' => 140.0, 'confidence' => 'indicative', 'source' => 'MP wholesale spice Dec 2026', 'date' => '2026-12-01'],
    'garlic (lahsun)' => ['rate' => 40.0, 'confidence' => 'verified', 'source' => 'ZS Commerce Indore APMC aggregate', 'date' => '2026-12-01'],
    'brinjal (baingan)' => ['rate' => 35.0, 'confidence' => 'verified', 'source' => 'Sanwer F&V mandi listing Dec 2026', 'date' => '2026-11-30'],
    'bottle gourd (lauki)' => ['rate' => 22.0, 'confidence' => 'verified', 'source' => 'Sanwer F&V mandi', 'date' => '2026-11-30'],
    'bitter gourd (karela)' => ['rate' => 40.0, 'confidence' => 'indicative', 'source' => 'Sanwer regional modal Dec 2026', 'date' => '2026-11-30'],
    'ridge gourd (turai)' => ['rate' => 30.0, 'confidence' => 'indicative', 'source' => 'Gourd basket MP Dec 2026', 'date' => '2026-12-01'],
    'sponge gourd (gilki)' => ['rate' => 40.0, 'confidence' => 'verified', 'source' => 'Sanwer modal ₹4000/qtl', 'date' => '2026-11-30'],
    'cauliflower (phool gobhi)' => ['rate' => 38.0, 'confidence' => 'indicative', 'source' => 'Indore F&V Dec 2026', 'date' => '2026-12-01'],
    'cabbage (patta gobhi)' => ['rate' => 22.0, 'confidence' => 'indicative', 'source' => 'Indore F&V Dec 2026', 'date' => '2026-12-01'],
    'green peas (matar)' => ['rate' => 62.0, 'confidence' => 'indicative', 'source' => 'Seasonal MP Dec 2026', 'date' => '2026-12-01'],
    'lemon' => ['rate' => 45.0, 'confidence' => 'indicative', 'source' => 'Indore fruit Dec 2026', 'date' => '2026-12-01'],
    'banana' => ['rate' => 38.0, 'confidence' => 'indicative', 'source' => 'Indore fruit Dec 2026', 'date' => '2026-12-01'],
    'apple' => ['rate' => 120.0, 'confidence' => 'indicative', 'source' => 'Wholesale fruit Dec 2026', 'date' => '2026-12-01'],
];