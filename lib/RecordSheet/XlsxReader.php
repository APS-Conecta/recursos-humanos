<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\RecordSheet;

use DOMDocument;
use Generator;
use OCA\RecursosHumanos\Refused;
use XMLReader;
use ZipArchive;

/**
 * The cell values of an Excel workbook (.xlsx), read with PHP's own ZipArchive and XMLReader:
 * Estadística's XlsxReader, trimmed to what the Initial load reads (recursos-humanos#1,
 * RecordSheet: no spreadsheet library).
 *
 * A sheet is read row by row. Values only: a number is its stored text ('7.5'), a date is
 * Excel's day count, and styles, formulas and number formats are not read.
 */
final class XlsxReader {
	public const NOT_A_WORKBOOK = 'El archivo no es una planilla Excel (.xlsx).';
	private const TOO_BIG = 'La planilla es demasiado grande para leerla (más de 20 MB descomprimida).';

	/** What a workbook may inflate to: a template of 2000 people inflates to about 1 MB, so this refuses a zip bomb, not a workbook. */
	private const MAX_INFLATED = 20 * 1024 * 1024;

	/**
	 * @param array<string, string> $sheets sheet name → its part inside the zip, in workbook order
	 * @param list<string> $strings the shared strings
	 */
	private function __construct(
		private ZipArchive $zip,
		private array $sheets,
		private array $strings,
	) {
	}

