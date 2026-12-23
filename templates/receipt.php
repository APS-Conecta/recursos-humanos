<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * The Receipt (recursos-humanos#21), which Receipts renders into a PDF with dompdf: its fields
 * arrive written in Spanish, and p() escapes each one.
 *
 * @var array<string, mixed> $_
 */
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<style>
@font-face { font-family: "Nunito Sans"; font-weight: normal; src: url("file://<?php p($_['fonts']); ?>/NunitoSans-Regular.ttf"); }
@font-face { font-family: "Nunito Sans"; font-weight: bold; src: url("file://<?php p($_['fonts']); ?>/NunitoSans-Bold.ttf"); }
@font-face { font-family: "Fraunces"; font-weight: bold; src: url("file://<?php p($_['fonts']); ?>/Fraunces-Bold.ttf"); }
@page { margin: 2cm; }
body { font-family: "Nunito Sans"; font-size: 10.5pt; }
h1 { font-family: "Fraunces"; font-weight: bold; font-size: 18pt; margin: 0 0 4pt; }
h2 { font-size: 12pt; margin: 18pt 0 6pt; }
.establishment { font-weight: bold; margin: 0 0 12pt; }
table { width: 100%; border-collapse: collapse; }
th { text-align: left; width: 32%; padding: 3pt 8pt 3pt 0; vertical-align: top; }
td { padding: 3pt 0; vertical-align: top; }
ol { margin: 0; padding-left: 16pt; }
li { margin-bottom: 6pt; }
.hint { font-size: 9pt; }
.signatures { margin-top: 64pt; }
.signatures td { width: 33%; padding: 0 10pt; text-align: center; vertical-align: top; }
.line { border-top: 1px solid; padding-top: 4pt; }
</style>
</head>
<body>
<?php if ($_['establishment'] !== '') { ?>
<p class="establishment"><?php p($_['establishment']); ?></p>
<?php } ?>
<h1>Comprobante de permiso</h1>
<p class="hint">Folio <?php p($_['folio']); ?></p>
<table>
	<tr><th>Nombre</th><td><?php p($_['name']); ?></td></tr>
<?php if ($_['writtenSignature'] !== '') { ?>
	<tr><th>Firma escrita</th><td><?php p($_['writtenSignature']); ?></td></tr>
<?php } ?>
	<tr><th>Cargo</th><td><?php p($_['cargo'] === '' ? '—' : $_['cargo']); ?></td></tr>
	<tr><th>Tipo de permiso</th><td><?php p($_['leaveType']); ?></td></tr>
	<tr><th>Fechas</th><td><?php p($_['dates']); ?></td></tr>
	<tr><th>Días contados</th><td><?php p($_['days']); ?></td></tr>
<?php if ($_['skipped'] !== '') { ?>
	<tr><th>No se cuentan</th><td><?php p($_['skipped']); ?></td></tr>
<?php } ?>
<?php if ($_['after'] !== []) { ?>
	<tr><th>Saldo después del registro</th><td><?php foreach ($_['after'] as $line) { ?><div><?php p($line); ?></div><?php } ?></td></tr>
<?php } ?>
<?php if ($_['outsideDocument'] !== '') { ?>
	<tr><th>Documento externo</th><td><?php p($_['outsideDocument']); ?></td></tr>
<?php } ?>
</table>
<h2>Recorrido</h2>
<ol>
<?php foreach ($_['trail'] as $step) { ?>
	<li>
		<div><strong><?php p($step['what']); ?></strong></div>
		<div class="hint"><?php p($step['when']); ?></div>
<?php if ($step['delegation'] !== '') { ?>
		<div class="hint"><?php p($step['delegation']); ?></div>
<?php } ?>
<?php foreach ($step['marks'] as $mark) { ?>
		<div><?php p($mark); ?></div>
<?php } ?>
<?php if ($step['note'] !== '') { ?>
		<div><?php p($step['note']); ?></div>
<?php } ?>
	</li>
<?php } ?>
</ol>
<table class="signatures">
	<tr>
		<td><div class="line">Funcionario/a</div><div class="hint"><?php p($_['name']); ?></div></td>
		<td><div class="line">Jefatura directa</div></td>
		<td><div class="line">Director/a</div></td>
	</tr>
</table>
</body>
</html>
