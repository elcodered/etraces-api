<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;
use XMLWriter;
use ZipArchive;

class FranchiseReportWorkbook
{
    /**
     * @param  iterable<array{id: int, application_date: string, route: string, applicant: string, operational_units: int}>  $rows
     * @param  array{applications: int, operational_units: int, cooperatives: int}  $totals
     * @param  array<string, mixed>  $filters
     */
    public function create(iterable $rows, array $totals, array $filters): string
    {
        $path = tempnam(sys_get_temp_dir(), 'etraces-report-');
        $sheet = tempnam(sys_get_temp_dir(), 'etraces-sheet-');
        if ($path === false || $sheet === false) {
            if ($path !== false) {
                @unlink($path);
            }
            if ($sheet !== false) {
                @unlink($sheet);
            }
            throw new RuntimeException('Unable to create the report file.');
        }
        $zip = new ZipArchive;
        try {
            $xml = new XMLWriter;
            if (! $xml->openUri($sheet)) {
                throw new RuntimeException('Unable to write the report worksheet.');
            }
            $xml->startDocument('1.0', 'UTF-8');
            $xml->startElement('worksheet');
            $xml->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $xml->startElement('sheetViews');
            $xml->startElement('sheetView');
            $xml->writeAttribute('workbookViewId', '0');
            $xml->startElement('pane');
            foreach (['ySplit' => '5', 'topLeftCell' => 'A6', 'activePane' => 'bottomLeft', 'state' => 'frozen'] as $key => $value) {
                $xml->writeAttribute($key, $value);
            }
            $xml->endElement();
            $xml->endElement();
            $xml->endElement();
            $xml->startElement('cols');
            foreach ([25, 65, 45, 32, 25, 25, 25, 25] as $index => $width) {
                $xml->startElement('col');
                foreach (['min' => $index + 1, 'max' => $index + 1, 'width' => $width, 'customWidth' => 1] as $key => $value) {
                    $xml->writeAttribute($key, (string) $value);
                }
                $xml->endElement();
            }
            $xml->endElement();
            $xml->startElement('sheetData');
            $type = $filters['report_type'] ?? 'franchise';
            $title = match ($type) {
                'special_permit' => 'Approved Special Permit Report',
                'inspection' => 'Passed Inspection Report',
                default => 'Approved Franchise Application Report',
            };
            $this->writeRow($xml, 1, [$title]);
            $criteria = 'Dates (Philippine time): '.($filters['date_from'] ?? 'All').' to '.($filters['date_to'] ?? 'All')
                .' | Route: '.($filters['route_code'] ?? 'All').' | Status: '.($type === 'inspection' ? 'Inspected - Pass' : 'Approved')
                .' | Application type: '.($type === 'franchise' ? ($filters['application_type'] ?? 'All franchise applications') : $type);
            $this->writeRow($xml, 2, [$criteria]);
            $this->writeRow($xml, 3, ['Approved franchise / special permit units only; passed inspections count one unit per booking. Counts are not unique active fleet totals.']);
            $this->writeRow($xml, 5, [$type === 'inspection' ? 'Inspection Date' : ($type === 'special_permit' ? 'Special Permit Application Date' : 'Franchise Application Date'), 'Route code and name applied', 'Coop / Applicant', 'Number of Operational Units', 'Submitted at (Philippine time)', 'Completed at (Philippine time)', 'Turnaround time', 'Turnaround (hours)'], 1);
            $index = 6;
            foreach ($rows as $row) {
                $date = (int) (CarbonImmutable::parse($row['application_date'], 'UTC')->timestamp / 86400) + 25569;
                $submitted = $this->excelDateTime($row['submitted_at']);
                $completed = $row['completed_at'] ? $this->excelDateTime($row['completed_at']) : 'Not recorded';
                $this->writeRow($xml, $index++, [$date, $row['route'], $row['applicant'], $row['operational_units'], $submitted, $completed, $row['turnaround'], $row['turnaround_hours'] ?? 'Not recorded'], 0, true);
                if ($index % 250 === 0) {
                    $xml->flush();
                }
            }
            $lastDataRow = max(5, $index - 1);
            $this->writeRow($xml, $index, ['TOTAL', '', '', $totals['operational_units']], 1);
            $this->writeRow($xml, $index + 3, ['Turnaround is elapsed calendar time from submission to completion, including weekends and waiting time. Missing completion timestamps are not estimated.']);
            $this->writeRow($xml, $index + 2, [($type === 'inspection' ? 'Passed inspections: ' : 'Approved applications: ').$totals['applications'].' | Cooperatives / Applicants: '.$totals['cooperatives']]);
            $xml->endElement();
            $xml->startElement('autoFilter');
            $xml->writeAttribute('ref', 'A5:H'.$lastDataRow);
            $xml->endElement();
            $xml->startElement('mergeCells');
            $xml->writeAttribute('count', '3');
            foreach (['A1:H1', 'A2:H2', 'A3:H3'] as $range) {
                $xml->startElement('mergeCell');
                $xml->writeAttribute('ref', $range);
                $xml->endElement();
            }
            $xml->endElement();
            $xml->endElement();
            $xml->endDocument();
            $xml->flush();
            unset($xml);
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Unable to package the report workbook.');
            }
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Report Records" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
            $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="2"><numFmt numFmtId="164" formatCode="yyyy-mm-dd"/><numFmt numFmtId="165" formatCode="yyyy-mm-dd hh:mm:ss"/></numFmts><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1D609E"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
            $zip->addFile($sheet, 'xl/worksheets/sheet1.xml');
            if (! $zip->close()) {
                throw new RuntimeException('Unable to finish the report workbook.');
            }

            return $path;
        } catch (Throwable $exception) {
            unset($zip);
            @unlink($path);
            throw $exception;
        } finally {
            @unlink($sheet);
        }
    }

    private function excelDateTime(string $value): float
    {
        $date = CarbonImmutable::parse($value)->setTimezone('Asia/Manila');

        return ($date->timestamp + $date->offset) / 86400 + 25569;
    }

    /** @param array<int, string|int|float> $values */
    private function writeRow(XMLWriter $xml, int $row, array $values, int $style = 0, bool $date = false): void
    {
        $xml->startElement('row');
        $xml->writeAttribute('r', (string) $row);
        foreach ($values as $index => $value) {
            $xml->startElement('c');
            $xml->writeAttribute('r', chr(65 + $index).$row);
            $xml->writeAttribute('s', (string) ($date && $index === 0 ? 2 : ($date && in_array($index, [4, 5], true) && is_float($value) ? 3 : $style)));
            $xml->writeAttribute('t', (is_int($value) || is_float($value)) ? 'n' : 'inlineStr');
            if ((is_int($value) || is_float($value))) {
                $xml->writeElement('v', (string) $value);
            } else {
                $xml->startElement('is');
                $xml->startElement('t');
                $xml->writeAttribute('xml:space', 'preserve');
                $xml->text(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value));
                $xml->endElement();
                $xml->endElement();
            }
            $xml->endElement();
        }
        $xml->endElement();
    }
}
