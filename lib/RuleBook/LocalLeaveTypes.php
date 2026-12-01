<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\RuleBook;

use APS\Common\Text;
use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\Audit;
use OCA\RecursosHumanos\Day;
use OCA\RecursosHumanos\Db\RuleVersion;
use OCA\RecursosHumanos\Forbidden;
use OCA\RecursosHumanos\Ledger\Grants;
use OCA\RecursosHumanos\Ledger\LocalLeaveType;
use OCA\RecursosHumanos\Ledger\Measure;
use OCA\RecursosHumanos\Refused;
use OCA\RecursosHumanos\ResponseDefinitions;
use OCA\RecursosHumanos\Spanish;
use OCA\RecursosHumanos\WorkingDays\Unit;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;

/**
 * Local leave types (recursos-humanos#1 story 65, 66; #11): an HR officer adds the
 * establishment's own permisos, and changes their days or hours per year by a dated version.
 *
 * - **A new type grants the year at once**: the staff under the Estatuto APS today get its days
 *   or hours by a grant Movement, as everyone does each 1 January after (Grants).
 * - **A new version takes effect from its «vigente desde»**, today or later, and after the type's
 *   newest version: what was already granted and counted keeps its version (ADR 0002).
 * - **Normativa lists every version**, as an establishment rule.
 *
 * @psalm-import-type RecursosHumanosLocalLeaveType from ResponseDefinitions
 */
class LocalLeaveTypes {
	/** The longest name «Nueva solicitud» and «Mis días» show. */
	private const NAME_LENGTH = 100;
	/** The most a year holds: its days, or its hours. */
	private const MOST_DAYS = 366;
	private const MOST_HOURS = 366 * 24;
	private const BASIS = 'Permiso local del establecimiento';

	private const NOT_HR = 'Solo Recursos Humanos agrega y cambia los permisos locales.';
	private const NAME = 'Escribe el nombre del permiso.';
	private const SAME_NAME = 'Ya hay un tipo de permiso con ese nombre.';
	private const MEASURE = 'Elige si se cuenta en días o en horas.';
	private const UNIT = 'Elige si se cuenta en días hábiles o en días corridos.';
	private const DAYS = 'Los días por año van de 0,5 a 366, en días enteros o medios días.';
	private const HOURS = 'Las horas por año van de 0,5 a 8784, en horas enteras o medias horas.';
	private const HALF_HOURS = 'Un permiso en horas no lleva medios días.';
	private const NO_TYPE = 'No encontramos ese permiso local.';
	private const FROM = 'Elige desde cuándo rige la nueva versión: hoy o un día posterior, porque lo ya concedido y contado no cambia.';
	private const AFTER = 'Ya hay una versión vigente desde el %s: la nueva rige desde un día posterior.';
	private const AT_ONCE = 'Otra persona acaba de cambiar los permisos locales: recarga la página e inténtalo de nuevo.';

	public function __construct(
		private RuleBook $rules,
		private Grants $grants,
		private Access $access,
		private ITimeFactory $time,
		private Audit $audit,
	) {
	}

	/** @return list<RecursosHumanosLocalLeaveType> every Local leave type, oldest first */
	public function all(): array {
		return array_map($this->view(...), $this->rules->localLeaveTypes());
	}

