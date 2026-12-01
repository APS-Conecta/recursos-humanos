<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * The Receipt (recursos-humanos#21): registering a Request renders its PDF, which the Request
 * offers to everyone who reads it («Comprobante») and the restricted folder holds as «Comprobante
 * folio N.pdf», read back over WebDAV as Files reaches it. Its text is read out of the PDF as a
 * PDF reader extracts it (self::text()).
 *
 * The folder is made here as the suite's Provisionador makes it, and the establishment's name is
 * the operator's, set through occ.
 */
class ReceiptsTest extends SeamTestCase {
	private const DIRECTOR = 'role-director-cesfam';
	private const SUBDIRECTOR = 'role-subdirector-jefe-tecnico';
	private const ESTABLISHMENT = 'CESFAM Las Araucarias';
	private const CARGO = 'Técnico/a en enfermería';

	private static string $officer;
	private static string $folder;
	private static string $cargo;
	private static int $year;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, 'role-recursos-humanos');
		self::$year = self::thisYear();
		self::$folder = trim(self::occ('groupfolders:create', self::FOLDER));
		// An administrator's pick of the Overview groups gives HR the folder, as the app keeps it.
		$admin = self::person();
		self::joins($admin, 'admin');
		self::assertSame(200, self::ocs($admin, 'POST', self::APP . '/settings/overview-groups', ['groups' => []])['status']);
		self::$cargo = 'role-receipt-' . bin2hex(random_bytes(4));
		self::occ('group:add', '--display-name', self::CARGO, self::$cargo);
		self::occ('config:app:set', 'recursos_humanos', 'establishment', '--value', self::ESTABLISHMENT);
		$recorded = self::ocs(self::$officer, 'POST', self::APP . '/settings/delegation', ['number' => '4321', 'date' => self::$year . '-01-01']);
		self::assertSame(201, $recorded['status'], json_encode($recorded['data']));
	}

	public static function tearDownAfterClass(): void {
		self::occ('groupfolders:delete', '--force', self::$folder);
		self::occ('group:delete', self::$cargo);
		self::occ('config:app:delete', 'recursos_humanos', 'establishment');
		parent::tearDownAfterClass();
	}

	public function testRegisteringFilesTheReceiptWhichTheRequestOffersWithItsDaysTheTrailTheDelegationAndTheSignatureLines(): void {
		$jefatura = self::person();
		$staff = self::person();
		$rut = self::completes(self::$officer, $staff, ['jefatura' => $jefatura]);
		self::joins($staff, self::$cargo);
		// Next year's days, as `occ recursos_humanos:grants` writes them on 1 January, so the dates are ahead on any day this runs.
		$next = self::$year + 1;
		self::occ('recursos_humanos:grants', "--date=$next-01-01");
		// A Friday to the Monday after it: the weekend between is skipped.
		$friday = self::march(1, 4, $next);
		$monday = self::march(2, 0, $next);

		$id = self::approvedAndRegistered(self::$officer, $jefatura, $staff, 'administrativeDay', $friday, $monday);

		$folio = self::ocs($staff, 'GET', self::APP . "/requests/$id")['data']['request']['folio'];
		$download = self::download($staff, self::APP . "/requests/$id/receipt");
		self::assertSame([200, 'application/pdf'], [$download['status'], $download['type']]);
		self::assertStringStartsWith('%PDF-', $download['body']);
		$text = self::text($download['body']);
		// A March day as the Receipt writes it: «9 de marzo de 2027».
		$written = static fn (string $day): string => sprintf('%d de marzo de %s', (int)substr($day, 8), substr($day, 0, 4));
		foreach ([
			self::ESTABLISHMENT, 'Comprobante de permiso', "Folio $folio",
			'Nombre Valentina Paz Soto Ibarra', "RUT $rut", 'Cargo ' . self::CARGO,
			'Tipo de permiso Días administrativos',
			sprintf('Fechas Del %d al %s', (int)substr($friday, 8), $written($monday)),
			'Días contados 2 días hábiles',
			sprintf('No se cuentan %s (fin de semana), %s (fin de semana)', $written(self::march(1, 5, $next)), $written(self::march(1, 6, $next))),
			// Ley 19.378 art. 59 grants six Administrative days a year: the two registered leave four.
			"Saldo después del registro $next: 4 días hábiles",
			"Pidió · $staff", "Aprobó por delegación del Director/a · $jefatura",
			sprintf('Resolución exenta N° 4321 del 1 de enero de %d', self::$year), 'Registró · ' . self::$officer,
			'Funcionario/a Valentina Paz Soto Ibarra', 'Jefatura directa', 'Director/a',
		] as $line) {
			self::assertStringContainsString($line, $text);
		}
		self::assertStringNotContainsString('Ingresada por', $text, 'the person asked it themselves');
		self::assertStringNotContainsString('Ingresada después', $text, 'the person asked it ahead of time');
		self::assertSame(200, self::download($jefatura, self::APP . "/requests/$id/receipt")['status'], 'the Jefatura reads it too');

		self::assertSame(207, self::opens(self::$officer));
		$filed = self::dav(self::$officer, 'GET', self::FOLDER . "/Comprobante folio $folio.pdf");
		self::assertSame([200, $download['body']], [$filed['status'], $filed['body']], 'the restricted folder holds the same Receipt');
	}

	public function testTheReceiptOfARequestHrEnteredAfterItsDaysSaysWhoEnteredItAndIngresadaDespues(): void {
		$jefatura = self::person();
		$staff = self::person();
		$rut = self::completes(self::$officer, $staff, ['jefatura' => $jefatura]);
		$entered = self::sends(self::$officer, ['leaveType' => 'bereavement', 'relationship' => 'child', 'from' => (self::$year - 1) . '-03-02', 'rut' => $rut]);
		self::assertSame(201, $entered['status'], json_encode($entered['data']));
		$id = $entered['data']['request']['id'];
		self::assertSame(201, self::ocs($jefatura, 'POST', self::APP . "/requests/$id/approval")['status']);

		self::assertSame(201, self::ocs(self::$officer, 'POST', self::APP . "/requests/$id/registration")['status']);

		$text = self::receipt($staff, $id);
		self::assertStringContainsString(sprintf('Ingresada por %s en nombre de %s', self::$officer, $staff), $text);
		self::assertStringContainsString('Ingresada después', $text);
	}

	public function testAStandInsApprovalReadsComoSubroganteDeTheJefatura(): void {
		$jefatura = self::person();
		$jefaturaRut = self::completes(self::$officer, $jefatura);
		$standIn = self::person();
		self::completes(self::$officer, $standIn, ['jefatura' => $jefatura]);
		$staff = self::person();
		self::completes(self::$officer, $staff, ['jefatura' => $jefatura]);
		self::assertSame(201, self::names(self::$officer, $jefaturaRut, ['standIn' => $standIn, 'from' => self::today(), 'to' => self::$year . '-12-31'])['status']);

		$id = self::approvedAndRegistered(self::$officer, $standIn, $staff, 'administrativeDay', self::march(1, 0), self::march(1, 0));

		self::assertStringContainsString("Aprobó como subrogante de $jefatura · $standIn", self::receipt($staff, $id));
	}

	public function testTheSubdirectorsApprovalInPlaceOfAnAbsentDirectorReadsS(): void {
		$director = $this->inCargo(self::DIRECTOR);
		$directorRut = self::completes(self::$officer, $director);
		$subdirector = $this->inCargo(self::SUBDIRECTOR);
		self::completes(self::$officer, $subdirector);
		// Without a Jefatura, the Director decides; a Sick leave over today makes the Director absent.
		$staff = self::staff(self::$officer);
		self::assertSame(201, self::recordsSickLeave(self::$officer, ['rut' => $directorRut, 'from' => self::today(), 'to' => self::today()])['status']);

		$id = self::approvedAndRegistered(self::$officer, $subdirector, $staff, 'administrativeDay', self::march(1, 1), self::march(1, 1));

		self::assertStringContainsString("Aprobó como Director/a (S) · $subdirector", self::receipt($staff, $id));
	}

	public function testTheDirectorsReceiptPrintsTheOutsideDocumentsNumberAndDate(): void {
		$director = $this->inCargo(self::DIRECTOR);
		self::completes(self::$officer, $director);
		$id = self::asks($director, 'administrativeDay', self::march(1, 2), self::march(1, 2))['data']['request']['id'];

		$registered = self::ocs(self::$officer, 'POST', self::APP . "/requests/$id/outside-registration",
			['documentNumber' => 'Decreto 88', 'documentDate' => self::$year . '-01-01']);

		self::assertSame(201, $registered['status'], json_encode($registered['data']));
		self::assertStringContainsString(sprintf('Documento externo N° Decreto 88 del 1 de enero de %d', self::$year), self::receipt($director, $id));
	}

	public function testOnlyARegisteredRequestHasAReceiptAndOnlyWhoReadsTheRequestDownloadsIt(): void {
		$jefatura = self::person();
		$staff = self::person();
		self::completes(self::$officer, $staff, ['jefatura' => $jefatura]);
		$outsider = self::person();
		$approved = self::approved($jefatura, $staff, 'administrativeDay', self::march(2, 0), self::march(2, 0));
		$registered = self::approvedAndRegistered(self::$officer, $jefatura, $staff, 'administrativeDay', self::march(2, 1), self::march(2, 1));
		$receipt = static fn (string $viewer, int $id): array => self::answer(self::ocs($viewer, 'GET', self::APP . "/requests/$id/receipt"));
		$noRequest = [404, ['message' => 'No encontramos esa solicitud.']];

		self::assertSame([404, ['message' => 'Esta solicitud no tiene comprobante: lo tiene cada solicitud registrada.']], $receipt($staff, $approved));
		self::assertSame($noRequest, $receipt($outsider, $registered), 'not theirs to read');
		self::assertSame($noRequest, $receipt($staff, 999_999_999));
		self::assertSame(404, self::ocs($staff, 'GET', self::APP . '/requests/folio/receipt')['status'], 'a Request is addressed by its id alone');
		self::assertSame(200, self::download(self::$officer, self::APP . "/requests/$registered/receipt")['status'], 'HR reads every Request');
	}

	/** The text of the Request's Receipt as $viewer downloads it. */
	private static function receipt(string $viewer, int $id): string {
		$download = self::download($viewer, self::APP . "/requests/$id/receipt");
		self::assertSame(200, $download['status'], $download['body']);
		return self::text($download['body']);
	}

	/**
	 * The text a PDF reader extracts from dompdf's PDF: each run of text in its streams, compressed
	 * or not, which the embedded fonts write in UTF-16BE between parentheses, in the order it is
	 * drawn, joined by one space, so a line the page wrapped reads whole.
	 */
	private static function text(string $pdf): string {
		preg_match_all('/<<([^<>]*\/Length (\d+)[^<>]*)>>\s*stream\r?\n/', $pdf, $streams, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
		$runs = [];
		foreach ($streams as [$opening, [$dictionary], [$length]]) {
			// A stream's bytes are as many as its dictionary's /Length says: compressed ones may end in a line break.
			$stream = substr($pdf, $opening[1] + strlen($opening[0]), (int)$length);
			$content = str_contains($dictionary, '/FlateDecode') ? (string)gzuncompress($stream) : $stream;
			preg_match_all('/\[\(((?:\\\\.|[^\\\\)])*)\)\] TJ/s', $content, $found);
			foreach ($found[1] as $run) {
				$runs[] = mb_convert_encoding(stripcslashes($run), 'UTF-8', 'UTF-16BE');
			}
		}
		return (string)preg_replace('/\s+/u', ' ', implode(' ', $runs));
	}
}
