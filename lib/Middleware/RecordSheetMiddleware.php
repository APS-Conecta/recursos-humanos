<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\RecursosHumanos\Middleware;

use OCA\RecursosHumanos\BackgroundJob\RecordSheetRewrite;
use OCA\RecursosHumanos\Controller\ApiController;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\BackgroundJob\IJobList;
use OCP\IRequest;

/**
 * Queues the Record sheet's rewrite (RecordSheetRewrite) after every API v1 call that may have
 * changed something: any but a GET that the app answered without a refusal.
 */
class RecordSheetMiddleware extends Middleware {
	public function __construct(
		private IRequest $request,
		private IJobList $jobs,
	) {
	}

	public function afterController($controller, $methodName, Response $response): Response {
		if ($controller instanceof ApiController && $this->request->getMethod() !== 'GET' && $response->getStatus() < 400) {
			$this->jobs->add(RecordSheetRewrite::class);
		}
		return $response;
	}
}
