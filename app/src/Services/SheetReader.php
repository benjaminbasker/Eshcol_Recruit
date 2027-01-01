<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

/**
 * Reads a list of people (name, mobile, area) from an Excel file (1 Jan 2027): .xlsx, .csv, and the ".xls" files many
 * portals export that are really a web page. The columns are found by their headings, or by what is in them.
 */
final class SheetReader
{
    public const MAX_ROWS = 2000;
    private const PART_MAX = 20 * 1048576;

    /** @return array{0: list<list<string>>, 1: ?string} the rows, or an error in plain words */
    public static function rows(string $path, string $fileName): array
    {
        $head = (string) file_get_contents($path, false, null, 0, 4096);
        if ($head === '') {
            return [[], 'The file is empty.'];
        }
        if (str_starts_with($head, "PK\x03\x04")) {
            return self::xlsx($path);
        }
        if (str_starts_with($head, "\xD0\xCF\x11\xE0")) {
            return [[], 'This is an old Excel file (.xls). Open it in Excel, choose Save As, Excel Workbook (.xlsx), and upload that.'];
        }
        $raw = self::utf8((string) file_get_contents($path));
        if (preg_match('/<(table|html)\b/i', $raw)) {
            return self::html($raw);
        }
        if (!preg_match('/\.(csv|txt|tsv)$/i', $fileName)) {
            return [[], 'This file could not be read. Upload an Excel (.xlsx) or CSV file.'];
        }
        return self::csv($raw);
    }

    private static function utf8(string $s): string
    {
        if (str_starts_with($s, "\xFF\xFE")) {
            return mb_convert_encoding(substr($s, 2), 'UTF-8', 'UTF-16LE');
        }
        $s = str_starts_with($s, "\xEF\xBB\xBF") ? substr($s, 3) : $s;
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }

    private static function csv(string $raw): array
    {
        $first = strtok($raw, "\r\n") ?: '';
        $sep = ',';
        foreach (["\t", ';'] as $s) {
            substr_count($first, $s) > substr_count($first, $sep) && $sep = $s;
        }
        $h = fopen('php://temp', 'r+');
        fwrite($h, $raw);
        rewind($h);
        $rows = [];
        while (($r = fgetcsv($h, null, $sep, '"', '')) !== false && count($rows) <= self::MAX_ROWS) {
            $rows[] = array_map(fn ($v) => trim((string) $v), $r);
        }
        fclose($h);
        return self::checked($rows);
    }

    private static function html(string $raw): array
    {
        $d = new \DOMDocument();
        $was = libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="UTF-8">' . $raw, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($was);
        $rows = [];
        foreach ($d->getElementsByTagName('tr') as $tr) {
            $r = [];
            foreach ($tr->childNodes as $c) {
                if (in_array(strtolower($c->nodeName), ['td', 'th'], true)) {
                    $r[] = trim((string) preg_replace('/\s+/u', ' ', $c->textContent));
                }
            }
            $r && $rows[] = $r;
            if (count($rows) > self::MAX_ROWS) {
                break;
            }
        }
        return self::checked($rows);
    }

