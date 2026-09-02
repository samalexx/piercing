<?php

namespace Piercing\Framework\Excel;

/**
 * Сборка XLSX без PhpSpreadsheet: тому нужны ext-zip и ext-mbstring,
 * а на шаред-хостинге их может не быть. ZIP пакуем вручную.
 */
class XlsxWriter
{
    // Индексы стилей в cellXfs, см. buildStyles()
    private const STYLES = [
        'default'   => 0,
        'title'     => 1,
        'label'     => 2,
        'section'   => 3,
        'header'    => 4,
        'money'     => 5,
        'moneyBold' => 6,
        'int'       => 7,
        'intBold'   => 8,
        'date'      => 9,
        'bold'      => 2,
        'muted'     => 10,
    ];

    /** @var array<int, array{name: string, widths: array<int, float>, freezeRows: int, autofilter: ?string, rows: string[], rowCount: int}> */
    private array $sheets = [];

    public static function text(mixed $value, string $style = 'default'): array
    {
        return ['t' => 's', 'v' => (string)$value, 'style' => $style];
    }

    public static function int(mixed $value, string $style = 'int'): array
    {
        return ['t' => 'n', 'v' => (int)$value, 'style' => $style];
    }

    public static function money(mixed $value, bool $bold = false): array
    {
        return ['t' => 'n', 'v' => round((float)$value, 2), 'style' => $bold ? 'moneyBold' : 'money'];
    }

    // Дата числом с датным форматом, иначе в Excel не работают сортировка и фильтры
    public static function date(?string $date): array
    {
        if (!$date) {
            return self::text('');
        }
        $ts = strtotime($date . ' 00:00:00 UTC');
        if ($ts === false) {
            return self::text($date);
        }
        // 25569 — смещение эпохи Unix от 1900-01-00
        return ['t' => 'n', 'v' => intdiv($ts, 86400) + 25569, 'style' => 'date'];
    }

    public static function blank(): array
    {
        return ['t' => 's', 'v' => '', 'style' => 'default'];
    }

    /**
     * @param array<int, float> $columnWidths ширины колонок слева направо
     * @param int $freezeRows сколько верхних строк закрепить
     * @return int индекс листа для addRow()
     */
    public function addSheet(string $name, array $columnWidths = [], int $freezeRows = 0): int
    {
        $this->sheets[] = [
            'name'       => $this->sanitizeSheetName($name),
            'widths'     => $columnWidths,
            'freezeRows' => $freezeRows,
            'autofilter' => null,
            'rows'       => [],
            'rowCount'   => 0,
        ];

        return count($this->sheets) - 1;
    }

    // $range в формате "A1:L40"
    public function setAutofilter(int $sheet, string $range): void
    {
        $this->sheets[$sheet]['autofilter'] = $range;
    }

    /**
     * @param array<int, array|string|int|float|null> $cells
     */
    public function addRow(int $sheet, array $cells = []): void
    {
        $rowIndex = ++$this->sheets[$sheet]['rowCount'];

        if (empty($cells)) {
            $this->sheets[$sheet]['rows'][] = '<row r="' . $rowIndex . '"/>';
            return;
        }

        $xml = '<row r="' . $rowIndex . '">';
        $col = 0;
        foreach ($cells as $cell) {
            $col++;
            $xml .= $this->renderCell($this->normalizeCell($cell), $this->columnLetter($col) . $rowIndex);
        }
        $xml .= '</row>';

        $this->sheets[$sheet]['rows'][] = $xml;
    }

    /**
     * @param array<int, array> $rows
     */
    public function addRows(int $sheet, array $rows): void
    {
        foreach ($rows as $row) {
            $this->addRow($sheet, $row);
        }
    }

    // Номер следующей строки, нужен для диапазона автофильтра
    public function nextRow(int $sheet): int
    {
        return $this->sheets[$sheet]['rowCount'] + 1;
    }

