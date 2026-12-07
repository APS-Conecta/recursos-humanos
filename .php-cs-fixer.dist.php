<?php

declare(strict_types=1);

// Nextcloud's coding standard, as its README sets it up (rule 13 of «Estándares de código»).
require_once './vendor/autoload.php';

use Nextcloud\CodingStandard\Config;

$config = new Config();
$config
	->getFinder()
	->ignoreVCSIgnored(true)
	->notPath('build')
	->notPath('l10n')
	// Dompdf and its libraries, vendored and prefixed by scripts/vendor-receipt.sh.
	->notPath('lib/Vendor')
	->notPath('src')
	// aps-common's stub, copied by make aps-sync.
	->notPath('tests/stubs/OC/Hooks/Emitter.php')
	->notPath('vendor')
	->in(__DIR__);
return $config;
