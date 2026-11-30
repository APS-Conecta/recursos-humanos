<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos;

use RuntimeException;

/** The caller may not do this (recursos-humanos#1 Access: only HR writes, and only an administrator picks the Overview groups), with the reason in Spanish. */
class Forbidden extends RuntimeException {
}
