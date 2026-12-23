<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * «Puesta en marcha» (recursos-humanos#111, #120): HR officers and administrators read what still
 * stops people from asking, each line saying who fixes it, and a fixed line disappears. The
 * Delegation line is NoDelegationTest's: a Delegation is never removed, and that class records it
 * first (phpunit.seam.xml).
 */
class SetupTest extends SeamTestCase {
	private const SETUP = self::APP . '/settings/setup';
	private const GROUPS = ['role-recursos-humanos' => 'Encargados de Recursos Humanos', 'role-director-cesfam' => 'Dirección del CESFAM'];
	private const NO_OFFICER = 'Nadie está en el grupo «Encargados de Recursos Humanos» (role-recursos-humanos): un administrador de Nextcloud debe agregar a quien está encargado de Recursos Humanos.';
	private const NO_DIRECTOR = 'Nadie está en el grupo «Dirección del CESFAM» (role-director-cesfam): un administrador de Nextcloud debe agregar al Director/a.';

	public static function setUpBeforeClass(): void {
		// The instance makes its cargo groups without a name of their own; a name unlike the id shows which one a line says.
		foreach (self::GROUPS as $id => $name) {
			self::occ('group:delete', $id);
			self::occ('group:add', '--display-name', $name, $id);
		}
	}

	public static function tearDownAfterClass(): void {
		foreach (array_keys(self::GROUPS) as $id) {
			self::occ('group:delete', $id);
			self::occ('group:add', $id);
		}
		parent::tearDownAfterClass();
	}

	public function testOnlyHrOfficersAndAdministratorsReadPuestaEnMarcha(): void {
		$admin = self::administrator();
		$overview = self::group('overview');
		$member = self::person();
		self::joins($member, $overview);
		self::assertSame(200, self::ocs($admin, 'POST', self::OVERVIEW_GROUPS, ['groups' => [$overview]])['status']);

		try {
			foreach ([self::person(), $member, $this->inCargo('role-director-cesfam'), $this->inCargo('role-subdirector-jefe-tecnico')] as $other) {
				self::assertSame(403, self::ocs($other, 'GET', self::SETUP)['status']);
			}
			self::assertSame(200, self::ocs($admin, 'GET', self::SETUP)['status']);
			self::assertSame(200, self::ocs($this->inCargo('role-recursos-humanos'), 'GET', self::SETUP)['status']);
		} finally {
			self::ocs($admin, 'POST', self::OVERVIEW_GROUPS, ['groups' => []]);
			self::occ('group:delete', $overview);
		}
	}

	public function testEachLineShowsExactlyWhileItsGapExistsAndNamesWhoFixesIt(): void {
		$admin = self::administrator();
		self::assertSame([self::NO_OFFICER, self::NO_DIRECTOR], self::setupLines($admin));

		$disabled = $this->inCargo('role-recursos-humanos');
		self::occ('user:disable', $disabled);
		self::assertSame([self::NO_OFFICER, self::NO_DIRECTOR], self::setupLines($admin), 'a disabled account fixes nothing');

		$officer = $this->inCargo('role-recursos-humanos');
		self::assertSame([self::NO_DIRECTOR], self::setupLines($officer));

		$this->inCargo('role-director-cesfam');
		self::assertSame([], self::setupLines($officer));

		self::occ('group:removeuser', 'role-recursos-humanos', $officer);
		self::assertSame([self::NO_OFFICER], self::setupLines($admin), 'the line returns with its gap');
	}
}
