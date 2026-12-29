<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Test\Unit\Evidence;

use KramKit\AdminActivityLog\Model\Evidence\Csv;
use PHPUnit\Framework\TestCase;

class CsvTest extends TestCase
{
    public function testProtectsFormulaLikeValuesAndPreservesInternationalText(): void
    {
        $inputs = [
            '=1+1',
            ' +10',
            "\u{200B}-42",
            "\tfirst",
            "@SUM(1,2)",
            "＝1",
            "\u{0001}\tfirst",
            " \u{2060}\rfirst",
            'Papetería, “東京”',
            "Line one\nLine two",
            'résumé',
        ];
        $csv = (new Csv())->encode(['product_sku', 'scope'], array_map(
            static fn (string $value): array => ['product_sku' => $value, 'scope' => 'stores/3'],
            $inputs
        ));
        $file = fopen('php://memory', 'w+b');
        fwrite($file, $csv);
        rewind($file);
        $this->assertSame(['product_sku', 'scope'], fgetcsv($file, null, ',', '"', ''));
        foreach ($inputs as $index => $input) {
            $this->assertSame(
                [($index < 8 ? "'" : '') . $input, 'stores/3'],
                fgetcsv($file, null, ',', '"', '')
            );
        }
        fclose($file);
    }
}