	/** @throws Refused not a workbook, or one that inflates past MAX_INFLATED */
	public static function open(string $path): self {
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::RDONLY) !== true) {
			throw new Refused(self::NOT_A_WORKBOOK);
		}
		// libzip gives a part no further than the size it declares, so the sizes added up here bound
		// what part() reads; the zip:// stream does not.
		$inflated = 0;
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$inflated += (int)($zip->statIndex($i)['size'] ?? 0);
		}
		if ($inflated > self::MAX_INFLATED) {
			throw new Refused(self::TOO_BIG);
		}
		$sheets = self::sheetsOf(self::part($zip, 'xl/workbook.xml'), self::part($zip, 'xl/_rels/workbook.xml.rels'));
		return new self($zip, $sheets, $zip->locateName('xl/sharedStrings.xml') !== false ? self::sharedStrings($zip) : []);
	}

	public function has(string $sheet): bool {
		return isset($this->sheets[$sheet]);
	}

	/**
	 * The sheet's non-empty cells, row by row: row number → [column number (A = 1) → [value,
	 * whether it is a saved number]]. An error cell (#VALUE!, #REF!…) is left out, as if empty.
	 *
	 * @return Generator<int, array<int, array{string, bool}>>
	 * @throws Refused
	 */
	public function cells(string $sheet): Generator {
		$reader = self::xml($this->zip, $this->sheets[$sheet] ?? throw new Refused(self::NOT_A_WORKBOOK));
		try {
			$row = 0;
			$cells = [];
			$column = 0;
			$type = '';
			$value = null;
			while ($reader->read()) {
				if ($reader->nodeType === XMLReader::ELEMENT) {
					switch ($reader->localName) {
						case 'row':
							$row = (int)($reader->getAttribute('r') ?? $row + 1);
							$cells = [];
							$column = 0;
							break;
						case 'c':
							$reference = $reader->getAttribute('r');
							$column = $reference === null ? $column + 1 : self::column($reference);
							$type = $reader->getAttribute('t') ?? 'n';
							$value = null;
							break;
						case 'v':
						case 'is':
							// <is> is an inline string: its text is all of its runs.
							$value = $reader->readString();
							break;
					}
				} elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
					if ($reader->localName === 'c' && $value !== null && $type !== 'e') {
						$cells[$column] = [$type === 's' ? ($this->strings[(int)$value] ?? '') : $value, $type === 'n'];
					} elseif ($reader->localName === 'row' && $cells !== []) {
						yield $row => $cells;
					} elseif ($reader->localName === 'sheetData') {
						return;
					}
				}
			}
		} finally {
			$reader->close();
		}
	}

	/** 'AB12' → 28. */
	private static function column(string $reference): int {
		$column = 0;
		foreach (str_split(strtoupper((string)preg_replace('/\d+$/', '', $reference))) as $letter) {
			$column = $column * 26 + ord($letter) - 64;
		}
		return $column;
	}

	/**
	 * @return array<string, string>
	 * @throws Refused
	 */
	private static function sheetsOf(string $workbook, string $relations): array {
		$targets = [];
		foreach (self::document($relations)->getElementsByTagNameNS('*', 'Relationship') as $relation) {
			$target = $relation->getAttribute('Target');
			// A target is relative to xl/ unless it says otherwise.
			$targets[$relation->getAttribute('Id')] = str_starts_with($target, '/') ? substr($target, 1) : 'xl/' . $target;
		}
		$sheets = [];
		foreach (self::document($workbook)->getElementsByTagNameNS('*', 'sheet') as $sheet) {
			// Transitional OOXML, which Excel and LibreOffice write, or Strict.
			$id = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id')
				?: $sheet->getAttributeNS('http://purl.oclc.org/ooxml/officeDocument/relationships', 'id');
			if (isset($targets[$id])) {
				$sheets[$sheet->getAttribute('name')] = $targets[$id];
			}
		}
		return $sheets;
	}

	/**
	 * Each <si> is one string: its text, or the text of its runs. Phonetic guides (<rPh>) are not
	 * part of the text.
	 *
	 * @return list<string>
	 * @throws Refused
	 */
	private static function sharedStrings(ZipArchive $zip): array {
		$reader = self::xml($zip, 'xl/sharedStrings.xml');
		$strings = [];
		$current = null;
		$phonetic = 0;
		try {
			while ($reader->read()) {
				if ($reader->nodeType === XMLReader::ELEMENT) {
					if ($reader->localName === 'si') {
						if ($reader->isEmptyElement) {
							$strings[] = '';
						} else {
							$current = '';
						}
					} elseif ($reader->localName === 'rPh' && !$reader->isEmptyElement) {
						$phonetic++;
					} elseif ($reader->localName === 't' && $current !== null && $phonetic === 0) {
						$current .= $reader->readString();
					}
				} elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
					if ($reader->localName === 'si') {
						$strings[] = (string)$current;
						$current = null;
					} elseif ($reader->localName === 'rPh') {
						$phonetic--;
					}
				}
			}
		} finally {
			$reader->close();
		}
		return $strings;
	}

	/**
	 * A part of the zip, whole. One cut short at its declared size is refused here: XMLReader closes
	 * its open elements as if it had ended.
	 *
	 * @throws Refused
	 */
	private static function part(ZipArchive $zip, string $name): string {
		$part = (string)$zip->getFromName($name);
		$parser = xml_parser_create();
		// In pieces: libxml refuses more than 10 MB at once.
		foreach ([...str_split($part, 1024 * 1024), ''] as $piece) {
			if (xml_parse($parser, $piece, $piece === '') !== 1) {
				throw new Refused(self::NOT_A_WORKBOOK);
			}
		}
		return $part;
	}

	/**
	 * A part of the zip, to read node by node. No network, and entities are left as they are (no
	 * LIBXML_NOENT), so a hostile workbook cannot reach anything.
	 *
	 * @throws Refused
	 */
	private static function xml(ZipArchive $zip, string $part): XMLReader {
		$reader = new XMLReader();
		if ($reader->XML(self::part($zip, $part), null, LIBXML_NONET | LIBXML_COMPACT) !== true) {
			throw new Refused(self::NOT_A_WORKBOOK);
		}
		return $reader;
	}

	/** @throws Refused */
	private static function document(string $xml): DOMDocument {
		$document = new DOMDocument();
		if (@$document->loadXML($xml, LIBXML_NONET) !== true) {
			throw new Refused(self::NOT_A_WORKBOOK);
		}
		return $document;
	}
}
