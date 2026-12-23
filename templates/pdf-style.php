<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * The page and type every PDF of this app shares, inside its <style>.
 *
 * @var array<string, mixed> $_
 */
?>
@font-face { font-family: "Nunito Sans"; font-weight: normal; src: url("file://<?php p($_['fonts']); ?>/NunitoSans-Regular.ttf"); }
@font-face { font-family: "Nunito Sans"; font-weight: bold; src: url("file://<?php p($_['fonts']); ?>/NunitoSans-Bold.ttf"); }
@font-face { font-family: "Fraunces"; font-weight: bold; src: url("file://<?php p($_['fonts']); ?>/Fraunces-Bold.ttf"); }
@page { margin: 2cm; }
body { font-family: "Nunito Sans"; font-size: 10.5pt; }
h1 { font-family: "Fraunces"; font-weight: bold; font-size: 18pt; margin: 0 0 4pt; }
h2 { font-size: 12pt; margin: 18pt 0 6pt; }
.establishment { font-weight: bold; margin: 0 0 12pt; }
table { width: 100%; border-collapse: collapse; }
td { padding: 3pt 0; vertical-align: top; }
.hint { font-size: 9pt; }
