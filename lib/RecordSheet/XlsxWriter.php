<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\RecordSheet;

use RuntimeException;
use ZipArchive;

/**
 * A small Excel workbook (.xlsx) written with PHP's own ZipArchive (recursos-humanos#1,
 * RecordSheet: no spreadsheet library), as XlsxReader reads it back: text as inline strings,
 * the first row in bold, and each sheet's column widths, date columns and data validations,
 * which is how a dropdown refuses other values.
 *
 * @psalm-type XlsxValidation = array{range: string, type: 'list'|'date'|'whole'|'decimal', operator?: string, formula: string, error: string}
 * @psalm-type XlsxSheet = array{rows: list<list<string|int|float|null>>, widths: list<int>, dates?: list<int>, validations?: list<XlsxValidation>}
 */
final class XlsxWriter {
	private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
	private const RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006/relationships';
	private const TYPES = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
	/** The styles' indexes in styles.xml: the first row's bold, and a day. */
	private const BOLD = 1;
	private const DAY = 2;
	/** Excel's day count of 1 January 1970. */
	public const UNIX_DAY = 25569;

	/**
	 * Writes the sheets, in order, to $path.
	 *
	 * @param array<string, XlsxSheet> $sheets by name
	 */
	public static function write(string $path, array $sheets): void {
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
			throw new RuntimeException('The workbook could not be written.');
		}
		$entries = '';
		$relations = '';
		$overrides = '';
		$n = 0;
		foreach ($sheets as $name => $sheet) {
			$n++;
			$zip->addFromString("xl/worksheets/sheet$n.xml", self::sheet($sheet));
			$entries .= sprintf('<sheet name="%s" sheetId="%d" r:id="rId%d"/>', self::text($name), $n, $n);
			$relations .= sprintf('<Relationship Id="rId%d" Type="%s/worksheet" Target="worksheets/sheet%d.xml"/>', $n, self::RELATIONSHIPS, $n);
			$overrides .= sprintf('<Override PartName="/xl/worksheets/sheet%d.xml" ContentType="%s.worksheet+xml"/>', $n, self::TYPES);
		}
		$zip->addFromString('[Content_Types].xml', self::xml('<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
			. '<Default Extension="xml" ContentType="application/xml"/>'
			. '<Override PartName="/xl/workbook.xml" ContentType="' . self::TYPES . '.sheet.main+xml"/>'
			. '<Override PartName="/xl/styles.xml" ContentType="' . self::TYPES . '.styles+xml"/>' . $overrides . '</Types>'));
		$zip->addFromString('_rels/.rels', self::xml('<Relationships xmlns="' . self::PACKAGE . '">'
			. '<Relationship Id="rId1" Type="' . self::RELATIONSHIPS . '/officeDocument" Target="xl/workbook.xml"/></Relationships>'));
		$zip->addFromString('xl/workbook.xml', self::xml('<workbook xmlns="' . self::MAIN . '" xmlns:r="' . self::RELATIONSHIPS . '"><sheets>' . $entries . '</sheets></workbook>'));
		$zip->addFromString('xl/_rels/workbook.xml.rels', self::xml('<Relationships xmlns="' . self::PACKAGE . '">' . $relations
			. '<Relationship Id="rIdStyles" Type="' . self::RELATIONSHIPS . '/styles" Target="styles.xml"/></Relationships>'));
		$zip->addFromString('xl/styles.xml', self::xml('<styleSheet xmlns="' . self::MAIN . '">'
			. '<fonts count="2"><font><sz val="11"/></font><font><b/><sz val="11"/></font></fonts>'
			. '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
			. '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
			. '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			. '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
			. '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
			. '<xf numFmtId="14" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
			. '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>'));
		if (!$zip->close()) {
			throw new RuntimeException('The workbook could not be written.');
		}
	}

	/** A day, YYYY-MM-DD, as Excel saves a date cell: its count of days since 30 December 1899. */
	public static function serial(string $day): int {
		return intdiv((int)strtotime("$day UTC"), 86400) + self::UNIX_DAY;
	}

	/** 1 → A, 28 → AB. */
	public static function column(int $number): string {
		$letters = '';
		for (; $number > 0; $number = intdiv($number - 1, 26)) {
			$letters = chr(65 + ($number - 1) % 26) . $letters;
		}
		return $letters;
	}

	/** @param XlsxSheet $sheet */
	private static function sheet(array $sheet): string {
		$dates = $sheet['dates'] ?? [];
		$columns = '';
		foreach ($sheet['widths'] as $i => $width) {
			$columns .= sprintf('<col min="%1$d" max="%1$d" width="%2$d" customWidth="1"%3$s/>', $i + 1, $width,
				in_array($i + 1, $dates, true) ? ' style="' . self::DAY . '"' : '');
		}
		$rows = '';
		foreach ($sheet['rows'] as $r => $row) {
			$cells = '';
			foreach ($row as $c => $value) {
				$reference = self::column($c + 1) . ($r + 1);
				$style = $r === 0 ? ' s="' . self::BOLD . '"' : '';
				$cells .= match (true) {
					$value === null || $value === '' => '',
					is_string($value) => sprintf('<c r="%s" t="inlineStr"%s><is><t xml:space="preserve">%s</t></is></c>', $reference, $style, self::text($value)),
					default => sprintf('<c r="%s"%s><v>%s</v></c>', $reference, $style, $value),
				};
			}
			$rows .= sprintf('<row r="%d">%s</row>', $r + 1, $cells);
		}
		$validations = '';
		foreach ($sheet['validations'] ?? [] as $validation) {
			$validations .= sprintf('<dataValidation type="%s"%s allowBlank="1" showErrorMessage="1" errorStyle="stop" errorTitle="Valor no permitido" error="%s" sqref="%s"><formula1>%s</formula1></dataValidation>',
				$validation['type'], isset($validation['operator']) ? ' operator="' . $validation['operator'] . '"' : '',
				self::text($validation['error']), $validation['range'], self::text($validation['formula']));
		}
		return self::xml('<worksheet xmlns="' . self::MAIN . '" xmlns:r="' . self::RELATIONSHIPS . '">'
			. ($columns === '' ? '' : "<cols>$columns</cols>") . "<sheetData>$rows</sheetData>"
			. ($validations === '' ? '' : sprintf('<dataValidations count="%d">%s</dataValidations>', count($sheet['validations'] ?? []), $validations))
			. '</worksheet>');
	}

	private static function xml(string $body): string {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . $body;
	}

	private static function text(string $value): string {
		return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
	}
}
