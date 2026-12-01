<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

class SimpleXlsxExporter
{
    public const STYLE_TEXT = 0;

    public const STYLE_HEADER = 1;

    public const STYLE_NUMBER = 2;

    public const STYLE_TITLE = 3;

    public const STYLE_SUBTITLE = 4;

    public const STYLE_SPACER = 5;

    public const STYLE_SECTION = 6;

    public const STYLE_LABEL = 7;

    public const STYLE_VALUE_TEXT = 8;

    public const STYLE_VALUE_COUNT = 9;

    public const STYLE_VALUE_CURRENCY = 10;

    public const STYLE_ZEBRA_TEXT = 11;

    public const STYLE_TEXT_WRAP = 12;

    public const STYLE_ZEBRA_TEXT_WRAP = 13;

    public const STYLE_CURRENCY = 14;

    public const STYLE_ZEBRA_CURRENCY = 15;

    public const STYLE_ZEBRA_NUMBER = 16;

    /**
     * Build a multi-sheet OOXML .xlsx binary payload using PHP's native ZipArchive.
     *
     * @param  array<int, array<string, mixed>>  $sheets
     */
    public static function build(array $sheets): string
    {
        if ($sheets === []) {
            throw new RuntimeException('Minimal satu lembar kerja diperlukan untuk membuat berkas XLSX.');
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'bku_xlsx_');
        if ($tmpFile === false) {
            throw new RuntimeException('Gagal menyiapkan berkas sementara untuk ekspor XLSX.');
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($tmpFile, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
                throw new RuntimeException('Gagal membuka arsip ZIP untuk ekspor XLSX.');
            }

            $sheetCount = count($sheets);
            $zip->addFromString('[Content_Types].xml', self::contentTypesXml($sheetCount));
            $zip->addFromString('_rels/.rels', self::rootRelsXml());
            $zip->addFromString('xl/workbook.xml', self::workbookXml($sheets));
            $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml($sheetCount));
            $zip->addFromString('xl/styles.xml', self::stylesXml());

            foreach (array_values($sheets) as $index => $sheet) {
                $sheetNumber = $index + 1;
                $zip->addFromString(
                    "xl/worksheets/sheet{$sheetNumber}.xml",
                    self::worksheetXml($sheet)
                );
            }

            if (! $zip->close()) {
                throw new RuntimeException('Gagal menutup arsip XLSX.');
            }

            $binary = file_get_contents($tmpFile);
            if ($binary === false || $binary === '') {
                throw new RuntimeException('Gagal membaca hasil ekspor XLSX.');
            }

            return $binary;
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    private static function contentTypesXml(int $sheetCount): string
    {
        $overrides = '';
        for ($i = 1; $i <= $sheetCount; $i++) {
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .$overrides
            .'</Types>';
    }

    private static function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    /**
     * @param  array<int, array<string, mixed>>  $sheets
     */
    private static function workbookXml(array $sheets): string
    {
        $sheetNodes = '';
        foreach (array_values($sheets) as $index => $sheet) {
            $sheetId = $index + 1;
            $name = self::sanitizeSheetName((string) ($sheet['name'] ?? "Sheet {$sheetId}"));
            $sheetNodes .= '<sheet name="'.self::xmlEscape($name).'" sheetId="'.$sheetId.'" r:id="rId'.$sheetId.'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$sheetNodes.'</sheets>'
            .'</workbook>';
    }

    private static function workbookRelsXml(int $sheetCount): string
    {
        $rels = '';
        for ($i = 1; $i <= $sheetCount; $i++) {
            $rels .= '<Relationship Id="rId'.$i.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';
        }
        $stylesId = $sheetCount + 1;
        $rels .= '<Relationship Id="rId'.$stylesId.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$rels
            .'</Relationships>';
    }

    private static function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="6">'
            // 0: body text
            .'<font><sz val="10"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            // 1: table header white bold
            .'<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            // 2: title banner 13pt white bold
            .'<font><b/><sz val="13"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            // 3: subtitle muted slate
            .'<font><sz val="9"/><color rgb="FF475569"/><name val="Calibri"/></font>'
            // 4: section header sky-blue bold
            .'<font><b/><sz val="10"/><color rgb="FF0369A1"/><name val="Calibri"/></font>'
            // 5: bold dark navy value
            .'<font><b/><sz val="10"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="7">'
            // 0 & 1 are mandatory OOXML defaults
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            // 2: dark navy #0F172A
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF0F172A"/><bgColor indexed="64"/></patternFill></fill>'
            // 3: soft slate #F1F5F9
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/><bgColor indexed="64"/></patternFill></fill>'
            // 4: soft sky-blue #E0F2FE
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFE0F2FE"/><bgColor indexed="64"/></patternFill></fill>'
            // 5: subtle slate #F8FAFC
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/><bgColor indexed="64"/></patternFill></fill>'
            // 6: crisp white #FFFFFF
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFFFFFFF"/><bgColor indexed="64"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="3">'
            // 0: no border
            .'<border><left/><right/><top/><bottom/><diagonal/></border>'
            // 1: thin #CBD5E1
            .'<border>'
            .'<left style="thin"><color rgb="FFCBD5E1"/></left>'
            .'<right style="thin"><color rgb="FFCBD5E1"/></right>'
            .'<top style="thin"><color rgb="FFCBD5E1"/></top>'
            .'<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
            .'<diagonal/>'
            .'</border>'
            // 2: thin #93C5FD for section headers
            .'<border>'
            .'<left style="thin"><color rgb="FF93C5FD"/></left>'
            .'<right style="thin"><color rgb="FF93C5FD"/></right>'
            .'<top style="thin"><color rgb="FF93C5FD"/></top>'
            .'<bottom style="thin"><color rgb="FF93C5FD"/></bottom>'
            .'<diagonal/>'
            .'</border>'
            .'</borders>'
            .'<cellStyleXfs count="1">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>'
            .'</cellStyleXfs>'
            .'<cellXfs count="17">'
            // 0: STYLE_TEXT
            .'<xf numFmtId="0" fontId="0" fillId="6" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top"/></xf>'
            // 1: STYLE_HEADER
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            // 2: STYLE_NUMBER
            .'<xf numFmtId="3" fontId="0" fillId="6" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>'
            // 3: STYLE_TITLE
            .'<xf numFmtId="0" fontId="2" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 4: STYLE_SUBTITLE
            .'<xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 5: STYLE_SPACER
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            // 6: STYLE_SECTION
            .'<xf numFmtId="0" fontId="4" fillId="4" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 7: STYLE_LABEL
            .'<xf numFmtId="0" fontId="0" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 8: STYLE_VALUE_TEXT
            .'<xf numFmtId="0" fontId="0" fillId="6" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 9: STYLE_VALUE_COUNT
            .'<xf numFmtId="3" fontId="5" fillId="6" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 10: STYLE_VALUE_CURRENCY
            .'<xf numFmtId="3" fontId="5" fillId="6" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 11: STYLE_ZEBRA_TEXT
            .'<xf numFmtId="0" fontId="0" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top"/></xf>'
            // 12: STYLE_TEXT_WRAP
            .'<xf numFmtId="0" fontId="0" fillId="6" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
            // 13: STYLE_ZEBRA_TEXT_WRAP
            .'<xf numFmtId="0" fontId="0" fillId="5" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
            // 14: STYLE_CURRENCY
            .'<xf numFmtId="3" fontId="0" fillId="6" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>'
            // 15: STYLE_ZEBRA_CURRENCY
            .'<xf numFmtId="3" fontId="0" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>'
            // 16: STYLE_ZEBRA_NUMBER
            .'<xf numFmtId="3" fontId="0" fillId="5" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>'
            .'</cellXfs>'
            .'<cellStyles count="1">'
            .'<cellStyle name="Normal" xfId="0" builtinId="0"/>'
            .'</cellStyles>'
            .'</styleSheet>';
    }

    /**
     * @param  array<string, mixed>  $sheet
     */
    private static function worksheetXml(array $sheet): string
    {
        $headers = array_values($sheet['headers'] ?? []);
        $rows = $sheet['rows'] ?? [];
        $title = isset($sheet['title']) ? (string) $sheet['title'] : null;
        $subtitle = isset($sheet['subtitle']) ? (string) $sheet['subtitle'] : null;
        $colWidths = $sheet['col_widths'] ?? [];
        $zebra = (bool) ($sheet['zebra'] ?? false);
        $wrapCols = array_map('intval', $sheet['wrap_cols'] ?? []);
        $currencyCols = array_map('intval', $sheet['currency_cols'] ?? []);

        $colCount = max(1, count($headers));
        if ($colWidths !== []) {
            $colCount = max($colCount, max(array_map('intval', array_keys($colWidths))));
        }
        foreach ($rows as $row) {
            if (is_array($row) && ! array_key_exists('section', $row)) {
                $cells = $row['cells'] ?? $row;
                if (is_array($cells)) {
                    $colCount = max($colCount, count($cells));
                }
            }
        }
        $lastCol = self::columnLetter($colCount);

        $maxLengths = [];
        $allRowsXml = '';
        $merges = [];
        $rowNumber = 0;

        if ($title !== null && $title !== '') {
            $rowNumber++;
            $allRowsXml .= self::bannerRowXml($rowNumber, $colCount, $title, self::STYLE_TITLE, 28);
            if ($colCount > 1) {
                $merges[] = "A{$rowNumber}:{$lastCol}{$rowNumber}";
            }
        }

        if ($subtitle !== null && $subtitle !== '') {
            $rowNumber++;
            $allRowsXml .= self::bannerRowXml($rowNumber, $colCount, $subtitle, self::STYLE_SUBTITLE, 20);
            if ($colCount > 1) {
                $merges[] = "A{$rowNumber}:{$lastCol}{$rowNumber}";
            }
            // Blank spacer row between metadata banner and content block.
            $rowNumber++;
            $allRowsXml .= '<row r="'.$rowNumber.'" ht="10" customHeight="1"><c r="A'.$rowNumber.'" s="'.self::STYLE_SPACER.'"/></row>';
        }

        $headerRow = null;
        if ($headers !== []) {
            $rowNumber++;
            $headerRow = $rowNumber;
            $cellsXml = '';
            foreach ($headers as $colIdx => $header) {
                $colNumber = $colIdx + 1;
                $text = self::cleanString((string) $header);
                $maxLengths[$colNumber] = max($maxLengths[$colNumber] ?? 0, self::displayWidth($text));
                $ref = self::columnLetter($colNumber).$rowNumber;
                $cellsXml .= '<c r="'.$ref.'" t="inlineStr" s="'.self::STYLE_HEADER.'"><is><t xml:space="preserve">'.self::xmlEscape($text).'</t></is></c>';
            }
            $allRowsXml .= '<row r="'.$rowNumber.'" ht="24" customHeight="1">'.$cellsXml.'</row>';
        }

        $dataRowIndex = 0;
        foreach ($rows as $row) {
            if (is_array($row) && array_key_exists('section', $row)) {
                $rowNumber++;
                $allRowsXml .= self::bannerRowXml(
                    $rowNumber,
                    $colCount,
                    (string) $row['section'],
                    self::STYLE_SECTION,
                    (int) ($row['height'] ?? 22)
                );
                if ($colCount > 1) {
                    $merges[] = "A{$rowNumber}:{$lastCol}{$rowNumber}";
                }
                continue;
            }

            $rowNumber++;
            $dataRowIndex++;
            $isZebra = $zebra && ($dataRowIndex % 2 === 0);
            $rowHeight = is_array($row) && isset($row['height']) ? (int) $row['height'] : null;
            $cells = is_array($row) && array_key_exists('cells', $row) ? $row['cells'] : $row;

            $cellsXml = '';
            foreach (array_values($cells) as $colIdx => $rawCell) {
                $colNumber = $colIdx + 1;
                $explicitStyle = null;
                $value = $rawCell;
                if (is_array($rawCell)) {
                    $explicitStyle = isset($rawCell['style']) ? (int) $rawCell['style'] : null;
                    $value = $rawCell['value'] ?? '';
                }

                $ref = self::columnLetter($colNumber).$rowNumber;
                if ((is_int($value) || is_float($value)) && is_finite((float) $value)) {
                    $isCurrency = in_array($colNumber, $currencyCols, true)
                        || in_array($explicitStyle, [self::STYLE_CURRENCY, self::STYLE_ZEBRA_CURRENCY, self::STYLE_VALUE_CURRENCY], true);
                    $numericLiteral = self::formatNumericLiteral($value);
                    $formattedDisplay = number_format((float) $value, 0, '.', ',');
                    $maxLengths[$colNumber] = max($maxLengths[$colNumber] ?? 0, strlen($formattedDisplay));

                    $style = $explicitStyle ?? ($isCurrency
                        ? ($isZebra ? self::STYLE_ZEBRA_CURRENCY : self::STYLE_CURRENCY)
                        : ($isZebra ? self::STYLE_ZEBRA_NUMBER : self::STYLE_NUMBER));

                    $cellsXml .= '<c r="'.$ref.'" s="'.$style.'"><v>'.$numericLiteral.'</v></c>';
                } else {
                    $text = self::cleanString((string) ($value ?? ''));
                    $maxLengths[$colNumber] = max($maxLengths[$colNumber] ?? 0, self::displayWidth($text));

                    $isWrap = in_array($colNumber, $wrapCols, true);
                    $style = $explicitStyle ?? ($isWrap
                        ? ($isZebra ? self::STYLE_ZEBRA_TEXT_WRAP : self::STYLE_TEXT_WRAP)
                        : ($isZebra ? self::STYLE_ZEBRA_TEXT : self::STYLE_TEXT));

                    $cellsXml .= '<c r="'.$ref.'" t="inlineStr" s="'.$style.'"><is><t xml:space="preserve">'.self::xmlEscape($text).'</t></is></c>';
                }
            }

            $heightAttr = $rowHeight !== null ? ' ht="'.$rowHeight.'" customHeight="1"' : '';
            $allRowsXml .= '<row r="'.$rowNumber.'"'.$heightAttr.'>'.$cellsXml.'</row>';
        }

        $sheetViewsXml = '<sheetViews><sheetView workbookViewId="0"/></sheetViews>';

        $colsXml = '<cols>';
        for ($colNumber = 1; $colNumber <= $colCount; $colNumber++) {
            if (isset($colWidths[$colNumber])) {
                $width = number_format((float) $colWidths[$colNumber], 2, '.', '');
            } else {
                $maxLen = $maxLengths[$colNumber] ?? 10;
                $width = number_format(min(54, max(9, $maxLen + 4)), 2, '.', '');
            }
            $colsXml .= '<col min="'.$colNumber.'" max="'.$colNumber.'" width="'.$width.'" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        $mergeCellsXml = '';
        if ($merges !== []) {
            $mergeCellsXml = '<mergeCells count="'.count($merges).'">';
            foreach ($merges as $ref) {
                $mergeCellsXml .= '<mergeCell ref="'.$ref.'"/>';
            }
            $mergeCellsXml .= '</mergeCells>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .$sheetViewsXml
            .$colsXml
            .'<sheetData>'.$allRowsXml.'</sheetData>'
            .$mergeCellsXml
            .'</worksheet>';
    }

    private static function bannerRowXml(int $rowNumber, int $colCount, string $text, int $style, int $height): string
    {
        $clean = self::cleanString($text);
        $cellsXml = '<c r="A'.$rowNumber.'" t="inlineStr" s="'.$style.'"><is><t xml:space="preserve">'.self::xmlEscape($clean).'</t></is></c>';
        for ($colNumber = 2; $colNumber <= $colCount; $colNumber++) {
            $cellsXml .= '<c r="'.self::columnLetter($colNumber).$rowNumber.'" s="'.$style.'"/>';
        }

        return '<row r="'.$rowNumber.'" ht="'.$height.'" customHeight="1">'.$cellsXml.'</row>';
    }

    private static function columnLetter(int $columnNumber): string
    {
        $letter = '';
        while ($columnNumber > 0) {
            $modulo = ($columnNumber - 1) % 26;
            $letter = chr(65 + $modulo).$letter;
            $columnNumber = intdiv($columnNumber - $modulo, 26);
        }

        return $letter;
    }

    private static function sanitizeSheetName(string $name): string
    {
        $clean = str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', self::cleanString($name));
        $clean = trim((string) preg_replace('/\s+/u', ' ', $clean));
        if ($clean === '') {
            $clean = 'Sheet';
        }

        return mb_substr($clean, 0, 31, 'UTF-8');
    }

    private static function cleanString(string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value);
    }

    private static function xmlEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function displayWidth(string $text): int
    {
        if ($text === '') {
            return 0;
        }
        $lines = preg_split('/\R/u', $text) ?: [$text];
        $max = 0;
        foreach ($lines as $line) {
            $max = max($max, mb_strlen($line, 'UTF-8'));
        }

        return $max;
    }

    private static function formatNumericLiteral(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        $rounded = round($value, 2);
        if (abs($rounded - round($rounded)) < 0.00001) {
            return (string) (int) round($rounded);
        }

        return rtrim(rtrim(number_format($rounded, 2, '.', ''), '0'), '.');
    }
}