    private static function xlsx(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return [[], 'This Excel file could not be opened. Save it again in Excel and try once more.'];
        }
        $sheet = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = (string) $zip->getNameIndex($i);
            if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $n) && ($sheet === '' || strnatcmp($n, $sheet) < 0)) {
                $sheet = $n;
            }
        }
        $xml = $sheet === '' ? '' : TextExtractor::zipEntry($zip, $sheet, self::PART_MAX);
        $shared = TextExtractor::zipEntry($zip, 'xl/sharedStrings.xml', self::PART_MAX);
        $zip->close();
        if ($xml === null || $shared === null) {
            return [[], 'This Excel file is too large. Keep only the names, numbers and areas, and try again.'];
        }
        if ($xml === '') {
            return [[], 'This is not an Excel workbook, or it has no sheet in it.'];
        }
        $strings = [];
        if ($shared !== '' && ($s = self::xml($shared))) {
            foreach ($s->getElementsByTagNameNS('*', 'si') as $si) {
                $strings[] = self::text($si);
            }
        }
        if (!$d = self::xml($xml)) {
            return [[], 'This Excel file could not be read. Save it again in Excel and try once more.'];
        }
        $rows = [];
        foreach ($d->getElementsByTagNameNS('*', 'row') as $row) {
            $r = [];
            $next = 0;
            foreach ($row->childNodes as $c) {
                if ($c->localName !== 'c' || !$c instanceof \DOMElement) {
                    continue;
                }
                $at = preg_match('/^([A-Z]{1,3})\d+$/', $c->getAttribute('r'), $m) ? self::column($m[1]) : $next;
                $next = $at + 1;
                if ($at > 100) {
                    continue;
                }
                $type = $c->getAttribute('t');
                $v = $type === 'inlineStr' ? self::text($c) : trim((string) $c->getElementsByTagNameNS('*', 'v')->item(0)?->textContent);
                $r[$at] = trim($type === 's' ? ($strings[(int) $v] ?? '') : self::number($v));
            }
            if ($r) {
                $full = array_fill(0, max(array_keys($r)) + 1, '');
                $rows[] = array_replace($full, $r);
            }
            if (count($rows) > self::MAX_ROWS) {
                break;
            }
        }
        return self::checked($rows);
    }

    private static function xml(string $s): ?\DOMDocument
    {
        if (stripos($s, '<!DOCTYPE') !== false) {
            return null; // never part of a real workbook
        }
        $d = new \DOMDocument();
        return @$d->loadXML($s, LIBXML_NONET) ? $d : null;
    }

    /** The text of a cell, without the phonetic guide some files carry. */
    private static function text(\DOMElement $e): string
    {
        $t = '';
        foreach ($e->getElementsByTagNameNS('*', 't') as $n) {
            $n->parentNode?->localName !== 'rPh' && $t .= $n->textContent;
        }
        return $t;
    }

    /** A mobile kept as a number: 9.87654321E9 back to its digits. */
    private static function number(string $v): string
    {
        return preg_match('/^\d(\.\d+)?E\+?\d+$/i', $v) ? number_format((float) $v, 0, '', '') : (string) preg_replace('/^(\d{10,13})\.0+$/', '$1', $v);
    }

    private static function column(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $l) {
            $n = $n * 26 + ord($l) - 64;
        }
        return $n - 1;
    }

    private static function checked(array $rows): array
    {
        $rows = array_values(array_filter($rows, fn ($r) => implode('', $r) !== ''));
        if (!$rows) {
            return [[], 'No rows were found in the file.'];
        }
        return count($rows) > self::MAX_ROWS ? [[], 'More than ' . number_format(self::MAX_ROWS) . ' rows. Split the file and upload one part at a time.'] : [$rows, null];
    }

    /**
     * The people in the rows. Every row with something in it is returned, so a wrong number is shown, not lost.
     * @return array{0: list<array{name: string, number: string, area: string}>, 1: ?string}
     */
    public static function people(array $rows): array
    {
        $map = [];
        $start = 0;
        foreach (array_slice($rows, 0, 10) as $i => $r) {
            $m = self::headings($r);
            if (isset($m['number'])) {
                $map = $m;
                $start = $i + 1;
                break;
            }
        }
        if (!$map) {
            // No headings: the column with the most mobile numbers, and the first column of words as the name.
            $count = [];
            $words = [];
            foreach ($rows as $r) {
                foreach ($r as $c => $v) {
                    WaBridge::number($v) !== null && $count[$c] = ($count[$c] ?? 0) + 1;
                    preg_match('/^[\p{L}\p{M} .]{2,}$/u', $v) && $words[$c] = ($words[$c] ?? 0) + 1;
                }
            }
            if (!$count) {
                return [[], 'No mobile numbers were found. The sheet needs a column of 10-digit mobile numbers.'];
            }
            arsort($count);
            ksort($words);
            $w = array_keys($words);
            $map = ['number' => [array_key_first($count)], 'name' => $w[0] ?? null, 'area' => $w[1] ?? null];
        }
        $out = [];
        foreach (array_slice($rows, $start) as $r) {
            $number = '';
            foreach ($map['number'] as $c) {
                foreach (preg_split('#[,/;]|\s{2,}|\n#', (string) ($r[$c] ?? '')) ?: [] as $v) {
                    $number = $number === '' ? trim($v) : $number;
                    if (WaBridge::number($v) !== null) {
                        $number = trim($v);
                        break 2;
                    }
                }
            }
            $name = isset($map['name']) ? trim((string) ($r[$map['name']] ?? '')) : '';
            if ($number === '' && $name === '') {
                continue;
            }
            $out[] = ['name' => $name, 'number' => $number, 'area' => isset($map['area']) ? trim((string) ($r[$map['area']] ?? '')) : ''];
        }
        return $out ? [$out, null] : [[], 'The sheet has headings but no people under them.'];
    }

    /** @return array{number?: list<int>, name?: int, area?: int} */
    private static function headings(array $r): array
    {
        $m = [];
        foreach ($r as $c => $v) {
            $v = mb_strtolower(trim((string) $v));
            if ($v === '' || mb_strlen($v) > 50 || preg_match('/\d{5}/', $v)) {
                continue;
            }
            if (preg_match('/mobile|phone|whats\s?app|cell|contact\s*(no|num)|^(contact|number)$|கைபேசி|தொலைபேசி|எண்$/u', $v)) {
                $m['number'][] = $c;
            } elseif (!isset($m['name']) && preg_match('/name|பெயர்/u', $v) && !preg_match('/father|mother|husband|guardian|company|employer|user|job|course|college|institut/', $v)) {
                $m['name'] = $c;
            } elseif (!isset($m['area']) && preg_match('/area|city|town|district|location|place|address|ஊர்|மாவட்டம்/u', $v)) {
                $m['area'] = $c;
            }
        }
        return $m;
    }
}
