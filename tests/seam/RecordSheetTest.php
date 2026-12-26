<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * The Record sheet and the restricted folder (recursos-humanos#20): after a change the app
 * rewrites «Planilla de respaldo.xlsx», with its sheets Saldos, Solicitudes, Movimientos and
 * Totales, in the team folder at Unidades/Recursos Humanos, which the app grants to HR's cargo group
 * and the Overview groups, leaving every other group's grant as it is; a corrected copy comes back
 * through the Initial load's checked upload.
 *
 * The folder is made here as the suite's Provisionador makes it, and the sheet is read over
 * WebDAV, as Files reaches it, and as a spreadsheet program reads and fills it (Workbooks).
 */
class RecordSheetTest extends SeamTestCase {
	use Workbooks {
		tearDownAfterClass as removeWorkbooks;
	}

	private const FILE = self::FOLDER . '/Planilla de respaldo.xlsx';
	private const HR = 'role-recursos-humanos';
	private const PREVIEW = self::APP . '/record-sheet/preview';
	private const CORRECTION = self::APP . '/record-sheet';
	private const BALANCES = 'Saldos';
	/** What a group may do in a team folder: everything (31), all but share (15), or read alone (1). */
	private const EVERYTHING = 31;
	private const MANAGE = 15;
	/** The permissions Team folders' occ names for MANAGE. */
	private const MANAGING = ['read', 'write', 'delete'];
	private const READ = 1;

	private static string $officer;
	private static string $admin;
	private static string $folder;

	public static function setUpBeforeClass(): void {
		self::$officer = self::person();
		self::joins(self::$officer, self::HR);
		self::$admin = self::administrator();
		self::$folder = self::restrictedFolder();
	}

	public static function tearDownAfterClass(): void {
		self::removeFolder(self::$folder);
		self::removeWorkbooks();
	}

	public function testARegistrationReachesTheRecordSheetWithinAMinuteInItsFourSheets(): void {
		$director = self::person();
		self::joins($director, 'role-director-cesfam');
		$staff = self::person();
		self::completes(self::$officer, $staff);
		$name = self::renames($staff, 'Ana Pérez');
		$day = self::march(2, 1);

		// Without a Jefatura, the Director decides.
		$id = (string)self::approvedAndRegistered(self::$officer, $director, $staff, 'administrativeDay', $day, $day);

		$path = self::sheetOnce(static fn (string $path): bool => (self::byColumn($path, 'Solicitudes', 'Solicitud')[$id]['Estado'] ?? null) === 'Registrada');
		self::assertSame([self::BALANCES, 'Solicitudes', 'Movimientos', 'Totales'], self::sheets($path));
		$template = self::saved(self::download(self::$officer, self::TEMPLATE)['body']);
		self::assertSame(self::cells($template, self::SHEET)[1], self::cells($path, self::BALANCES)[1], 'Saldos has the Initial load\'s columns');
		$balances = self::byColumn($path, self::BALANCES, self::ACCOUNT)[$staff];
		// Ley 19.378 art. 59 grants six Administrative days a year: the registered one leaves five.
		self::assertSame([$name, (string)self::serial('2019-03-04'), '26', 'Estatuto APS', '5'],
			[$balances['Nombre en la cuenta'], $balances['Fecha de ingreso'], $balances['Servicio anterior (meses)'], $balances['Régimen'], $balances[self::ADMINISTRATIVE_DAYS]]);
		self::assertSame(['No', false], [$balances['Turno'], isset($balances['Jefatura (cuenta)'])], 'no Jefatura, no account');
		foreach (['Solicitudes', 'Movimientos'] as $sheet) {
			self::assertNotContains('RUT', self::cells($path, $sheet)[1], "$sheet names people by account");
		}
		self::assertNotContains('RUT', self::cells($path, self::BALANCES)[1]);
		$request = self::byColumn($path, 'Solicitudes', 'Solicitud')[$id];
		self::assertSame([$staff, $name, 'Días administrativos', (string)self::serial($day), (string)self::serial($day), '1'],
			[$request['Cuenta'], $request['Nombre'], $request['Permiso'], $request['Desde'], $request['Hasta'], $request['Días u horas']]);
		$used = array_values(array_filter(self::table($path, 'Movimientos'), static fn (array $row): bool => ($row['Solicitud'] ?? null) === $id));
		self::assertSame([[$staff, 'Días administrativos', 'Uso', '-1']],
			array_map(static fn (array $row): array => [$row['Cuenta'], $row['Permiso'], $row['Movimiento'], $row['Cantidad']], $used));
		$totals = array_values(array_filter(self::table($path, 'Totales'), static fn (array $row): bool => $row['Permiso'] === 'Días administrativos'));
		self::assertSame(['Año', 'Mes'], array_column($totals, 'Período'));
		self::assertGreaterThanOrEqual(1, (float)$totals[0]['Registrados'], 'the year\'s totals count the registered day');
		self::assertSame([(string)self::serial(self::thisYear() . '-01-01'), (string)self::serial(self::thisYear() . '-12-31')], [$totals[0]['Desde'], $totals[0]['Hasta']]);
	}

	public function testAMovementOccWritesReachesTheRecordSheetToo(): void {
		$year = self::thisYear();
		$staff = self::person();
		// Fifteen years of service on 31 December: the Annual leave rises from 15 to 20 días hábiles (Ley 19.378 art. 18).
		$start = sprintf('%d-12-31', $year - 15);
		self::completes(self::$officer, $staff, ['startDate' => $start, 'priorMonths' => 0]);
		// The rewrite the completion queued is done, so only the occ run below can bring the rise.
		self::sheetOnce(static fn (string $path): bool => isset(self::byColumn($path, self::BALANCES, self::ACCOUNT)[$staff]));

		self::occ('recursos_humanos:grants', "--date=$year-12-31");

		$rise = static fn (string $path): array => array_values(array_filter(self::table($path, 'Movimientos'),
			static fn (array $row): bool => $row['Cuenta'] === $staff && $row['Movimiento'] === 'Concesión por años de servicio'));
		$path = self::sheetOnce(static fn (string $path): bool => $rise($path) !== []);
		self::assertSame([['Feriado legal', (string)$year, (string)self::serial("$year-12-31"), '5']],
			array_map(static fn (array $row): array => [$row['Permiso'], $row['Período'], $row['Fecha'], $row['Cantidad']], $rise($path)));
	}

	public function testTheRecordSheetIsWrittenAfterTheFirstHrOfficerByAccountLeavesHr(): void {
		// The rewrite writes as the first HR officer by account. A background-job worker that read the
		// HR officers while there was no restricted folder must not write as one who has left HR since.
		self::removeFolder(self::$folder);
		// An account that sorts before every other.
		$first = self::person('first');
		self::joins($first, self::HR);
		self::staff(self::$officer);
		self::rewriteStarted();
		self::occ('group:removeuser', self::HR, $first);
		self::$folder = self::restrictedFolder();

		$staff = self::staff(self::$officer);

		self::sheetOnce(static fn (string $path): bool => isset(self::byColumn($path, self::BALANCES, self::ACCOUNT)[$staff]));
	}

	public function testAWorkerThatReadTheRulesBeforeALocalLeaveTypeWasAddedWritesARequestOfIt(): void {
		self::withWorker([self::REWRITE], static function (string $output): void {
			$staff = self::rewrittenBy($output, static fn (): string => self::staff(self::$officer));
			$name = 'Permiso de prueba ' . bin2hex(random_bytes(4));
			$type = self::adds(self::$officer, ['name' => $name, 'perYear' => 20, 'needsApproval' => false])['data']['localLeaveType']['id'];

			$offset = 0;
			$id = self::rewrittenBy($output, static function () use ($staff, $type, &$offset): string {
				$day = self::march(2 + intdiv($offset, 5), $offset++ % 5);
				return (string)self::asks($staff, $type, $day, $day)['data']['request']['id'];
			});

			$path = self::sheetOnce(static fn (string $path): bool => isset(self::byColumn($path, 'Solicitudes', 'Solicitud')[$id]));
			self::assertSame($name, self::byColumn($path, 'Solicitudes', 'Solicitud')[$id]['Permiso']);
		});
	}

	public function testAWorkerThatReadThePublicHolidaysBeforeHrAddedOneLeavesItOutOfTheTotals(): void {
		// Without a Jefatura, the Director decides.
		$this->inCargo('role-director-cesfam');
		$from = self::weekdayOf('november', 1, 0);
		$to = self::weekdayOf('november', 3, 4);
		$asked = static fn (string $path): ?string => array_values(array_filter(self::table($path, 'Totales'),
			static fn (array $row): bool => [$row['Período'], $row['Permiso']] === ['Año', 'Feriado legal']))[0]['Pedidos'] ?? null;
		$sent = self::asks(self::staff(self::$officer), 'annualLeave', $from, $to);
		self::assertSame(201, $sent['status'], json_encode($sent['data']));
		self::withWorker([self::REWRITE], static function (string $output) use ($from, $to, $asked): void {
			// The Request is there first, so this rewrite counts it and reads the year's Public holidays.
			self::rewrittenBy($output, static fn (): string => self::staff(self::$officer));
			$holidays = [];
			try {
				self::rewrittenBy($output, static function () use ($from, $to, &$holidays): void {
					$added = self::ocs(self::$officer, 'POST', self::HOLIDAYS, ['date' => self::freeDay(self::$officer, $from, $to), 'name' => 'Aniversario comunal', 'scope' => 'local']);
					self::assertSame(201, $added['status'], json_encode($added['data']));
					$holidays[] = $added['data']['holiday']['id'];
				});

				$totals = array_column(self::ocs(self::$officer, 'GET', self::APP . '/totals?period=year')['data']['totals'], 'asked', 'leaveType');
				self::sheetOnce(static fn (string $path): bool => (float)$asked($path) === (float)$totals['annualLeave']);
			} finally {
				foreach ($holidays as $id) {
					self::assertSame(200, self::ocs(self::$officer, 'POST', self::HOLIDAYS . "/$id/removal")['status']);
				}
			}
		});
	}

	public function testADownloadBegunBeforeARewriteEndsWithTheSheetItBeganWith(): void {
		$path = self::sheetOnce(self::showsStaff(self::staff(self::$officer)));
		// Heavier than what the connection holds unread (tcp_wmem and tcp_rmem, 10 MB at most), so Nextcloud is still
		// reading the sheet when the rewrite comes.
		$zip = self::zip($path);
		$zip->addFromString('docProps/weight.bin', random_bytes(16 * 1024 * 1024));
		$zip->close();
		$heavy = (string)file_get_contents($path);
		$deadline = microtime(true) + 60;
		do {
			// A rewrite an earlier change queued may take the heavy sheet's place before the download begins.
			self::assertLessThan($deadline, microtime(true), 'no download of the heavy sheet began within a minute');
			self::assertContains(self::dav(self::$officer, 'PUT', self::FILE, $heavy)['status'], [201, 204]);
			$download = self::beginsDownload(self::$officer, self::FILE);
		} while (!in_array('Content-Length: ' . strlen($heavy), stream_get_meta_data($download)['wrapper_data'], true));

		$staff = self::staff(self::$officer);
		self::sheetOnce(self::showsStaff($staff));

		$body = (string)stream_get_contents($download);
		fclose($download);
		self::assertSame(strlen($heavy), strlen($body), 'the download is cut');
		self::assertTrue($heavy === $body, 'the download mixes two sheets');
	}

	public function testASickLeaveReadsAusenteWithItsDatesAlone(): void {
		$staff = self::staff(self::$officer);
		$from = self::march(2, 2);
		$id = (string)self::recordsSickLeave(self::$officer, ['uid' => $staff, 'from' => $from, 'to' => $from])['data']['request']['id'];

		$path = self::sheetOnce(static fn (string $path): bool => isset(self::byColumn($path, 'Solicitudes', 'Solicitud')[$id]));

		$request = self::byColumn($path, 'Solicitudes', 'Solicitud')[$id];
		self::assertSame(['Ausente', (string)self::serial($from), null], [$request['Permiso'], $request['Desde'], $request['Días u horas'] ?? null]);
		self::assertStringNotContainsString('Licencia médica', implode(' ', $request));
	}

	public function testThePickGrantsAndTakesTheOverviewGroupsAndLeavesTheDirectoratesGrantAsItIs(): void {
		$outsider = self::staff(self::$officer);
		$member = self::person();
		$director = self::person();
		$group = self::group('overview');
		$directorate = self::granted('directorate', ...self::MANAGING);
		self::joins($member, $group);
		self::joins($director, $directorate);
		$opens = static fn (): array => array_map(self::opens(...), [self::$officer, $member, $director, $outsider]);

		self::picks([$group, self::HR]);

		self::assertEquals([self::HR => self::EVERYTHING, $group => self::READ, $directorate => self::MANAGE], self::folderGroups());
		self::assertSame([207, 207, 207, 404], $opens());

		self::picks([]);

		self::assertEquals([self::HR => self::EVERYTHING, $directorate => self::MANAGE], self::folderGroups());
		self::assertSame([207, 404, 207, 404], $opens());
		self::ungroup($directorate);
		self::ungroup($group);
	}

	public function testTheRewriteGivesHrAndTheOverviewGroupsTheirGrantsBackAndLeavesTheDirectoratesGrantAsItIs(): void {
		$group = self::group('overview');
		$directorate = self::granted('directorate', ...self::MANAGING);
		self::picks([$group]);
		self::occ('groupfolders:group', self::$folder, self::HR, 'read');
		self::occ('groupfolders:group', self::$folder, $group, 'read', 'write');

		$staff = self::staff(self::$officer);

		self::sheetOnce(static fn (string $path): bool => isset(self::byColumn($path, self::BALANCES, self::ACCOUNT)[$staff]));
		self::assertEquals([self::HR => self::EVERYTHING, $group => self::READ, $directorate => self::MANAGE], self::folderGroups());
		self::picks([]);
		self::ungroup($directorate);
		self::ungroup($group);
	}

	public function testACorrectedRecordSheetPreviewsEachChangedRowAndSavesItOnlyOnGuardar(): void {
		$year = self::thisYear();
		[$corrected, $unchanged, $served, $overdrawn] = [self::staff(self::$officer), self::staff(self::$officer), self::staff(self::$officer), self::staff(self::$officer)];
		[$waiting] = self::withoutRecord(1);
		$path = self::sheetOnce(self::showsStaff($overdrawn));
		self::fill($path, [
			[$corrected, [self::ADMINISTRATIVE_DAYS => 4.5]],
			[$served, ['Servicio anterior (meses)' => 27, 'Jefatura (cuenta)' => $corrected, self::ADMINISTRATIVE_DAYS => 4]],
			[$overdrawn, [self::ADMINISTRATIVE_DAYS => 6.5]],
			[$waiting, [self::ADMINISTRATIVE_DAYS => 4]],
		], self::BALANCES);
		$expected = [$corrected => null, $served => null, $overdrawn => sprintf(self::BALANCE, 'Días administrativos', $year, '6'),
			$waiting => 'Su ficha todavía no está lista: vuelve a intentarlo en una hora.'];

		$preview = self::upload(self::$officer, self::PREVIEW, $path);

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertEqualsCanonicalizing($expected, array_column($preview['data']['rows'], 'reason', 'uid'), 'an unchanged row is left out');
		$rows = array_column($preview['data']['rows'], null, 'uid');
		self::assertSame([['administrativeDay', $year, 4.5]],
			array_map(static fn (array $balance): array => [$balance['leaveType'], $balance['period'], (float)$balance['balance']], $rows[$corrected]['balances']));
		self::assertSame([null, ['before' => null, 'after' => ['uid' => $corrected, 'name' => $corrected]]], [$rows[$corrected]['jefatura'], $rows[$served]['jefatura']]);
		self::assertSame(6.0, (float)self::balance($corrected, 'administrativeDay')['balance'], 'nothing is written before «Guardar»');

		$saved = self::upload(self::$officer, self::CORRECTION, $path);

		self::assertSame(201, $saved['status'], json_encode($saved['data']));
		self::assertEqualsCanonicalizing($expected, array_column($saved['data']['rows'], 'reason', 'uid'));
		self::assertSame(2, $saved['data']['saved']);
		self::assertSame(4.5, (float)self::balance($corrected, 'administrativeDay')['balance']);
		$correction = self::movements($corrected, 'kind', 'initialLoad');
		self::assertSame([['administrativeDay', $year, -1.5, self::$officer]],
			array_map(static fn (array $movement): array => [$movement['leaveType'], $movement['period'], (float)$movement['quantity'], $movement['actor']['uid']], $correction));
		self::assertStringStartsWith('Carga inicial', $correction[0]['reason']);
		foreach ([$unchanged, $overdrawn] as $untouched) {
			self::assertSame([6.0, []], [(float)self::balance($untouched, 'administrativeDay')['balance'], self::movements($untouched, 'kind', 'initialLoad')]);
		}
		$person = self::ocs(self::$officer, 'GET', self::APP . '/people/' . $served)['data']['person'];
		self::assertSame([27, $corrected, 4.0], [$person['priorMonths'], $person['jefatura']['uid'], (float)self::balance($served, 'administrativeDay')['balance']]);
		self::assertSame(404, self::ocs(self::$officer, 'GET', self::APP . "/people/$waiting")['status'], 'the upload makes no record');
	}

	public function testTheRecordOfADeletedAccountKeepsItsLastNameInTheRecordSheet(): void {
		$gone = self::staff(self::$officer);
		$name = self::renames($gone, 'Luis Araya');
		self::deletes($gone);
		// A change of another record rewrites the sheet after the deletion.
		$other = self::staff(self::$officer);
		$path = self::sheetOnce(self::showsStaff($other));

		self::assertSame($name, self::byColumn($path, self::BALANCES, self::ACCOUNT)[$gone]['Nombre en la cuenta']);
		self::assertContains($name, array_column(self::cells($path, 'Movimientos'), 'B'), 'its Movements name it too');

		self::fill($path, [[$gone, [self::ADMINISTRATIVE_DAYS => 4]]], self::BALANCES);
		$preview = self::upload(self::$officer, self::PREVIEW, $path);

		self::assertSame(200, $preview['status'], json_encode($preview['data']));
		self::assertSame($name, array_column($preview['data']['rows'], 'name', 'uid')[$gone]);
	}

	public function testSavingTheSameCorrectedRecordSheetTwiceWritesOneCorrection(): void {
		$corrected = self::staff(self::$officer);
		$path = self::sheetOnce(self::showsStaff($corrected));
		self::fill($path, [[$corrected, [self::ADMINISTRATIVE_DAYS => 4.5]]], self::BALANCES);
		$end = self::auditLogEnd();

		$first = self::upload(self::$officer, self::CORRECTION, $path);
		$second = self::upload(self::$officer, self::CORRECTION, $path);

		self::assertSame([201, 201], [$first['status'], $second['status']], json_encode($second['data']));
		self::assertSame(4.5, (float)self::balance($corrected, 'administrativeDay')['balance']);
		$correction = self::movements($corrected, 'kind', 'initialLoad');
		self::assertSame([-1.5], array_map(static fn (array $movement): float => (float)$movement['quantity'], $correction));
		self::assertSame([[self::$officer, self::AUDIT_LINE . 'Balance corrected by Movement ' . $correction[0]['id']]], self::audited($end), 'one audit-log line, as the one correction');
	}

	/** @return array<string, array{string, string}> each workbook the upload cannot read, through each route that reads one */
	public static function unreadable(): array {
		$faults = ['no file' => 'none', 'not a workbook' => 'text', 'over 5 MB' => 'heavy', 'inflates past 20 MB' => 'bomb',
			'no «Saldos» sheet' => 'sheet', 'a header missing' => 'header', 'over 2000 filled rows' => 'rows'];
		$cases = [];
		foreach (['preview' => self::PREVIEW, 'save' => self::CORRECTION] as $route => $path) {
			foreach ($faults as $name => $fault) {
				$cases["$route: $name"] = [$path, $fault];
			}
		}
		return $cases;
	}

	/**
	 * @dataProvider unreadable
	 */
	public function testARecordSheetTheUploadCannotReadIsRefusedWhole(string $route, string $fault): void {
		$file = match ($fault) {
			'none' => null,
			'text' => self::saved('Cuenta;Nombres'),
			'heavy' => self::saved(random_bytes(5 * 1024 * 1024 + 1)),
			'bomb' => self::bomb(),
			'sheet' => self::edited(self::sheetBytes(), 'xl/workbook.xml', 'name="Saldos"', 'name="Hoja1"'),
			'header' => self::edited(self::sheetBytes(), 'xl/worksheets/sheet1.xml', '>Fecha de ingreso</t>', '>Ingreso</t>'),
			'rows' => self::tooManyRows(self::sheetBytes(), self::BALANCES),
		};
		$reason = match ($fault) {
			'none' => 'Elige la planilla de respaldo corregida para subirla.',
			'text' => 'El archivo no es una planilla Excel (.xlsx).',
			'heavy' => 'La planilla pesa más de 5 MB.',
			'bomb' => 'La planilla es demasiado grande para leerla (más de 20 MB descomprimida).',
			'sheet' => 'La planilla no trae la hoja «Saldos»: corrige la planilla de respaldo de la carpeta «Recursos Humanos».',
			'header' => 'La hoja «Saldos» no trae la columna «Fecha de ingreso»: corrige la planilla de respaldo de la carpeta «Recursos Humanos».',
			'rows' => 'La hoja «Saldos» trae más de 2000 filas completadas.',
		};

		self::assertSame([422, ['message' => $reason]], self::answer(self::upload(self::$officer, $route, $file)));
	}

	/** @return array<string, array{string}> */
	public static function routes(): array {
		return ['preview' => [self::PREVIEW], 'save' => [self::CORRECTION]];
	}

	/**
	 * @dataProvider routes
	 */
	public function testOnlyHrPreviewsOrSavesACorrectedRecordSheet(string $route): void {
		$path = self::saved(self::sheetBytes());

		self::assertSame([403, ['message' => 'Solo Recursos Humanos sube la planilla de respaldo corregida.']],
			self::answer(self::upload(self::staff(self::$officer), $route, $path)));
	}

	/** An administrator picks the Overview groups. */
	private static function picks(array $groups): void {
		self::assertSame(200, self::ocs(self::$admin, 'POST', self::OVERVIEW_GROUPS, ['groups' => $groups])['status']);
	}

	/** A group() the team folder grants $permissions, as the Provisionador grants the directorate's cargos. */
	private static function granted(string $prefix, string ...$permissions): string {
		$group = self::group($prefix);
		self::occ('groupfolders:group', self::$folder, $group, ...$permissions);
		return $group;
	}

	/** Takes the team folder from the group group() made, then deletes the group. */
	private static function ungroup(string $group): void {
		self::occExit('groupfolders:group', '--delete', self::$folder, $group);
		self::occ('group:delete', $group);
	}

	/** @return array<string, int> the team folder's groups and what each may do, as Team folders lists them */
	private static function folderGroups(): array {
		foreach (json_decode(self::occ('groupfolders:list', '--output=json'), true, flags: JSON_THROW_ON_ERROR) as $folder) {
			if ((string)$folder['id'] === self::$folder) {
				return $folder['groups_list'];
			}
		}
		self::fail('the team folder is gone');
	}

	/**
	 * The Record sheet as the HR officer reads it over WebDAV, in a file of this class's, once
	 * $ready holds for it; it must within a minute, the rewrite's target (recursos-humanos#1). Each
	 * read before that is a whole sheet too: $ready fails the test on one that is cut.
	 *
	 * @param callable(string): bool $ready
	 */
	private static function sheetOnce(callable $ready): string {
		$deadline = microtime(true) + 60;
		self::opens(self::$officer);
		do {
			$answer = self::dav(self::$officer, 'GET', self::FILE);
			if ($answer['status'] === 200 && $ready($path = self::saved($answer['body']))) {
				return $path;
			}
			usleep(500_000);
		} while (microtime(true) < $deadline);
		self::fail('the Record sheet did not show the change within a minute');
	}

	/**
	 * Whether the Record sheet shows staff()'s record with its corrections. The account is listed
	 * with its default record before them, and uploading that stale row would correct it back.
	 *
	 * @return callable(string): bool for sheetOnce()
	 */
	private static function showsStaff(string $uid): callable {
		return static fn (string $path): bool => (self::byColumn($path, self::BALANCES, self::ACCOUNT)[$uid]['Fecha de ingreso'] ?? null) === (string)self::serial('2019-03-04');
	}

	/** The Record sheet's bytes once it holds a record, as HR reads them over WebDAV. */
	private static function sheetBytes(): string {
		$staff = self::staff(self::$officer);
		return (string)file_get_contents(self::sheetOnce(static fn (string $path): bool => isset(self::byColumn($path, self::BALANCES, self::ACCOUNT)[$staff])));
	}
}
