<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\AppInfo;

use OCA\RecursosHumanos\Dashboard\MyDaysWidget;
use OCA\RecursosHumanos\Events\RequestAcknowledged;
use OCA\RecursosHumanos\Events\RequestCancellationRegistered;
use OCA\RecursosHumanos\Events\RequestDecided;
use OCA\RecursosHumanos\Events\RequestRegistered;
use OCA\RecursosHumanos\Events\RequestSubmitted;
use OCA\RecursosHumanos\Listener\AbsenceChanged;
use OCA\RecursosHumanos\Listener\AccountCreated;
use OCA\RecursosHumanos\Listener\AccountRenamed;
use OCA\RecursosHumanos\Middleware\RecordSheetMiddleware;
use OCA\RecursosHumanos\Notification\Notifier;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\User\Events\UserChangedEvent;
use OCP\User\Events\UserCreatedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'recursos_humanos';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerNotifierService(Notifier::class);
		$context->registerMiddleware(RecordSheetMiddleware::class);
		$context->registerDashboardWidget(MyDaysWidget::class);
		$context->registerEventListener(UserCreatedEvent::class, AccountCreated::class);
		$context->registerEventListener(UserChangedEvent::class, AccountRenamed::class);
		// The changes that make or end an absence; a holiday added or removed waits for the hourly job.
		foreach ([RequestSubmitted::class, RequestDecided::class, RequestRegistered::class, RequestAcknowledged::class, RequestCancellationRegistered::class] as $event) {
			$context->registerEventListener($event, AbsenceChanged::class);
		}
		// Everything in this app is autowired, plus one autoload rule: aps-common ships as the
		// committed vendor/aps/common/src subtree (aps-common ADR 0001), and vendor/autoload.php is
		// not committed, so its namespace is mapped here. In dev and tests the composer autoloader
		// is registered earlier and wins; this is the production path (Estadística's, verbatim).
		$apsSrc = __DIR__ . '/../../vendor/aps/common/src';
		if (is_dir($apsSrc)) {
			spl_autoload_register(static function (string $class) use ($apsSrc): void {
				if (str_starts_with($class, 'APS\\Common\\')) {
					$file = $apsSrc . '/' . str_replace('\\', '/', substr($class, strlen('APS\\Common\\'))) . '.php';
					if (is_file($file)) {
						require_once $file;
					}
				}
			});
		}
	}

	public function boot(IBootContext $context): void {
	}
}
