<?php

namespace App\Services\Prices;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Reads the HTML table of market.dam.gov.bd's "দৈনিক বাজার দর প্রতিবেদন" (daily market price report).
 *
 * The table looks like (columns depend on the price types requested):
 *   পন্যের গ্রুপ | পন্যের নাম ও বিবরণ | পরিমাপ | খুচরা দর(টাকায়)সর্বনিম্ন দর | পরিমাপ | পাইকারী দর(টাকায়)সর্বোচ্চ দর
 *   ১ | ২ | ৩ | ৪                       ← a column-number row, skipped
 *   চাল | মোটা চাল | কেজি | ৫২ …
 *
 * Columns are found by their Bangla header words, not by position, so a reordered or extended
 * table still parses. Rows that don't fit are skipped and counted by the ingestor.
 */
class DamReportParser
{
    /** @return list<array<string, string|null>> */
    public function parse(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }
        $doc = new DOMDocument;
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        $xpath = new DOMXPath($doc);

        $table = $xpath->query('//*[@id="printArea"]//table')->item(0) ?? $xpath->query('//table')->item(0);
        if (! $table instanceof DOMElement) {
            return [];
        }

        $columns = null;
        $group = null;
        $rows = [];
        foreach ($xpath->query('.//tr', $table) as $tr) {
            $cells = [];
            foreach ($xpath->query('./th|./td', $tr) as $cell) {
                $cells[] = $this->clean($cell->textContent);
            }
            if (! $cells) {
                continue;
            }
            if ($columns === null) {
                $columns = $this->mapColumns($cells);
                if ($columns === null) {
                    return [];
                }

                continue;
            }
            // The "১ ২ ৩ ৪" column-number row.
            if (collect($cells)->every(fn ($c) => preg_match('/^[০-৯0-9]{1,2}$/u', $c))) {
                continue;
            }

            $name = $cells[$columns['name']] ?? '';
            if (isset($columns['group']) && ($cells[$columns['group']] ?? '') !== '') {
                $group = $cells[$columns['group']];
            }
            $row = ['group' => $group, 'variety' => $name, 'unit' => isset($columns['unit']) ? ($cells[$columns['unit']] ?? null) : null];
            foreach (['wholesale_min', 'wholesale_max', 'retail_min', 'retail_max'] as $key) {
                $row[$key] = isset($columns[$key]) ? ($cells[$columns[$key]] ?? null) : null;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** Header text → column index. Null when this isn't a price table. */
    private function mapColumns(array $headers): ?array
    {
        $map = [];
        foreach ($headers as $i => $h) {
            $isWholesale = str_contains($h, 'পাইকারী') || str_contains($h, 'পাইকারি');
            $isRetail = str_contains($h, 'খুচরা');
            $isMin = str_contains($h, 'সর্বনিম্ন');
            $isMax = str_contains($h, 'সর্বোচ্চ');
            if (str_contains($h, 'গ্রুপ')) {
                $map['group'] = $i;
            } elseif (str_contains($h, 'নাম')) {
                $map['name'] = $i;
            } elseif (str_contains($h, 'পরিমাপ') || str_contains($h, 'একক')) {
                $map['unit'] ??= $i; // retail and wholesale each get a unit column; they match
            } elseif ($isWholesale || $isRetail) {
                $kind = $isWholesale ? 'wholesale' : 'retail';
                // A single unlabelled price fills both ends of the range.
                if ($isMin || ! $isMax) {
                    $map[$kind.'_min'] ??= $i;
                }
                if ($isMax || ! $isMin) {
                    $map[$kind.'_max'] ??= $i;
                }
            }
        }

        $hasPrice = array_intersect(array_keys($map), ['wholesale_min', 'wholesale_max', 'retail_min', 'retail_max']);

        return isset($map['name']) && $hasPrice ? $map : null;
    }

    private function clean(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
