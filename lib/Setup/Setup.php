<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Setup;

use OCA\RecursosHumanos\Access\Access;
use OCA\RecursosHumanos\Forbidden;
use OCA\RecursosHumanos\Requests\Deciders;

/** «Puesta en marcha» (recursos-humanos#111, Setup): what still stops people from asking, and who fixes each gap. */
class Setup {
	private const ONLY_READERS = 'Solo Recursos Humanos o un administrador de Nextcloud leen la puesta en marcha.';
	private const NO_MEMBER = 'Nadie está en el grupo %s: un administrador de Nextcloud debe agregar %s.';
	private const NO_DELEGATION = 'No hay una delegación registrada: la registra quien está encargado de Recursos Humanos, en «Delegación».';

	public function __construct(
		private Access $access,
		private Deciders $deciders,
	) {
	}

	/**
	 * @return list<string> one line per gap, none once nothing is missing
	 * @throws Forbidden neither an HR officer nor an administrator
	 */
	public function lines(string $viewer): array {
		if (!$this->access->readsSetup($viewer)) {
			throw new Forbidden(self::ONLY_READERS);
		}
		$lines = [];
		if ($this->access->hrOfficers() === []) {
			$lines[] = sprintf(self::NO_MEMBER, $this->access->groupLabel(Access::HR_OFFICER_GROUP), 'a quien está encargado de Recursos Humanos');
		}
		if ($this->access->directors() === []) {
			$lines[] = sprintf(self::NO_MEMBER, $this->access->groupLabel(Access::DIRECTOR_GROUP), 'al Director/a');
		}
		if ($this->deciders->delegation() === null) {
			$lines[] = self::NO_DELEGATION;
		}
		return $lines;
	}
}
