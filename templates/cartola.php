<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * The Cartola de días (recursos-humanos#124), which Statements renders into a PDF with dompdf: its
 * fields arrive written in Spanish, and p() escapes each one.
 *
 * @var array<string, mixed> $_
 */
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<style>
<?php require __DIR__ . '/pdf-style.php'; ?>
th { text-align: left; padding: 3pt 6pt 3pt 0; vertical-align: top; }
td { padding-right: 6pt; }
.date { width: 20%; }
</style>
</head>
<body>
<?php if ($_['establishment'] !== '') { ?>
<p class="establishment"><?php p($_['establishment']); ?></p>
<?php } ?>
<h1>Cartola de días <?php p($_['year']); ?></h1>
<p>Nombre <strong><?php p($_['name']); ?></strong></p>
<h2>Saldos</h2>
<table>
	<tr><th>Tipo de permiso</th><th>Periodo</th><th>Saldo</th><th>Disponible</th></tr>
<?php foreach ($_['balances'] as $balance) { ?>
	<tr><td><?php p($balance['type']); ?></td><td><?php p($balance['period']); ?></td><td><?php p($balance['balance']); ?></td><td><?php p($balance['available']); ?></td></tr>
<?php } ?>
</table>
<h2>Movimientos de <?php p($_['year']); ?></h2>
<?php if ($_['movements'] === []) { ?>
<p>Sin movimientos.</p>
<?php } else { ?>
<table>
	<tr><th class="date">Fecha</th><th>Movimiento</th><th>Permiso</th><th>Días</th><th>Quién y por qué</th></tr>
<?php foreach ($_['movements'] as $movement) { ?>
	<tr><td><?php p($movement['date']); ?></td><td><?php p($movement['kind']); ?></td><td><?php p($movement['type']); ?></td><td><?php p($movement['days']); ?></td><td><?php p($movement['why']); ?></td></tr>
<?php } ?>
</table>
<?php } ?>
<p class="hint">Emitida el <?php p($_['printed']); ?></p>
</body>
</html>
