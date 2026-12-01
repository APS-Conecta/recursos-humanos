<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

// The dev compose's webhook sink (compose.dev.yaml, recursos-humanos#23), served by PHP's built-in
// server: a POST's body is kept, one per line, and a GET answers every body kept, oldest first, as
// one JSON list.
$kept = sys_get_temp_dir() . '/received.jsonl';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	file_put_contents($kept, str_replace("\n", ' ', (string)file_get_contents('php://input')) . "\n", FILE_APPEND | LOCK_EX);
	http_response_code(204);
	return;
}
header('Content-Type: application/json');
echo '[' . implode(',', array_filter(explode("\n", is_file($kept) ? (string)file_get_contents($kept) : ''))) . ']';