	/**
	 * An HR officer adds a Local leave type, in force from today; the staff under the Estatuto APS
	 * get this year's days or hours at once.
	 *
	 * @return RecursosHumanosLocalLeaveType
	 * @throws Forbidden the viewer is not an HR officer
	 * @throws Refused a field is missing, out of range or taken
	 */
	public function add(string $viewer, string $name, string $measure, string $unit, float $perYear, bool $halfDays, bool $lapses, bool $needsApproval): array {
		$this->hr($viewer);
		$name = trim($name);
		if ($name === '') {
			throw new Refused(self::NAME);
		}
		if (mb_strlen($name) > self::NAME_LENGTH) {
			throw new Refused(sprintf(Refused::LONG_NAME, self::NAME_LENGTH));
		}
		foreach ($this->rules->leaveTypes() as $type) {
			if (Text::fold($type->title()) === Text::fold($name)) {
				throw new Refused(self::SAME_NAME);
			}
		}
		$measure = Measure::tryFrom($measure) ?? throw new Refused(self::MEASURE);
		$unit = Unit::tryFrom($unit) ?? throw new Refused(self::UNIT);
		self::checkPerYear($perYear, $measure);
		if ($halfDays && $measure === Measure::Hours) {
			throw new Refused(self::HALF_HOURS);
		}

		$last = 0;
		foreach ($this->rules->localLeaveTypes() as $type) {
			$last = max($last, LocalLeaveType::numberOf($type->id()));
		}
		$today = Day::today($this->time);
		$version = new RuleVersion();
		$version->setRuleId(LocalLeaveType::PREFIX . ($last + 1));
		$version->setVersion(1);
		$version->setTitle($name);
		$version->setValue(json_encode(['perYear' => $perYear, 'unit' => $unit->value, 'measure' => $measure->value,
			'halfDays' => $halfDays, 'lapses' => $lapses, 'needsApproval' => $needsApproval], JSON_THROW_ON_ERROR));
		$version->setStartsOn($today);
		$this->write($version);
		$this->grants->dueForEveryone($today);
		$this->audit->log('Local leave type %s added', $version->getRuleId());
		return $this->view($this->local($version->getRuleId()));
	}

	/**
	 * An HR officer changes a Local leave type's days or hours per year by a new version, in force
	 * from $from.
	 *
	 * @return RecursosHumanosLocalLeaveType
	 * @throws Forbidden the viewer is not an HR officer
	 * @throws DoesNotExistException no such Local leave type
	 * @throws Refused $from is not today or later, nor after its newest version; or $perYear is out of range
	 */
	public function change(string $viewer, string $id, float $perYear, string $from): array {
		$this->hr($viewer);
		$type = $this->local($id);
		Day::of($from, self::FROM);
		if ($from < Day::today($this->time)) {
			throw new Refused(self::FROM);
		}
		$latest = $type->latest();
		if ($from <= $latest->getStartsOn()) {
			throw new Refused(sprintf(self::AFTER, Spanish::day($latest->getStartsOn())));
		}
		self::checkPerYear($perYear, $type->measure());

		$version = new RuleVersion();
		$version->setRuleId($id);
		$version->setVersion($latest->getVersion() + 1);
		$version->setTitle($latest->getTitle());
		$version->setValue(json_encode(['perYear' => $perYear] + $latest->value(), JSON_THROW_ON_ERROR));
		$version->setStartsOn($from);
		$this->write($version);
		$this->audit->log('Local leave type %s changed', $id);
		return $this->view($this->local($id));
	}

	/**
	 * Writes a version, an establishment rule with its days or hours in words; another officer's
	 * change at the same moment takes the same version number, and the database keeps only one.
	 *
	 * @throws Refused the version was taken meanwhile
	 */
	private function write(RuleVersion $version): void {
		$terms = $version->value();
		$version->setSummary(Spanish::quantity((float)$terms['perYear'], Measure::from($terms['measure']), Unit::from($terms['unit'])) . ' por año.');
		$version->setBasis(self::BASIS);
		$version->setEstablishmentRule(true);
		try {
			$this->rules->add($version);
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			throw new Refused(self::AT_ONCE);
		}
	}

	/** @throws DoesNotExistException no such Local leave type */
	private function local(string $id): LocalLeaveType {
		$type = $this->rules->leaveType($id);
		return $type instanceof LocalLeaveType ? $type : throw new DoesNotExistException(self::NO_TYPE);
	}

	/** @return RecursosHumanosLocalLeaveType */
	private function view(LocalLeaveType $type): array {
		return $type->view($this->rules->at($type->rule(), Day::today($this->time)));
	}

	/** @throws Forbidden the viewer is not an HR officer */
	private function hr(string $viewer): void {
		if (!$this->access->writes($viewer)) {
			throw new Forbidden(self::NOT_HR);
		}
	}

	/** @throws Refused not from 0,5 to a year's days or hours, in half steps */
	private static function checkPerYear(float $perYear, Measure $measure): void {
		$most = $measure === Measure::Hours ? self::MOST_HOURS : self::MOST_DAYS;
		if ($perYear < 0.5 || $perYear > $most || !Measure::inHalfSteps($perYear)) {
			throw new Refused($measure === Measure::Hours ? self::HOURS : self::DAYS);
		}
	}
}
