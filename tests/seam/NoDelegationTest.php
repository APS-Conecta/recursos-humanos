<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Tests\Seam;

/**
 * While no Delegation is recorded (recursos-humanos#119), a person's Jefatura and any Stand-in named
 * for them are passed over: the Director decides, or the Subdirector when the Director is away, and
 * recording the Delegation hands the waiting Requests over. The Delegation is never removed, so this
 * class needs an instance with none: it runs first in its part (phpunit.seam.xml). It also reads the
 * «Puesta en marcha» line of a missing Delegation, which SetupTest, running after it, cannot.
 */
class NoDelegationTest extends SeamTestCase {
	public function testUntilTheDelegationIsRecordedTheDirectorOrTheSubdirectorDecidesAndThenTheJefaturaOrStandIn(): void {
		$officer = $this->inCargo('role-recursos-humanos');
		self::assertNull(self::ocs($officer, 'GET', self::APP . '/settings/delegation')['data']['delegation'], 'needs a fresh instance');
		$director = $this->inCargo('role-director-cesfam');
		self::assertSame(['No hay una delegación registrada: la registra quien está encargado de Recursos Humanos, en «Delegación».'], self::setupLines($officer));
		self::completes($officer, $director);
		$subdirector = $this->inCargo('role-subdirector-jefe-tecnico');
		self::completes($officer, $subdirector);
		$covered = self::person();
		self::completes($officer, $covered);
		$standIn = self::person();
		self::completes($officer, $standIn);
		$person = self::person();
		self::completes($officer, $person, ['jefatura' => $covered]);
		$jefatura = self::person();
		$other = self::person();
		self::completes($officer, $other, ['jefatura' => $jefatura]);
		self::assertSame(201, self::names($officer, $covered, ['standIn' => $standIn, 'from' => self::today(), 'to' => self::thisYear() . '-12-31'])['status']);
		$asks = static fn (string $who, int $day): int => self::asks($who, 'administrativeDay', self::march(1, $day), self::march(1, $day))['data']['request']['id'];

		self::assertSame(['director', [$director], null], self::decider($person));
		self::assertSame(['director', [$director], null], self::decider($other));
		$withStandIn = $asks($person, 0);
		$withJefatura = $asks($other, 0);
		foreach ([$withStandIn, $withJefatura] as $id) {
			self::assertContains($id, self::toDecide($director));
			self::assertNotNull(self::notification($director, $id));
		}
		self::assertSame([], array_merge(self::toDecide($covered), self::toDecide($standIn), self::toDecide($jefatura)));
		self::assertNull(self::notification($standIn, $withStandIn));
		self::assertNull(self::notification($jefatura, $withJefatura));
		$answer = self::ocs($jefatura, 'POST', self::APP . "/requests/$withJefatura/approval");
		self::assertSame([403, 'Esta solicitud no la decides tú: la decide la jefatura directa de la persona o quien la subroga; sin jefatura o mientras Recursos Humanos no registre la delegación, el Director/a o, si falta, el Subdirector/a.'], [$answer['status'], $answer['data']['message'] ?? null]);
		self::assertSame(404, self::ocs($standIn, 'POST', self::APP . "/requests/$withStandIn/approval")['status']);
		$decided = self::ocs($director, 'POST', self::APP . '/requests/' . $asks($person, 1) . '/approval')['data']['request'];
		self::assertSame(['kind' => 'approved', 'actor' => $director, 'capacity' => 'director', 'delegation' => null, 'note' => null], self::trail($decided)[1]);

		self::assertSame(201, self::recordsSickLeave($officer, ['uid' => $director, 'from' => self::today(), 'to' => self::today()])['status']);

		self::assertSame(['subdirector', [$subdirector], null], self::decider($person));
		$later = $asks($other, 1);
		self::assertNotNull(self::notification($subdirector, $later));
		self::assertSame([], array_diff([$withStandIn, $withJefatura, $later], self::toDecide($subdirector)));

		self::assertSame(201, self::ocs($officer, 'POST', self::APP . '/settings/delegation', ['number' => '119', 'date' => self::thisYear() . '-01-01'])['status']);

		self::assertSame([], self::setupLines($officer));

		self::assertSame(['standIn', [$standIn], $covered], self::decider($person));
		self::assertSame(['delegation', [$jefatura], null], self::decider($other));
		self::assertSame([$withStandIn], self::toDecide($standIn));
		self::assertSame([$withJefatura, $later], self::toDecide($jefatura));
		self::assertSame([], array_intersect([$withStandIn, $withJefatura, $later], self::toDecide($subdirector)));
		self::assertSame(201, self::ocs($standIn, 'POST', self::APP . "/requests/$withStandIn/approval")['status']);
		self::assertSame(201, self::ocs($jefatura, 'POST', self::APP . "/requests/$withJefatura/approval")['status']);
	}
}
