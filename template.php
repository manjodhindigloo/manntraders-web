<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
require_admin();

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="products_template.csv"');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel opens UTF-8 (₹) correctly
fputcsv($out, ProductImport::TEMPLATE_HEADERS, ',', '"', '');
fputcsv($out, [
    '3011411', 'Built-in Hob SHA 586 VBR', 'Sunflame', 'Built-in Hob',
    '5 Burner Brass Vortex Series', '2026-12-01', '42190', '54990', '0', '1 Year', 'Dec 2026 Price List',
], ',', '"', '');
fclose($out);
