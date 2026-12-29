<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Model\Evidence;

class Csv
{
    public function encode(array $columns, array $rows): string
    {
        $file = fopen('php://memory', 'w+b');
        if ($file === false) {
            throw new \RuntimeException('Could not open the case CSV buffer.');
        }
        try {
            if (fputcsv($file, $columns, ',', '"', '', "\r\n") === false) {
                throw new \RuntimeException('Could not write the case CSV header.');
            }
            foreach ($rows as $row) {
                $cells = array_map(fn (string $column): string => $this->safe((string) ($row[$column] ?? '')), $columns);
                if (fputcsv($file, $cells, ',', '"', '', "\r\n") === false) {
                    throw new \RuntimeException('Could not write a case CSV row.');
                }
            }
            rewind($file);
            $csv = stream_get_contents($file);
            if ($csv === false) {
                throw new \RuntimeException('Could not read the case CSV buffer.');
            }
            return $csv;
        } finally {
            fclose($file);
        }
    }

    private function safe(string $cell): string
    {
        if (preg_match('/^[\p{Z}\p{Cf}]*(?:[\t\r\n]|[\p{Z}\p{Cc}\p{Cf}]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}])/u', $cell) !== 0) {
            return "'" . $cell;
        }
        return $cell;
    }
}
