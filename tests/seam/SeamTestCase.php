<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

use CURLFile;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The seam (recursos-humanos#1, Testing Decisions): a test sees «Recursos Humanos» as a person or
 * an operator does, through its OCS API, occ and the DAV a person's Files or Calendar reads, inside
 * the throwaway instance's Nextcloud container. Nothing here loads an app class. Every person a
 * test needs is a fresh account, removed when its class ends.
 */
abstract class SeamTestCase extends TestCase {
	/** The written signature a Request carries when a test says nothing about it. */
	protected const SIGNATURE = ['givenNames' => 'Camila Andrea', 'surnames' => 'Rojas Díaz'];
	private const BASE = 'http://localhost/ocs/v2.php';
	private const DAV = 'http://localhost/remote.php/dav/files/';
	private const CALDAV = 'http://localhost/remote.php/dav/calendars/';
	protected const OCC = '/var/www/html/occ';
	protected const APP = '/apps/recursos_humanos/api/v1';
	protected const HOLIDAYS = self::APP . '/holidays';
	protected const REWRITE = 'OCA\\RecursosHumanos\\BackgroundJob\\RecordSheetRewrite';
	/** The restricted folder, the team folder the suite's Provisionador makes, as a person's Files reach it. */
	protected const FOLDER = 'Unidades/Recursos Humanos';
	protected const OVERVIEW_GROUPS = self::APP . '/settings/overview-groups';
	private const NOTIFICATIONS = '/apps/notifications/api/v2/notifications';
	private const AUDIT_LOG = '/var/www/html/data/audit.log';
	/** How this app's lines in Nextcloud's audit log begin. */
	protected const AUDIT_LINE = 'Recursos Humanos: ';

	/** @var array<string, ?string> each account this class made, with the password it signs in with once it has made a call */
	private static array $people = [];
	/** @var list<array{string, string}> each account this test put in a cargo group, and the group */
	private array $cargos = [];
	/** @var list<string> the Team groups this test made */
	private array $teams = [];

	public static function tearDownAfterClass(): void {
		foreach (array_keys(self::$people) as $name) {
			self::occ('user:delete', $name);
		}
		self::$people = [];
	}

	protected function tearDown(): void {
		foreach ($this->cargos as [$uid, $group]) {
			self::occ('group:removeuser', $group, $uid);
		}
		$this->cargos = [];
		foreach ($this->teams as $team) {
			self::occ('group:delete', $team);
		}
		$this->teams = [];
	}

	/**
	 * The restricted folder, made as the suite's Provisionador makes it, which an administrator's
	 * empty pick of the Overview groups gives to HR, as the app keeps it.
	 *
	 * @return string its id
	 */
	protected static function restrictedFolder(): string {
		$folder = trim(self::occ('groupfolders:create', self::FOLDER));
		$admin = self::administrator();
		self::assertSame(200, self::ocs($admin, 'POST', self::OVERVIEW_GROUPS, ['groups' => []])['status']);
		return $folder;
	}

	/** Removes the restricted folder restrictedFolder() made, with what it holds. */
	protected static function removeFolder(string $folder): void {
		self::occ('groupfolders:delete', '--force', $folder);
	}

	/** A fresh account, unique to this run, and its login name, which begins with $prefix. */
	protected static function person(string $prefix = 'person'): string {
		$name = $prefix . '-' . bin2hex(random_bytes(4));
		self::occWithEnv(['OC_PASS' => bin2hex(random_bytes(16))], 'user:add', '--password-from-env', $name);
		self::$people[$name] = null;
		return $name;
	}

	/**
	 * Gives the account a display name through occ, fictional and unique to this run.
	 *
	 * @return string the name
	 */
	protected static function renames(string $uid, string $name): string {
		$name .= ' ' . bin2hex(random_bytes(3));
		self::occ('user:setting', $uid, 'settings', 'display_name', $name);
		return $name;
	}

	/** Deletes an account person() made. */
	protected static function deletes(string $uid): void {
		self::occ('user:delete', $uid);
		unset(self::$people[$uid]);
	}

	/** A fresh account that is one of Nextcloud's administrators. */
	protected static function administrator(): string {
		$admin = self::person();
		self::joins($admin, 'admin');
		return $admin;
	}

	/** @return list<string> what «Puesta en marcha» reads to the viewer */
	protected static function setupLines(string $viewer): array {
		$read = self::ocs($viewer, 'GET', self::APP . '/settings/setup');
		self::assertSame(200, $read['status'], json_encode($read['data']));
		return $read['data']['lines'];
	}

	/** A Nextcloud group unique to this run, and its id, which begins with $prefix. */
	protected static function group(string $prefix): string {
		$group = $prefix . '-' . bin2hex(random_bytes(4));
		self::occ('group:add', $group);
		return $group;
	}

	/**
	 * A Team group with these group admins, each also its member, as the suite's Provisionador makes
	 * a jefatura (gestion-aio teams.py), deleted when the test ends.
	 *
	 * @return string its id
	 */
	protected function teamGroup(string ...$admins): string {
		$team = self::group('team');
		$this->teams[] = $team;
		foreach ($admins as $admin) {
			self::joins($admin, $team);
			// Nextcloud takes a new group admin only from a password sign-in, which an app password is not.
			$administrator = self::administrator();
			$password = bin2hex(random_bytes(16));
			self::occWithEnv(['OC_PASS' => $password], 'user:resetpassword', '--password-from-env', $administrator);
			self::$people[$administrator] = $password;
			$named = self::ocs($administrator, 'POST', '/cloud/users/' . rawurlencode($admin) . '/subadmins', ['groupid' => $team]);
			self::assertSame(200, $named['status'], json_encode($named['data']));
		}
		return $team;
	}

	/**
	 * The person's app password, made on their first call, as a desktop client signs in: Nextcloud
	 * checks it by a lookup, where a login password costs a slow hash on every call and the first
	 * one copies the default files into the person's Files.
	 */
	private static function appPassword(string $person): string {
		$created = self::occ('user:auth-tokens:add', $person);
		if (preg_match('/^app password:\s*(\S+)/m', $created, $token) !== 1) {
			throw new RuntimeException("occ user:auth-tokens:add made no app password: $created");
		}
		return $token[1];
	}

	/** The person's account and password, as HTTP's basic authentication joins them. */
	private static function credentials(string $person): string {
		return $person . ':' . (self::$people[$person] ??= self::appPassword($person));
	}

	/**
	 * An account in a cargo group, taken out of it when the test ends, so each test reads only its
	 * own Director or Subdirector.
	 */
	protected function inCargo(string $group): string {
		$uid = self::person();
		self::joins($uid, $group);
		$this->cargos[] = [$uid, $group];
		return $uid;
	}

	/** The person joins a Nextcloud group, such as a cargo group the Provisionador creates. */
	protected static function joins(string $person, string $group): void {
		self::occ('group:adduser', $group, $person);
	}

	/**
	 * What completes() gives a record, with these fields changed.
	 *
	 * @param array<string, mixed> $change
	 * @return array<string, mixed>
	 */
	protected static function record(array $change = []): array {
		return array_replace(['startDate' => '2019-03-04', 'priorMonths' => 26, 'shift' => false, 'jefatura' => null,
			'regime' => 'estatutoAps'], $change);
	}

	/**
	 * The HR officer corrects the account's default record to record()'s values, with these fields
	 * changed: the Regime on the start date, then prior public service, the start date, which the
	 * Regime line moves with, the shift and the Jefatura.
	 *
	 * @param array<string, mixed> $change
	 * @return string the account
	 */
	protected static function completes(string $officer, string $uid, array $change = []): string {
		$record = self::record($change);
		$path = self::APP . '/people/' . rawurlencode($uid);
		$corrects = static function (string $route, array $body) use ($officer, $path): void {
			$answer = self::ocs($officer, 'POST', "$path/$route", $body);
			// A correction through the Recount answers 200, any other change 201.
			self::assertContains($answer['status'], [200, 201], "$route: " . json_encode($answer['data']));
		};
		$reason = ['reason' => 'Datos de la ficha de prueba.'];
		if ($record['regime'] !== 'estatutoAps') {
			$corrects('regimes', ['regime' => $record['regime'], 'from' => self::today()] + $reason);
		}
		if ($record['priorMonths'] !== 0) {
			$corrects('prior-service', ['priorMonths' => $record['priorMonths']] + $reason);
		}
		if ($record['startDate'] !== self::today()) {
			$corrects('start-date', ['startDate' => $record['startDate']] + $reason);
		}
		if ($record['shift']) {
			$corrects('shift', ['shift' => true]);
		}
		if ($record['jefatura'] !== null) {
			$corrects('jefatura', ['jefatura' => $record['jefatura']]);
		}
		return $uid;
	}

	/** A fresh account under the Estatuto APS since 2019, as completes() corrects it, without a Jefatura, so the Director decides its Requests. */
	protected static function staff(string $officer): string {
		$staff = self::person();
		self::completes($officer, $staff);
		return $staff;
	}

	/**
	 * Fresh enabled accounts without a record, as ones enabled again: created while the app was off
	 * and disabled while it comes back, so neither its repair steps nor its listener see them.
	 *
	 * @return list<string>
	 */
	protected static function withoutRecord(int $count): array {
		$accounts = self::whileOff(static function () use ($count): array {
			$accounts = array_map(static fn (): string => self::person(), range(1, $count));
			foreach ($accounts as $uid) {
				self::occ('user:disable', $uid);
			}
			return $accounts;
		});
		foreach ($accounts as $uid) {
			self::occ('user:enable', $uid);
		}
		return $accounts;
	}

	/**
	 * Makes $change while the app is off, and enables it again, which makes each of its hourly jobs due.
	 *
	 * @template T
	 * @param callable(): T $change
	 * @return T what $change returned
	 */
	protected static function whileOff(callable $change): mixed {
		self::occ('app:disable', 'recursos_humanos');
		try {
			$changed = $change();
		} finally {
			self::occ('app:enable', 'recursos_humanos');
		}
		// A web worker may have read the app as off: wait until it answers for it again.
		for ($deadline = time() + 30; self::ocs(null, 'GET', self::APP . '/me')['status'] !== 401;) {
			self::assertLessThan($deadline, time(), 'the app answers again');
			usleep(200_000);
		}
		return $changed;
	}

	/**
	 * Takes $steps beside a background-job worker of this test's own, one process for every job of
	 * $classes it runs.
	 *
	 * @param list<string> $classes
	 * @param callable(string): void $steps given the file the worker writes to
	 */
	protected static function withWorker(array $classes, callable $steps): void {
		$output = (string)tempnam(sys_get_temp_dir(), 'rh-worker-');
		$worker = proc_open(['php', self::OCC, 'background-job:worker', '-v', '--interval=1', '--stop_after=180', ...$classes], [1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']], $pipes);
		self::assertIsResource($worker);
		try {
			$steps($output);
		} finally {
			proc_terminate($worker);
			proc_close($worker);
			unlink($output);
		}
	}

	/** How many jobs of $class the worker that writes to $output has begun. */
	protected static function begun(string $output, string $class): int {
		return substr_count((string)file_get_contents($output), "Running job $class ");
	}

	/** Once the worker that writes to $output has begun more than $begun jobs of $class and ended each job it began. */
	protected static function ended(string $output, string $class, int $begun): void {
		$deadline = microtime(true) + 60;
		while (self::begun($output, $class) <= $begun
			|| substr_count($text = (string)file_get_contents($output), 'has finished') < substr_count($text, 'Running job')) {
			self::assertLessThan($deadline, microtime(true), "the worker ended no $class within a minute");
			usleep(200_000);
		}
	}

	/** Once a worker has taken the queued rewrite of the Record sheet, as occ lists the queue. */
	protected static function rewriteStarted(): void {
		$deadline = microtime(true) + 60;
		while (self::jobs(self::REWRITE) !== []) {
			self::assertLessThan($deadline, microtime(true), 'the worker took no rewrite within a minute');
			usleep(200_000);
		}
	}

	/**
	 * Makes $change until the worker that writes to $output, which races the instance's own for each
	 * rewrite of the Record sheet, has taken the one $change queued, and waits until it is done.
	 *
	 * @template T
	 * @param callable(): T $change
	 * @return T what the last $change returned
	 */
	protected static function rewrittenBy(string $output, callable $change): mixed {
		$deadline = microtime(true) + 60;
		// What earlier changes queued is taken, so the next rewrite is $change's.
		self::rewriteStarted();
		$begun = self::begun($output, self::REWRITE);
		do {
			self::assertLessThan($deadline, microtime(true), 'the worker took no rewrite within a minute');
			$changed = $change();
			self::rewriteStarted();
		} while (self::begun($output, self::REWRITE) === $begun);
		self::ended($output, self::REWRITE, $begun);
		return $changed;
	}

	/** An account id nobody has. */
	protected static function nobody(): string {
		return 'nobody-' . bin2hex(random_bytes(4));
	}

	/** occ as the web server's user; a failing command fails the test with its output. */
	protected static function occ(string ...$args): string {
		return self::occWithEnv([], ...$args);
	}

	/**
	 * occ as the web server's user, whatever its exit code.
	 *
	 * @return array{int, string} its exit code and its output
	 */
	protected static function occExit(string ...$args): array {
		return self::occRun([], ...$args);
	}

	/** @param array<string, string> $env extra environment for occ */
	private static function occWithEnv(array $env, string ...$args): string {
		[$code, $out] = self::occRun($env, ...$args);
		if ($code !== 0) {
			throw new RuntimeException('occ ' . implode(' ', $args) . " exited $code: $out");
		}
		return $out;
	}

	/**
	 * @param array<string, string> $env extra environment for occ
	 * @return array{int, string} occ's exit code and its output
	 */
	private static function occRun(array $env, string ...$args): array {
		$process = proc_open(['php', self::OCC, '--no-interaction', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + getenv());
		if ($process === false) {
			throw new RuntimeException('occ did not start');
		}
		$out = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
		return [proc_close($process), $out];
	}

	/**
	 * An OCS call as the person (null: no credentials), with a JSON body when one is given,
	 * answered as {status, data}.
	 *
	 * @param array<string, mixed>|null $body
	 * @return array{status: int, data: mixed}
	 */
	protected static function ocs(?string $person, string $method, string $path, ?array $body = null): array {
		$answer = $body === null ? self::http($person, $method, $path)
			: self::http($person, $method, $path, json_encode($body, JSON_THROW_ON_ERROR), ['Content-Type: application/json']);
		return self::data($answer);
	}

	/**
	 * A file sent as the multipart field `file`, as a page's upload sends it (null: no file),
	 * answered as {status, data}.
	 *
	 * @return array{status: int, data: mixed}
	 */
	protected static function upload(string $person, string $path, ?string $file): array {
		return self::data(self::http($person, 'POST', $path, $file === null ? [] : ['file' => new CURLFile($file)]));
	}

	/**
	 * A GET as the person answered raw, as a download reaches the browser.
	 *
	 * @return array{status: int, type: string, body: string}
	 */
	protected static function download(string $person, string $path): array {
		return self::http($person, 'GET', $path);
	}

	/**
	 * A WebDAV call as the person on a path of their Files, answered raw, as the Files app or a
	 * desktop client reaches a file; a PROPFIND lists the folder's children too.
	 *
	 * @param string|null $bytes what a PUT writes in the file
	 * @return array{status: int, type: string, body: string}
	 */
	protected static function dav(string $person, string $method, string $path, ?string $bytes = null): array {
		return self::http($person, $method, self::davPath($person, $path), $bytes, ['Depth: 1'], self::DAV);
	}

	/**
	 * A download of a file of the person's Files over WebDAV, begun and not read: its body waits in the stream.
	 *
	 * @return resource
	 */
	protected static function beginsDownload(string $person, string $path) {
		$download = fopen(self::DAV . self::davPath($person, $path), 'r', false,
			stream_context_create(['http' => ['header' => 'Authorization: Basic ' . base64_encode(self::credentials($person)), 'timeout' => 60]]));
		self::assertIsResource($download);
		return $download;
	}

	/** The path of a file of the person's Files, as DAV takes it. */
	private static function davPath(string $person, string $path): string {
		return rawurlencode($person) . '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
	}

	/**
	 * What the person's WebDAV answers for the restricted folder, as Files reaches it: their Files
	 * first, as Unidades is no folder but where team folders mount, then the folder.
	 */
	protected static function opens(string $person): int {
		self::dav($person, 'PROPFIND', '');
		return self::dav($person, 'PROPFIND', self::FOLDER)['status'];
	}

	/**
	 * A CalDAV call as the person on a path of their calendar home, answered raw, as the Calendar
	 * app reaches a calendar; a PROPFIND or a REPORT reaches the children too.
	 *
	 * @return array{status: int, type: string, body: string}
	 */
	protected static function caldav(string $person, string $method, string $path, ?string $body = null): array {
		return self::http($person, $method, rawurlencode($person) . '/' . $path, $body, ['Depth: 1', 'Content-Type: application/xml'], self::CALDAV);
	}

	/**
	 * @param array{status: int, type: string, body: string} $answer
	 * @return array{status: int, data: mixed}
	 */
	private static function data(array $answer): array {
		$json = json_decode($answer['body'], true);
		return ['status' => $answer['status'], 'data' => is_array($json) ? ($json['ocs']['data'] ?? null) : null];
	}

	/**
	 * @param string|array<string, mixed>|null $body curl's POSTFIELDS: a string as it is, an array as multipart
	 * @param list<string> $headers
	 * @return array{status: int, type: string, body: string}
	 */
	private static function http(?string $person, string $method, string $path, string|array|null $body = null, array $headers = [], string $base = self::BASE): array {
		$curl = curl_init($base . $path);
		if ($body !== null) {
			curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
		}
		curl_setopt_array($curl, [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 60,
			CURLOPT_HTTPHEADER => ['OCS-APIRequest: true', 'Accept: application/json', ...$headers],
		]);
		if ($person !== null) {
			curl_setopt($curl, CURLOPT_USERPWD, self::credentials($person));
		}
		$text = curl_exec($curl);
		if ($text === false) {
			throw new RuntimeException("$method $path: " . curl_error($curl));
		}
		return [
			'status' => (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
			'type' => (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE),
			'body' => (string)$text,
		];
	}

	/** @return array{status: int, data: mixed} */
	protected static function asks(string $person, string $leaveType, string $from, string $to): array {
		return self::sends($person, ['leaveType' => $leaveType, 'from' => $from, 'to' => $to]);
	}

	/**
	 * «Nueva solicitud»'s live count for these fields, as the person or whoever enters it for them.
	 *
	 * @param array<string, mixed> $asked
	 * @return array{status: int, data: mixed}
	 */
	protected static function previews(string $person, array $asked): array {
		return self::ocs($person, 'GET', self::APP . '/requests/preview?' . http_build_query($asked));
	}

	/**
	 * «Enviar solicitud» with these fields, as the person or whoever enters it for them.
	 *
	 * @param array<string, mixed> $asked
	 * @return array{status: int, data: mixed}
	 */
	protected static function sends(string $person, array $asked): array {
		return self::ocs($person, 'POST', self::APP . '/requests', $asked + self::SIGNATURE);
	}

	/**
	 * «Pedir acumulación del feriado legal», as the person, with these fields over an empty comment.
	 *
	 * @param array<string, mixed> $asked
	 * @return array{status: int, data: mixed}
	 */
	protected static function sendsAccumulation(string $person, array $asked = []): array {
		return self::ocs($person, 'POST', self::APP . '/requests/accumulation', $asked + ['comment' => ''] + self::SIGNATURE);
	}

	/** A Request the person asks and $jefatura, their Jefatura, approves; its id. */
	protected static function approved(string $jefatura, string $person, string $leaveType, string $from, string $to): int {
		$id = self::asks($person, $leaveType, $from, $to)['data']['request']['id'];
		self::assertSame(201, self::ocs($jefatura, 'POST', self::APP . "/requests/$id/approval")['status']);
		return $id;
	}

	/** A Request the person asks, $decider approves and $officer registers; its id. */
	protected static function approvedAndRegistered(string $officer, string $decider, string $person, string $leaveType, string $from, string $to): int {
		$id = self::approved($decider, $person, $leaveType, $from, $to);
		self::assertSame(201, self::ocs($officer, 'POST', self::APP . "/requests/$id/registration")['status']);
		return $id;
	}

	/** @return array<string, mixed>|null the person's out-of-office as Nextcloud's API answers it, without its id and account */
	protected static function outOfOffice(string $person): ?array {
		$answer = self::ocs($person, 'GET', '/apps/dav/api/v1/outOfOffice/' . rawurlencode($person));
		if ($answer['status'] === 404) {
			return null;
		}
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		$read = array_intersect_key($answer['data'], ['firstDay' => 0, 'lastDay' => 0, 'status' => 0, 'message' => 0, 'replacementUserId' => 0]);
		// Nextcloud answers no replacement as an empty string.
		return array_replace($read, ['replacementUserId' => $read['replacementUserId'] ?: null]);
	}

	/**
	 * «Registrar licencia médica» with these fields, as $viewer.
	 *
	 * @param array<string, mixed> $recorded
	 * @return array{status: int, data: mixed}
	 */
	protected static function recordsSickLeave(string $viewer, array $recorded): array {
		return self::ocs($viewer, 'POST', self::APP . '/sick-leaves', $recorded + self::SIGNATURE);
	}

	/**
	 * «Nombrar subrogante» for the Jefatura $uid, as $viewer.
	 *
	 * @param array<string, mixed> $named
	 * @return array{status: int, data: mixed}
	 */
	protected static function names(string $viewer, string $uid, array $named): array {
		return self::ocs($viewer, 'POST', self::APP . "/people/$uid/stand-ins", $named);
	}

	/**
	 * @param array<string, mixed> $request
	 * @return list<array<string, mixed>> its trail, each step without its time and the actor as a uid
	 */
	protected static function trail(array $request): array {
		return array_map(static fn (array $step): array => [
			'kind' => $step['kind'],
			'actor' => $step['actor']['uid'],
			'capacity' => $step['capacity'],
			'delegation' => $step['delegation'] === null ? null : array_intersect_key($step['delegation'], ['number' => 0, 'date' => 0]),
			'note' => $step['note'],
		], $request['trail']);
	}

	/** @return list<int> the ids in the viewer's «Por decidir» */
	protected static function toDecide(string $viewer): array {
		return array_column(self::ocs($viewer, 'GET', self::APP . '/decisions')['data']['requests'], 'id');
	}

	/** @return array{string, list<string>, ?string} who decides the person's Requests, as «Mis días» reads it: the capacity, the accounts and whom they stand in for */
	protected static function decider(string $person): array {
		$decider = self::ocs($person, 'GET', self::APP . '/me')['data']['person']['decider'];
		return [$decider['capacity'], array_column($decider['accounts'], 'uid'), $decider['standsInFor']['uid'] ?? null];
	}

	/** @return array<string, mixed>|null the person's notification from this app about the Request, newest */
	protected static function notification(string $person, int $request): ?array {
		return self::notifications($person, $request)[0] ?? null;
	}

	/** @return list<array<string, mixed>> the person's notifications from this app about the object, a Request unless $type says otherwise, newest first */
	protected static function notifications(string $person, int|string $request, string $type = 'request'): array {
		return array_values(array_filter(self::appNotifications($person),
			static fn (array $notification): bool => $notification['object_type'] === $type && $notification['object_id'] === (string)$request));
	}

	/** @return list<array<string, mixed>> the person's notifications from this app, newest first */
	protected static function appNotifications(string $person): array {
		return array_values(array_filter(self::ocs($person, 'GET', self::NOTIFICATIONS)['data'] ?? [],
			static fn (array $notification): bool => $notification['app'] === 'recursos_humanos'));
	}

	/** Where Nextcloud's audit log ends now, for audited() to read on from. */
	protected static function auditLogEnd(): int {
		clearstatcache();
		return is_file(self::AUDIT_LOG) ? (int)filesize(self::AUDIT_LOG) : 0;
	}

	/** @return list<array{string, string}> the lines this app wrote to Nextcloud's audit log after $end, each as its account and its message */
	protected static function audited(int $end): array {
		$tail = self::auditLogEnd() > $end ? (string)file_get_contents(self::AUDIT_LOG, offset: $end) : '';
		$lines = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), array_values(array_filter(explode("\n", $tail))));
		return array_values(array_map(static fn (array $line): array => [$line['user'], $line['message']],
			array_filter($lines, static fn (array $line): bool => str_starts_with($line['message'], self::AUDIT_LINE))));
	}

	/** The establishment's current year, as the app reads its days. */
	protected static function thisYear(): int {
		return (int)substr(self::today(), 0, 4);
	}

	/** Fifteen years before the four years of service the loaded people have. */
	protected static function fifteenYearsEarlier(): string {
		return (self::thisYear() - 19) . '-03-04';
	}

	/** The establishment's today, as the app reads it: a registered absence that covers it makes a decider absent. */
	protected static function today(): string {
		return (new DateTimeImmutable('now', new DateTimeZone('America/Santiago')))->format('Y-m-d');
	}

	/** «5 de octubre de 2026» for '2026-10-05', as the app writes a day. */
	protected static function inSpanish(string $day): string {
		$months = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
		[$year, $month, $date] = array_map('intval', explode('-', $day));
		return "$date de {$months[$month - 1]} de $year";
	}

	/** A weekday of March this year, or of $year: $week 1 or 2 from its first Monday, $offset days after that Monday. */
	protected static function march(int $week, int $offset, ?int $year = null): string {
		return self::weekdayOf('march', $week, $offset, $year);
	}

	/** A day of $month this year, or of $year: $week counted from its first Monday, $offset days after that week's Monday. */
	protected static function weekdayOf(string $month, int $week, int $offset, ?int $year = null): string {
		return (new DateTimeImmutable(sprintf('first monday of %s %d', $month, $year ?? self::thisYear()), new DateTimeZone('UTC')))
			->modify(sprintf('+%d day', ($week - 1) * 7 + $offset))->format('Y-m-d');
	}

	/** @return array<string, mixed> the year's list and the refresh's state, as $viewer reads them */
	protected static function holidays(string $viewer, int $year): array {
		$answer = self::ocs($viewer, 'GET', self::APP . '/holidays?year=' . $year);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data'];
	}

	/** The first weekday from $from to $to that its year's list of Public holidays, as $viewer reads it, does not have. */
	protected static function freeDay(string $viewer, string $from, string $to): string {
		$taken = array_column(self::holidays($viewer, (int)substr($from, 0, 4))['holidays'], 'date');
		for ($day = $from; $day <= $to; $day = date('Y-m-d', strtotime("$day +1 day"))) {
			if ((int)date('N', strtotime($day)) < 6 && !in_array($day, $taken, true)) {
				return $day;
			}
		}
		self::fail("every weekday from $from to $to is a holiday already");
	}

	/** @return array<string, mixed> this year's Balance of a Leave type, as the person's «Mis días» reads it */
	protected static function balance(string $person, string $type): array {
		return array_column(self::ocs($person, 'GET', '/apps/recursos_humanos/api/v1/me')['data']['person']['days']['balances'], null, 'leaveType')[$type];
	}

	/** @return list<array<string, mixed>> the person's Movements, newest first, as «Mis días» reads them */
	protected static function movementsOf(string $person): array {
		return self::ocs($person, 'GET', self::APP . '/me')['data']['person']['movements'];
	}

	/** @return list<array<string, mixed>> the person's Movements whose $field is $value, newest first, as «Mis días» reads them */
	protected static function movements(string $person, string $field, string $value): array {
		return array_values(array_filter(self::movementsOf($person), static fn (array $movement): bool => $movement[$field] === $value));
	}

	/** The id of the one background job of $class the app registers. */
	protected static function job(string $class): string {
		$jobs = self::jobs($class);
		self::assertCount(1, $jobs, "the app registers $class");
		return (string)$jobs[0]['id'];
	}

	/** @return list<array<string, mixed>> the background jobs of $class in Nextcloud's queue, as occ lists them */
	protected static function jobs(string $class): array {
		return json_decode(self::occ('background-job:list', '--class=' . $class, '--output=json'), true, flags: JSON_THROW_ON_ERROR);
	}

	/** @return list<array{int, float|int}> each open period of a Leave type, oldest first, with its Balance: in the viewer's «Mis días», or with $uid in that person's record */
	protected static function periods(string $viewer, string $type, ?string $uid = null): array {
		$person = self::ocs($viewer, 'GET', self::APP . ($uid === null ? '/me' : "/people/$uid"))['data']['person'];
		return array_map(static fn (array $balance): array => [$balance['period'], $balance['balance']],
			array_values(array_filter($person['days']['periods'], static fn (array $balance): bool => $balance['leaveType'] === $type)));
	}

	/**
	 * HR adds a Local leave type: in days, días hábiles, with approval, but for these fields.
	 *
	 * @param array<string, mixed> $change
	 * @return array{status: int, data: mixed}
	 */
	protected static function adds(string $officer, array $change): array {
		return self::ocs($officer, 'POST', self::APP . '/local-leave-types', self::type($change));
	}

	/**
	 * @param array<string, mixed> $change
	 * @return array<string, mixed> a Local leave type's fields, with these changed
	 */
	protected static function type(array $change): array {
		return array_replace(['name' => '', 'measure' => 'days', 'unit' => 'habiles', 'perYear' => 1, 'halfDays' => false, 'lapses' => false, 'needsApproval' => true], $change);
	}

	/**
	 * @param list<int|float> $balances a record's Balances, as «Mis días» lists them
	 * @return list<int|float> those of the three Legal leave types that keep one, which come before the Local ones other tests add
	 */
	protected static function legal(array $balances): array {
		return array_slice($balances, 0, 3);
	}

	/** @return array<string, mixed> the record as HR reads it */
	protected static function recordOf(string $officer, string $uid): array {
		return self::ocs($officer, 'GET', self::APP . "/people/$uid")['data']['person'];
	}

	/** @return array<string, mixed> the person's entry in «Personal», as $viewer sees it */
	protected static function entry(string $viewer, string $person): array {
		foreach (self::ocs($viewer, 'GET', self::APP . '/people')['data']['people'] as $entry) {
			if ($entry['uid'] === $person) {
				return $entry;
			}
		}
		self::fail("$person is not in «Personal»");
	}

	/**
	 * @param array{status: int, data: mixed} $answer
	 * @return array{int, mixed}
	 */
	protected static function answer(array $answer): array {
		return [$answer['status'], $answer['data']];
	}

	/**
	 * The text a PDF reader extracts from dompdf's PDF: each run of text in its streams, compressed
	 * or not, which the embedded fonts write in UTF-16BE between parentheses, in the order it is
	 * drawn, joined by one space, so a line the page wrapped reads whole.
	 */
	protected static function pdfText(string $pdf): string {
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
