#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# What the Receipt ships (recursos-humanos#1, Receipts; #21): dompdf, the pure-PHP library that
# renders its HTML into a PDF, with the two libraries it reads HTML and fonts with, and the suite's
# fonts. Each library is vendored into lib/Vendor with its namespace prefixed (Dompdf, FontLib and
# Masterminds → OCA\RecursosHumanos\Vendor\…), so it never meets another app's copy, and
# Nextcloud's own autoloader for OCA\RecursosHumanos\ loads it («IA»'s vendor-pdfparser.sh). The
# fonts are static TrueType instances, which dompdf embeds. Release tarballs carry only tracked
# files, so the result is committed; rerun this to move a pin: change its version or commit and its
# SHA256 together.
set -euo pipefail
cd "$(dirname "$0")/.."

DOMPDF=3.1.6
DOMPDF_SHA256=5a778fbcde0b47b53e3374aeb79bfc390cfcb84162e2623486fdfc97979aa07d
FONTLIB=1.0.2
FONTLIB_SHA256=eadf726426d1b54e5bf69c12f4532be97f4616d2cb4989f07569ce06df5371e8
HTML5=2.12.0
HTML5_SHA256=ef4a049b843a2b34290e772f2a51d05ce42b6b9702e39e7e95afecb3a22a290e
NUNITO=058bd7a2f33d6ad5ef1df985b3db403622016a8c
FRAUNCES=7ccdec31c6028118dce3e47fe864e3744460371d
# When this pin was made: the NOTICE dates the change by it, so a rerun gives the same files.
PINNED=2026-12-01
VENDOR=lib/Vendor

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

# fetch URL FILE SHA256: the file, refused unless it has that hash.
fetch() {
	curl -fsSL -o "$work/$2" "$1"
	echo "$3  $work/$2" | sha256sum -c --quiet -
}
fetch "https://codeload.github.com/dompdf/dompdf/tar.gz/refs/tags/v$DOMPDF" dompdf.tar.gz "$DOMPDF_SHA256"
fetch "https://codeload.github.com/dompdf/php-font-lib/tar.gz/refs/tags/$FONTLIB" fontlib.tar.gz "$FONTLIB_SHA256"
fetch "https://codeload.github.com/Masterminds/html5-php/tar.gz/refs/tags/$HTML5" html5.tar.gz "$HTML5_SHA256"
fetch "https://raw.githubusercontent.com/googlefonts/NunitoSans/$NUNITO/fonts/ttf/NunitoSans-Regular.ttf" NunitoSans-Regular.ttf \
	cfc5795f8333c94332ec2d2634056a9a7637484f89fa0f6f7d1a4efcfdfb0efa
fetch "https://raw.githubusercontent.com/googlefonts/NunitoSans/$NUNITO/fonts/ttf/NunitoSans-Bold.ttf" NunitoSans-Bold.ttf \
	9e031fc8f55dbc6ba253dae593f434dc52e1c0a838b4b66cd226cc6ca3463ebc
fetch "https://raw.githubusercontent.com/googlefonts/NunitoSans/$NUNITO/OFL.txt" NunitoSans-OFL.txt \
	efbb0c9e864cef973982d9a17567e6be5c3d1759695574586f3f18c7ecca064b
fetch "https://raw.githubusercontent.com/undercasetype/Fraunces/$FRAUNCES/fonts/ttf/Fraunces9pt-Bold.ttf" Fraunces-Bold.ttf \
	f27f6cf1c5f4454c257cbaa564199ef2e74462f55c43c9087b9a7636445a71cd
fetch "https://raw.githubusercontent.com/undercasetype/Fraunces/$FRAUNCES/OFL.txt" Fraunces-OFL.txt \
	bdf4c22802eaf804f998195871c6b8938aac2ac14b2d78a8bd66a6f1eced833b
for archive in dompdf fontlib html5; do
	tar -xzf "$work/$archive.tar.gz" -C "$work"
done
src_dompdf="$work/dompdf-$DOMPDF"
src_fontlib="$work/php-font-lib-$FONTLIB"
src_html5="$work/html5-php-$HTML5"

rm -rf "$VENDOR"
mkdir -p "$VENDOR/Dompdf/lib/fonts" "$VENDOR/FontLib" "$VENDOR/Masterminds" "$VENDOR/Fonts"

# dompdf: its src/ is the namespace's root, and Cpdf, the PDF writer its lib/ holds, joins it there.
# Its resources stay under lib/ beside them, without the DejaVu fonts, which the Receipt never uses.
cp -R "$src_dompdf/src/." "$VENDOR/Dompdf/"
cp "$src_dompdf/lib/Cpdf.php" "$VENDOR/Dompdf/Cpdf.php"
cp -R "$src_dompdf/lib/res" "$VENDOR/Dompdf/lib/res"
cp "$src_dompdf/lib/fonts/"*.afm "$src_dompdf/lib/fonts/installed-fonts.dist.json" "$VENDOR/Dompdf/lib/fonts/"
cp "$src_dompdf/VERSION" "$src_dompdf/LICENSE.LGPL" "$src_dompdf/AUTHORS.md" "$VENDOR/Dompdf/"
cp -R "$src_fontlib/src/FontLib/." "$VENDOR/FontLib/"
cp -R "$src_fontlib/maps" "$VENDOR/FontLib/maps"
cp "$src_fontlib/LICENSE" "$VENDOR/FontLib/LICENSE"
cp -R "$src_html5/src/." "$VENDOR/Masterminds/"
cp "$src_html5/LICENSE.txt" "$src_html5/CREDITS" "$VENDOR/Masterminds/"
cp "$work/NunitoSans-Regular.ttf" "$work/NunitoSans-Bold.ttf" "$work/Fraunces-Bold.ttf" "$VENDOR/Fonts/"
cp "$work/NunitoSans-OFL.txt" "$VENDOR/Fonts/NunitoSans-OFL.txt"
cp "$work/Fraunces-OFL.txt" "$VENDOR/Fonts/Fraunces-OFL.txt"

