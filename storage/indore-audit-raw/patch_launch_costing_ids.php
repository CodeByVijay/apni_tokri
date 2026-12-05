<?php
declare(strict_types=1);
/** Remap NEW-* placeholders to verified production product IDs in costing CSVs. */
$map = [
    'NEW-PEELED-ONION' => '60',
    'NEW-SLICED-ONION' => '61',
    'NEW-LEMON' => '62',
    'NEW-SARSON' => '63',
    'NEW-BATHUA' => '64',
    'NEW-ALOO-MATAR' => '65',
    'NEW-GAJAR-MATAR' => '66',
    'NEW-GREEN-CHILLI' => '67', // pending creation — update after admin save
];
foreach ([
    '/var/www/html/veggie_tokri/docs/INDORE_LAUNCH_FINAL_COSTING.csv',
    '/var/www/html/veggie_tokri/docs/INDORE_LAUNCH_FINAL_PRICE_APPROVAL.csv',
] as $path) {
    $rows = file($path, FILE_IGNORE_NEW_LINES);
    $out = [];
    foreach ($rows as $i => $line) {
        if ($i === 0) {
            $out[] = $line;
            continue;
        }
        foreach ($map as $from => $to) {
            $line = str_replace($from . ',', $to . ',', $line);
        }
        $out[] = $line;
    }
    file_put_contents($path, implode("\n", $out) . "\n");
}
echo "Patched IDs\n";