    public function output(): string
    {
        if (empty($this->sheets)) {
            $this->addSheet('Лист1');
        }

        $files = [
            '[Content_Types].xml'      => $this->buildContentTypes(),
            '_rels/.rels'              => $this->buildRootRels(),
            'docProps/app.xml'         => $this->buildAppProps(),
            'docProps/core.xml'        => $this->buildCoreProps(),
            'xl/workbook.xml'          => $this->buildWorkbook(),
            'xl/_rels/workbook.xml.rels' => $this->buildWorkbookRels(),
            'xl/styles.xml'            => $this->buildStyles(),
        ];

        foreach ($this->sheets as $i => $sheet) {
            $files['xl/worksheets/sheet' . ($i + 1) . '.xml'] = $this->buildSheet($sheet);
        }

        return $this->buildZip($files);
    }

    private function normalizeCell(mixed $cell): array
    {
        if (is_array($cell) && isset($cell['t'])) {
            return $cell;
        }
        if ($cell === null || $cell === '') {
            return self::blank();
        }
        if (is_int($cell) || is_float($cell)) {
            return ['t' => 'n', 'v' => $cell, 'style' => 'default'];
        }

        return self::text($cell);
    }

    private function renderCell(array $cell, string $ref): string
    {
        $styleIndex = self::STYLES[$cell['style']] ?? 0;
        $attrs = ' r="' . $ref . '"' . ($styleIndex > 0 ? ' s="' . $styleIndex . '"' : '');

        if ($cell['t'] === 'n') {
            $value = $cell['v'];
            if (!is_finite((float)$value)) {
                $value = 0;
            }
            return '<c' . $attrs . '><v>' . (is_int($value) ? $value : rtrim(rtrim(number_format((float)$value, 4, '.', ''), '0'), '.')) . '</v></c>';
        }

        $text = (string)$cell['v'];
        if ($text === '') {
            return '<c' . $attrs . '/>';
        }

        return '<c' . $attrs . ' t="inlineStr"><is><t xml:space="preserve">' . $this->esc($text) . '</t></is></c>';
    }

    private function columnLetter(int $index): string
    {
        $letter = '';
        while ($index > 0) {
            $rem = ($index - 1) % 26;
            $letter = chr(65 + $rem) . $letter;
            $index = intdiv($index - 1, 26);
        }

        return $letter;
    }