# Every spelling of the three namespaces, one backslash or two (a class name in a string), leading
# backslash or none, gets the prefix; a name inside another namespace keeps its own.
find "$VENDOR" -name '*.php' -exec perl -pi \
	-e 's/(?<![A-Za-z0-9_])(?<![A-Za-z0-9_]\\)(?<![A-Za-z0-9_]\\\\)(Dompdf|FontLib|Masterminds)(\\+)/OCA${2}RecursosHumanos${2}Vendor${2}${1}${2}/g;' \
	-e 's/^namespace (Dompdf|FontLib|Masterminds);/namespace OCA\\RecursosHumanos\\Vendor\\${1};/' {} +
! grep -rqE '(^|[^A-Za-z0-9_\\])\\?(Dompdf|FontLib|Masterminds)(\\+[A-Z]|;)' --include='*.php' "$VENDOR" \
	|| { echo "an unprefixed reference is left" >&2; exit 1; }

# The paths that climbed out of src/ to dompdf's root, or out of src/FontLib/ to font-lib's, now
# point into the new layout. Each must be there as written, or the copy is refused.
patch_path() {
	grep -qF "$2" "$VENDOR/$1" || { echo "$1: no «$2» to point into the new layout" >&2; exit 1; }
	FROM="$2" TO="$3" perl -pi -e 's/\Q$ENV{FROM}\E/$ENV{TO}/g' "$VENDOR/$1"
}
patch_path Dompdf/Options.php '__DIR__ . "/../"' '__DIR__'
patch_path Dompdf/Options.php "__DIR__ . '/../VERSION'" "__DIR__ . '/VERSION'"
patch_path Dompdf/Dompdf.php "__DIR__ . '/../VERSION'" "__DIR__ . '/VERSION'"
patch_path Dompdf/Image/Cache.php '__DIR__ . "/../../lib/res/' '__DIR__ . "/../lib/res/'
patch_path Dompdf/Cpdf.php "__DIR__ . '/fonts/" "__DIR__ . '/lib/fonts/"
patch_path Dompdf/Cpdf.php "__DIR__ . '/res/" "__DIR__ . '/lib/res/"
patch_path FontLib/AdobeFontMetrics.php '"/../../maps/' '"/maps/'
# font-lib names a font's type by the second part of its class name, the fifth once prefixed.
# shellcheck disable=SC2016 # the single-quoted PHP keeps its $ for PHP
patch_path FontLib/TrueType/File.php 'return $class_parts[1];' 'return $class_parts[4];'

cat > "$VENDOR/NOTICE" <<NOTICE
The libraries and fonts the Receipt of the Nextcloud app «Recursos Humanos» ships, copied by
scripts/vendor-receipt.sh in the app's source:

- dompdf $DOMPDF (https://github.com/dompdf/dompdf), in Dompdf/, under the GNU Lesser General
  Public License version 2.1 (Dompdf/LICENSE.LGPL); its authors are in Dompdf/AUTHORS.md.
- php-font-lib $FONTLIB (https://github.com/dompdf/php-font-lib), in FontLib/, under the GNU Lesser
  General Public License version 2.1 or later (FontLib/LICENSE).
- html5-php $HTML5 (https://github.com/Masterminds/html5-php), in Masterminds/, under the MIT
  licence (Masterminds/LICENSE.txt, Masterminds/CREDITS).
- Nunito Sans Regular and Bold (https://github.com/googlefonts/NunitoSans, commit $NUNITO) and
  Fraunces 9pt Bold (https://github.com/undercasetype/Fraunces, commit $FRAUNCES), in Fonts/,
  under the SIL Open Font License 1.1 (Fonts/NunitoSans-OFL.txt, Fonts/Fraunces-OFL.txt),
  unchanged.

Modified by APS Conecta on $PINNED: the namespaces Dompdf, FontLib and Masterminds are renamed
OCA\RecursosHumanos\Vendor\Dompdf, OCA\RecursosHumanos\Vendor\FontLib and
OCA\RecursosHumanos\Vendor\Masterminds in every file, so that they never meet another app's copy;
dompdf's src/ and lib/Cpdf.php share one folder, and php-font-lib's src/FontLib/ and maps/ another,
so the paths that reached dompdf's root and font-lib's maps/ are changed to match, and font-lib's
TrueType\File::getFontType() reads the type from the prefixed class name; dompdf's DejaVu
fonts and its mustRead.html are left out. Nothing else is changed. dompdf's php-svg-lib, which
only draws SVG images, is not shipped: the Receipt draws none.
NOTICE
echo "dompdf $DOMPDF, php-font-lib $FONTLIB, html5-php $HTML5 and the suite's fonts vendored into $VENDOR"
