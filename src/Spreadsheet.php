<?php

namespace SuperAdmin\Admin\Hisab;

/**
 * Tables as an Excel file (.xlsx): amounts are numbers, and texts stay texts, so nothing in them runs as a formula.
 * Written here, because the format needs little for this and PHP may lack the zip extension.
 */
final class Spreadsheet
{
    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const LINKS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** Cell formats, in the order of the style sheet. */
    private const PLAIN = 0;

    private const BOLD = 1;

    private const MONEY = 2;

    private const BOLD_MONEY = 3;

    /** @param  list<string|array<string, mixed>>  $parts  lines of text, and tables as Reports makes them */
    public static function make(array $parts, string $title): string
    {
        $rows = $widths = [];
        foreach ($parts as $part) {
            if (is_string($part)) {
                $rows[] = [[$part, self::BOLD]];

                continue;
            }
            $numbers = array_column($part['columns'], 'num');
            $labels = array_column($part['columns'], 'label');
            if (array_filter($labels) !== []) {
                $rows[] = array_map(fn ($label) => [$label, self::BOLD], $labels);
            }
            foreach ($part['rows'] as $row) {
                $cells = [];
                foreach (array_values($row['cells']) as $i => $value) {
                    $money = ($numbers[$i] ?? false) && preg_match('/^-?\d+(\.\d+)?$/', (string) $value);
                    $cells[] = [(string) $value, $money ? ($row['bold'] ? self::BOLD_MONEY : self::MONEY) : ($row['bold'] ? self::BOLD : self::PLAIN)];
                    $widths[$i] = max($widths[$i] ?? 10, min(50, mb_strlen((string) $value) + ($money ? 6 : 2)));
                }
                $rows[] = $cells;
            }
            if ($part['note'] ?? null) {
                $rows[] = [[$part['note'], self::PLAIN]];
            }
            $rows[] = [];
        }

        return self::zip([
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels' => self::links(['officeDocument' => 'xl/workbook.xml']),
            'xl/_rels/workbook.xml.rels' => self::links(['worksheet' => 'worksheets/sheet1.xml', 'styles' => 'styles.xml']),
            'xl/workbook.xml' => '<workbook xmlns="'.self::MAIN.'" xmlns:r="'.self::LINKS.'"><sheets><sheet name="'.self::text(self::sheetName($title)).'" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/styles.xml' => self::styles(),
            'xl/worksheets/sheet1.xml' => self::sheet($rows, $widths),
        ]);
    }

    private static function sheet(array $rows, array $widths): string
    {
        $xml = '<worksheet xmlns="'.self::MAIN.'">';
        if ($widths !== []) {
            ksort($widths);
            $xml .= '<cols>';
            foreach ($widths as $i => $width) {
                $n = $i + 1;
                $xml .= "<col min=\"{$n}\" max=\"{$n}\" width=\"{$width}\" customWidth=\"1\"/>";
            }
            $xml .= '</cols>';
        }
        $xml .= '<sheetData>';
        foreach ($rows as $y => $cells) {
            $line = $y + 1;
            $xml .= "<row r=\"{$line}\">";
            foreach ($cells as $x => [$value, $style]) {
                if ($value === '') {
                    continue;
                }
                $at = self::column($x).$line;
                $xml .= $style === self::MONEY || $style === self::BOLD_MONEY
                    ? "<c r=\"{$at}\" s=\"{$style}\"><v>{$value}</v></c>"
                    : "<c r=\"{$at}\" s=\"{$style}\" t=\"inlineStr\"><is><t xml:space=\"preserve\">".self::text((string) $value).'</t></is></c>';
            }
            $xml .= '</row>';
        }

        return $xml.'</sheetData></worksheet>';
    }

    private static function styles(): string
    {
        // Excel can show lakh and crore only for one sign, so a negative amount has the commas of thousands.
        $money = app(Books::class)->setting('grouping') === 'SOUTH_ASIAN' ? '[>=10000000]##\,##\,##\,##0.00;[>=100000]##\,##\,##0.00;#,##0.00' : '#,##0.00';
        $font = fn (string $more) => "<font>{$more}<sz val=\"11\"/><name val=\"Calibri\"/></font>";
        $cell = fn (int $number, int $font) => "<xf numFmtId=\"{$number}\" fontId=\"{$font}\" fillId=\"0\" borderId=\"0\" xfId=\"0\" applyNumberFormat=\"1\" applyFont=\"1\"/>";

        return '<styleSheet xmlns="'.self::MAIN.'"><numFmts count="1"><numFmt numFmtId="164" formatCode="'.self::text($money).'"/></numFmts><fonts count="2">'.$font('').$font('<b/>').'</fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4">'.$cell(0, 0).$cell(0, 1).$cell(164, 0).$cell(164, 1).'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    private static function links(array $targets): string
    {
        $xml = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $n = 0;
        foreach ($targets as $type => $target) {
            $n++;
            $xml .= "<Relationship Id=\"rId{$n}\" Type=\"".self::LINKS."/{$type}\" Target=\"{$target}\"/>";
        }

        return $xml.'</Relationships>';
    }

    /** At most 31 characters, and none that Excel keeps for itself. */
    private static function sheetName(string $title): string
    {
        $name = trim(mb_substr(str_replace(['[', ']', ':', '*', '?', '/', '\\', "'"], ' ', $title), 0, 31));

        return $name === '' ? 'Report' : $name;
    }

    private static function text(string $text): string
    {
        return htmlspecialchars(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function column(int $i): string
    {
        $name = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $name = chr(65 + ($i - 1) % 26).$name;
        }

        return $name;
    }

    /** @param  array<string, string>  $files */
    private static function zip(array $files): string
    {
        $body = $index = '';
        foreach ($files as $name => $data) {
            $data = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".$data;
            $packed = gzdeflate($data);
            // Version, flags (names in UTF-8), deflate, 1 January 1980, checksum and sizes.
            $about = pack('vvvvvVVVvv', 20, 0x0800, 8, 0, 0x21, crc32($data), strlen($packed), strlen($data), strlen($name), 0);
            $index .= "PK\x01\x02".pack('v', 20).$about.pack('vvvVV', 0, 0, 0, 0, strlen($body)).$name;
            $body .= "PK\x03\x04".$about.$name.$packed;
        }

        return $body.$index."PK\x05\x06".pack('vvvvVVv', 0, 0, count($files), count($files), strlen($index), strlen($body), 0);
    }
}