    // Excel не принимает [ ] : * ? / \ в имени листа и режет его до 31 символа
    private function sanitizeSheetName(string $name): string
    {
        $name = str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $name);
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        if ($name === '') {
            $name = 'Лист' . (count($this->sheets) + 1);
        }
        // Режем по символам, а не байтам — иначе рвётся UTF-8
        $chars = preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($chars) > 31) {
            $name = implode('', array_slice($chars, 0, 31));
        }

        return $name;
    }

    private function esc(string $value): string
    {
        // Управляющие символы недопустимы в XML 1.0
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? $value;

        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function buildContentTypes(): string
    {
        $overrides = '';
        foreach ($this->sheets as $i => $_) {
            $overrides .= '<Override PartName="/xl/worksheets/sheet' . ($i + 1) . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . $overrides
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>';
    }

    private function buildRootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';
    }

    private function buildCoreProps(): string
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
            . ' xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/"'
            . ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified>'
            . '</cp:coreProperties>';
    }

    private function buildAppProps(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"'
            . ' xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            . '<Application>Piercing Dashboard</Application>'
            . '</Properties>';
    }

    private function buildWorkbook(): string
    {
        $sheets = '';
        foreach ($this->sheets as $i => $sheet) {
            $sheets .= '<sheet name="' . $this->esc($sheet['name']) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheets . '</sheets>'
            . '</workbook>';
    }

    private function buildWorkbookRels(): string
    {
        $rels = '';
        foreach ($this->sheets as $i => $_) {
            $rels .= '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . ($i + 1) . '.xml"/>';
        }
        $rels .= '<Relationship Id="rId' . (count($this->sheets) + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    /**
     * numFmt 164 — деньги, 165 — дата.
     * Порядок xf должен совпадать с индексами в self::STYLES.
     */
    private function buildStyles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="2">'
            . '<numFmt numFmtId="164" formatCode="#,##0.00"/>'
            . '<numFmt numFmtId="165" formatCode="DD.MM.YYYY"/>'
            . '</numFmts>'
            . '<fonts count="5">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="14"/><color rgb="FF1F3864"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><i/><sz val="10"/><color rgb="FF808080"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="4">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1F3864"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDCE6F1"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left style="thin"><color rgb="FFB0B7C3"/></left><right style="thin"><color rgb="FFB0B7C3"/></right>'
            . '<top style="thin"><color rgb="FFB0B7C3"/></top><bottom style="thin"><color rgb="FFB0B7C3"/></bottom><diagonal/></border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="11">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="3" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="164" fontId="2" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
            . '<xf numFmtId="1" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="1" fontId="2" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
            . '<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private function buildSheet(array $sheet): string
    {
        $views = '<sheetViews><sheetView workbookViewId="0">';
        if ($sheet['freezeRows'] > 0) {
            $views .= '<pane ySplit="' . $sheet['freezeRows'] . '" topLeftCell="A' . ($sheet['freezeRows'] + 1)
                . '" activePane="bottomLeft" state="frozen"/>';
        }
        $views .= '</sheetView></sheetViews>';

        $cols = '';
        if (!empty($sheet['widths'])) {
            $cols = '<cols>';
            foreach ($sheet['widths'] as $i => $width) {
                $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (float)$width . '" customWidth="1"/>';
            }
            $cols .= '</cols>';
        }

        $autofilter = $sheet['autofilter']
            ? '<autoFilter ref="' . $sheet['autofilter'] . '"/>'
            : '';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $views
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . $cols
            . '<sheetData>' . implode('', $sheet['rows']) . '</sheetData>'
            . $autofilter
            . '</worksheet>';
    }

    // ============================================================
    // ZIP без ext-zip
    // ============================================================

    /**
     * @param array<string, string> $files путь в архиве => содержимое
     */
    private function buildZip(array $files): string
    {
        $useDeflate = function_exists('gzdeflate');
        $localParts = [];
        $centralParts = [];
        $offset = 0;

        // Фиксированная дата MS-DOS: 1980-01-01
        $dosTime = 0;
        $dosDate = 33;

        foreach ($files as $name => $content) {
            $crc = crc32($content);
            $uncompressed = strlen($content);

            $compressed = $useDeflate ? gzdeflate($content, 6) : false;
            if ($compressed === false || strlen($compressed) >= $uncompressed) {
                $method = 0;
                $compressed = $content;
            } else {
                $method = 8;
            }
            $compressedSize = strlen($compressed);

            $local = "PK\x03\x04"
                . pack('v', 20)          // min version
                . pack('v', 0)           // flags
                . pack('v', $method)
                . pack('v', $dosTime)
                . pack('v', $dosDate)
                . pack('V', $crc)
                . pack('V', $compressedSize)
                . pack('V', $uncompressed)
                . pack('v', strlen($name))
                . pack('v', 0)           // extra
                . $name
                . $compressed;

            $localParts[] = $local;

            $centralParts[] = "PK\x01\x02"
                . pack('v', 20)          // created by
                . pack('v', 20)          // min version
                . pack('v', 0)
                . pack('v', $method)
                . pack('v', $dosTime)
                . pack('v', $dosDate)
                . pack('V', $crc)
                . pack('V', $compressedSize)
                . pack('V', $uncompressed)
                . pack('v', strlen($name))
                . pack('v', 0)           // extra
                . pack('v', 0)           // comment
                . pack('v', 0)           // disk
                . pack('v', 0)           // internal attrs
                . pack('V', 0)           // external attrs
                . pack('V', $offset)
                . $name;

            $offset += strlen($local);
        }

        $local = implode('', $localParts);
        $central = implode('', $centralParts);
        $count = count($files);

        $eocd = "PK\x05\x06"
            . pack('v', 0)
            . pack('v', 0)
            . pack('v', $count)
            . pack('v', $count)
            . pack('V', strlen($central))
            . pack('V', strlen($local))
            . pack('v', 0);

        return $local . $central . $eocd;
    }
}
