<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use ZipArchive;

/**
 * The Initial load's workbooks as a spreadsheet program reads and fills them, with ZipArchive and
 * DOM (recursos-humanos#19): a filled text cell is a shared string, the form Excel and LibreOffice
 * save. Each workbook a class writes is removed when it ends.
 */
trait Workbooks {
	private const TEMPLATE = self::APP . '/initial-load/template';
	private const LOAD = self::APP . '/initial-load';
	private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
	private const RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	private const SHEET = 'Personas';
	private const ACCOUNT = 'Cuenta';
	private const ANNUAL_LEAVE = 'Saldo Feriado legal';
	/** The column of the previous period's Annual leave, by its year. */
	private const ACCUMULATED = 'Saldo Feriado legal %d';

	/** @var list<string> the workbooks this class wrote */
	private static array $files = [];

	/** $bytes in a file of this class's, removed when it ends. */
	private static function saved(string $bytes): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'rh-load-');
		file_put_contents($path, $bytes);
		self::$files[] = $path;
		return $path;
	}

	/**
	 * An Initial load row of $year: four years of service, 15 días hábiles of Annual leave that year and 6,5 left of the year before.
	 *
	 * @return array{string, array<string, string|int|float>}
	 */
	private static function fourYearsRow(string $uid, string $rut, int $year): array {
		return [$uid, ['RUT' => $rut, 'Nombres' => 'Carla', 'Apellidos' => 'Fuentes Lagos', 'Fecha de ingreso' => self::serial(($year - 4) . '-03-04'),
			'Régimen' => 'Estatuto APS', self::ANNUAL_LEAVE => 15, sprintf(self::ACCUMULATED, $year - 1) => 6.5]];
	}

	/** A day as Excel saves a date cell: the days since 30 December 1899. */
	private static function serial(string $day): int {
		return intdiv((new DateTimeImmutable($day, new DateTimeZone('UTC')))->getTimestamp(), 86400) + 25569;
	}

	/** @return array<int, array<string, string>> the sheet's cells: row number → column letters → value */
	private static function cells(string $path, string $sheet): array {
		$zip = self::zip($path);
		$strings = self::strings($zip);
		$xml = self::xml((string)$zip->getFromName(self::part($zip, $sheet)));
		$zip->close();
		$cells = [];
		foreach ($xml->getElementsByTagNameNS(self::MAIN, 'c') as $cell) {
			preg_match('/^([A-Z]+)(\d+)$/', $cell->getAttribute('r'), $reference);
			$cells[(int)$reference[2]][$reference[1]] = $cell->getAttribute('t') === 's' ? $strings[(int)$cell->textContent] : $cell->textContent;
		}
		ksort($cells);
		return $cells;
	}

	/**
	 * Types each row's values into «Personas» under their headers, as a person does in a
	 * spreadsheet program: on the account's template row, or on a new row below for an account
	 * the template does not list or one already typed here.
	 *
	 * @param list<array{string, array<string, string|int|float>}> $rows each account and its values by header
	 */
	private static function fill(string $path, array $rows): void {
		$columns = array_flip(self::cells($path, self::SHEET)[1]);
		$zip = self::zip($path);
		$part = self::part($zip, self::SHEET);
		$sheet = self::xml((string)$zip->getFromName($part));
		$strings = self::strings($zip);
		$hadStrings = $zip->locateName('xl/sharedStrings.xml') !== false;

		$data = $sheet->getElementsByTagNameNS(self::MAIN, 'sheetData')->item(0);
		$byAccount = [];
		$last = 0;
		foreach ($data->getElementsByTagNameNS(self::MAIN, 'row') as $row) {
			$last = max($last, (int)$row->getAttribute('r'));
			$first = $row->getElementsByTagNameNS(self::MAIN, 'c')->item(0);
			if ($first !== null && $first->getAttribute('r') === $columns[self::ACCOUNT] . $row->getAttribute('r')) {
				$byAccount[$first->getAttribute('t') === 's' ? $strings[(int)$first->textContent] : $first->textContent] = $row;
			}
		}

		$typed = [];
		foreach ($rows as [$account, $values]) {
			$row = isset($typed[$account]) ? null : ($byAccount[$account] ?? null);
			if ($row === null) {
				$row = $sheet->createElementNS(self::MAIN, 'row');
				$row->setAttribute('r', (string)++$last);
				$data->appendChild($row);
				$values = [self::ACCOUNT => $account] + $values;
			}
			$typed[$account] = true;
			foreach ($values as $header => $value) {
				$reference = $columns[$header] . $row->getAttribute('r');
				$cell = $sheet->createElementNS(self::MAIN, 'c');
				$cell->setAttribute('r', $reference);
				if (is_string($value)) {
					$cell->setAttribute('t', 's');
					$strings[] = $value;
					$value = count($strings) - 1;
				}
				$cell->appendChild($sheet->createElementNS(self::MAIN, 'v', (string)$value));
				foreach ($row->getElementsByTagNameNS(self::MAIN, 'c') as $old) {
					if ($old->getAttribute('r') === $reference) {
						$row->removeChild($old);
						break;
					}
				}
				$row->appendChild($cell);
			}
			$sorted = iterator_to_array($row->getElementsByTagNameNS(self::MAIN, 'c'));
			usort($sorted, static fn (DOMElement $a, DOMElement $b): int => strlen($a->getAttribute('r')) <=> strlen($b->getAttribute('r')) ?: strcmp($a->getAttribute('r'), $b->getAttribute('r')));
			foreach ($sorted as $cell) {
				$row->appendChild($cell);
			}
		}

		$zip->addFromString($part, (string)$sheet->saveXML());
		$shared = new DOMDocument();
		$root = $shared->appendChild($shared->createElementNS(self::MAIN, 'sst'));
		foreach ($strings as $string) {
			$root->appendChild($shared->createElementNS(self::MAIN, 'si'))->appendChild($shared->createElementNS(self::MAIN, 't'))->appendChild($shared->createTextNode($string));
		}
		$zip->addFromString('xl/sharedStrings.xml', (string)$shared->saveXML());
		if (!$hadStrings) {
			$types = (string)$zip->getFromName('[Content_Types].xml');
			$zip->addFromString('[Content_Types].xml', str_replace('</Types>', '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>', $types));
			$relations = (string)$zip->getFromName('xl/_rels/workbook.xml.rels');
			$zip->addFromString('xl/_rels/workbook.xml.rels', str_replace('</Relationships>', '<Relationship Id="rIdStrings" Type="' . self::RELATIONSHIPS . '/sharedStrings" Target="sharedStrings.xml"/></Relationships>', $relations));
		}
		$zip->close();
	}

	/** @return list<string> the workbook's shared strings */
	private static function strings(ZipArchive $zip): array {
		$shared = $zip->getFromName('xl/sharedStrings.xml');
		if ($shared === false) {
			return [];
		}
		return array_map(static fn (DOMElement $string): string => $string->textContent, iterator_to_array(self::xml($shared)->getElementsByTagNameNS(self::MAIN, 'si')));
	}

	/** The zip part that holds the sheet, through the workbook and its relationships. */
	private static function part(ZipArchive $zip, string $sheet): string {
		$targets = [];
		foreach (self::xml((string)$zip->getFromName('xl/_rels/workbook.xml.rels'))->getElementsByTagName('Relationship') as $relation) {
			$targets[$relation->getAttribute('Id')] = 'xl/' . ltrim($relation->getAttribute('Target'), '/');
		}
		foreach (self::xml((string)$zip->getFromName('xl/workbook.xml'))->getElementsByTagNameNS(self::MAIN, 'sheet') as $entry) {
			if ($entry->getAttribute('name') === $sheet) {
				return $targets[$entry->getAttributeNS(self::RELATIONSHIPS, 'id')];
			}
		}
		self::fail("the workbook has no sheet «{$sheet}»");
	}

	private static function zip(string $path): ZipArchive {
		$zip = new ZipArchive();
		self::assertTrue($zip->open($path), 'the download is a zip, as every .xlsx is');
		return $zip;
	}

	private static function xml(string $text): DOMDocument {
		$document = new DOMDocument();
		self::assertTrue($document->loadXML($text));
		return $document;
	}

	public static function tearDownAfterClass(): void {
		array_map('unlink', self::$files);
		self::$files = [];
		parent::tearDownAfterClass();
	}
}
