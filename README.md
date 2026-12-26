# Recursos Humanos

«Recursos Humanos»: el registro oficial del feriado legal, los días administrativos y los demás permisos del personal, según la Ley 19.378.

[![Estado de CI](https://github.com/APS-Conecta/recursos-humanos/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/APS-Conecta/recursos-humanos/actions/workflows/ci.yml)
[![Última versión](https://img.shields.io/github/v/release/APS-Conecta/recursos-humanos)](https://github.com/APS-Conecta/recursos-humanos/releases/latest)
[![Licencia AGPL-3.0-or-later](https://img.shields.io/badge/licencia-AGPL--3.0--or--later-blue)](LICENSE)

![Captura de pantalla de Recursos Humanos](https://aps-conecta.github.io/documentation/_images/recursos-humanos.png)

## Qué hace

- Una persona pide su feriado legal, sus días administrativos y los demás permisos de la Ley 19.378; su jefatura directa decide la solicitud por delegación del Director/a, y Recursos Humanos registra la aprobada: solo entonces cambia el saldo.
- El saldo es la suma de movimientos fechados que no se borran; un año cerrado no recibe movimientos, y una corrección que cae en él se escribe en el año que sigue al último año cerrado.
- Cuenta los días hábiles sin los fines de semana ni los días feriados nacionales, regionales y locales; la lista nacional viaja con la aplicación, y la revisión en línea le suma los días que se anuncian tarde.
- Después de una escritura por la API v1 o de un movimiento escrito, reescribe la planilla de respaldo «Planilla de respaldo.xlsx» en la carpeta de equipo `Unidades/Recursos Humanos`; al registrar una solicitud, genera su comprobante en PDF.
- Ofrece a otras aplicaciones la API OCS v1, descrita en `openapi.json`, y emite eventos de Nextcloud en los cambios de estado de una solicitud y en los movimientos escritos, que la aplicación `webhook_listeners` de Nextcloud puede reenviar a otros sistemas.

## Estructura

```text
.github/            flujos de CI y de publicación de versiones
appinfo/            manifiesto de la aplicación (info.xml)
changelog.d/        notas de los cambios sin publicar, una por incidencia, en inglés
docs/               decisiones (ADR), reglas de la Ley 19.378 con sus fuentes y guías para agentes
img/                íconos de la aplicación
lib/                servidor en PHP: API OCS, solicitudes, movimientos, planilla de respaldo y comprobante
scripts/            generador de openapi.json y copia de las bibliotecas del comprobante
seeds/              versiones de la norma y días feriados nacionales que viajan con la aplicación
src/                interfaz en Vue
templates/          plantillas PHP de la página y del comprobante
tests/              compuertas estáticas (unit/) y batería contra la instancia desechable (seam/)
vendor/             copia de aps-common
AGENTS.md           reglas de trabajo del repositorio, en inglés
CHANGELOG.md        registro de cambios, en inglés
CONTEXT.md          vocabulario del dominio, en inglés con su nombre en español
Makefile            pruebas, estilo, instancia de desarrollo y openapi.json
NOVEDADES.md        novedades de cada versión, en español
compose.dev.yaml    instancia desechable de Nextcloud 34 y PostgreSQL 18
openapi.json        descripción de la API OCS, generada desde el controlador
```

## Requisitos

- Nextcloud 34 con PHP 8.2 a 8.5, que declara `appinfo/info.xml`.
- La aplicación Carpetas de equipo y una carpeta de equipo montada en `Unidades/Recursos Humanos`, para la planilla de respaldo y la copia de los comprobantes.
- Los grupos de cargo `role-recursos-humanos`, `role-director-cesfam` y `role-subdirector-jefe-tecnico`, y el grupo `cat-jefaturas`, que crea el Provisionador de la suite.
- Para instalar a mano: `curl`, `signify-openbsd` (en otras distribuciones, `signify`) y `sha256sum`.
- Para desarrollar: Docker con Compose, GNU Make y Node.js 20, 22 o 24 con npm (`engines` de `package.json`); las pruebas estáticas corren en un contenedor con PHP 8.2 (`Dockerfile.test`).

## Instalación

**En la suite:** [gestion-aio](https://github.com/APS-Conecta/gestion-aio) instala «Recursos Humanos» cuando se marca en el paso «Revisar» de su asistente, que la ofrece desactivada; su Provisionador crea los grupos y la carpeta de equipo, y escribe el nombre del establecimiento.

**En un Nextcloud 34 existente**, desde la última versión firmada:

```bash
base=https://github.com/APS-Conecta/recursos-humanos/releases/latest/download
curl -fsSL -O "$base/recursos_humanos.tar.gz" -O "$base/info.xml" -O "$base/SHA256SUMS" -O "$base/SHA256SUMS.minisig"
curl -fsSL -O https://raw.githubusercontent.com/APS-Conecta/gestion-aio/main/aps/provisionador/apps.pub
signify-openbsd -V -p apps.pub -m SHA256SUMS -x SHA256SUMS.minisig
sha256sum -c SHA256SUMS
nc=/var/www/nextcloud    # la carpeta de Nextcloud
sudo tar -xzf recursos_humanos.tar.gz -C "$nc/apps"
sudo chown -R www-data:www-data "$nc/apps/recursos_humanos"
sudo -u www-data php "$nc/occ" app:enable recursos_humanos
sudo systemctl restart apache2    # o el servicio PHP-FPM que sirva Nextcloud
```

El servicio web se reinicia porque, donde APCu es la caché local, sus procesos guardan ahí las rutas y las aplicaciones habilitadas, y `occ` no las renueva. El comprobante lleva el nombre del establecimiento:

```bash
sudo -u www-data php "$nc/occ" config:app:set recursos_humanos establishment --value="<nombre del establecimiento>"
```

La planilla de respaldo, además, necesita un trabajador que corra su reescritura al menos una vez por minuto; la orden termina a los 30 segundos, y el servicio que la corre la vuelve a lanzar:

```bash
sudo -u www-data php "$nc/occ" background-job:worker -t 30 'OCA\RecursosHumanos\BackgroundJob\RecordSheetRewrite'
```

## Inicio rápido de desarrollo

1. Clonar `aps-common` junto a este repositorio: `git clone --depth 1 https://github.com/APS-Conecta/aps-common.git ../aps-common`.
2. Comprobar que las copias de `aps-common` están al día: `make aps-drift`.
3. Instalar las dependencias de JavaScript: `npm ci`.
4. Revisar el estilo del JavaScript y de Vue: `npm run lint-js`.
5. Compilar el paquete de `js/` y comprobar que existe: `make bundles`.
6. Revisar el estilo del código y correr las compuertas estáticas: `make test`.
7. Levantar la instancia desechable en `http://localhost:8086`: `make deps && make instance-up`.
8. Correr la batería contra la instancia: `make test-seam`.
9. Regenerar `openapi.json` y comprobar que no cambia: `make openapi && git diff --exit-code openapi.json`.
10. Eliminar la instancia y sus volúmenes: `make instance-clean`.

## Publicación de versiones

1. Fijar la versión nueva, por ejemplo `0.2.0`, en `appinfo/info.xml` y en `package.json`:

   ```bash
   sed -i 's|<version>[^<]*</version>|<version>0.2.0</version>|' appinfo/info.xml
   npm version 0.2.0 --no-git-tag-version
   ```

2. Regenerar `openapi.json` con la instancia levantada: `make openapi`.
3. Reunir las notas de `changelog.d/` en una sección `[0.2.0]` de `CHANGELOG.md` con la fecha, agrupadas por su título (`### Added`, `### Changed`, `### Fixed` o `### Removed`), borrar esos archivos, escribir en `NOVEDADES.md` la sección `## 0.2.0 - AAAA-MM-DD` con lo que nota una persona (sin ella, `release.yml` falla), y fusionar el cambio en `main` por pull request.
4. Crear y subir la etiqueta:

   ```bash
   git tag -a v0.2.0 -m 'Recursos Humanos 0.2.0'
   git push origin v0.2.0
   ```

5. Aprobar la ejecución que espera en el entorno `release`. `.github/workflows/release.yml` comprueba que la etiqueta sea `v` más la versión de `info.xml`, firma `SHA256SUMS` y publica `recursos_humanos.tar.gz`, `info.xml`, `SHA256SUMS` y `SHA256SUMS.minisig`.

## Documentación

- [Referencia para desarrollo](https://aps-conecta.github.io/documentation/desarrollo/recursos-humanos.html): la API OCS, sus rechazos y los límites.
- [Guía de uso](https://aps-conecta.github.io/documentation/usuario/recursos-humanos.html): las vistas, con las palabras de la pantalla.
- [Guía de administración](https://aps-conecta.github.io/documentation/administracion/recursos-humanos.html): los requisitos, los grupos, los trabajos en segundo plano, los comandos `occ`, los eventos y el registro de auditoría.
- [Novedades](https://aps-conecta.github.io/documentation/proyecto/novedades/recursos-humanos.html): los cambios de las versiones que ve quien usa la aplicación.

## Licencia

AGPL-3.0-or-later ([`LICENSE`](LICENSE)). Las bibliotecas y fuentes que el comprobante trae en `lib/Vendor` tienen sus avisos en `lib/Vendor/NOTICE`, y los de la organización están en el [aviso legal](https://aps-conecta.github.io/documentation/aviso.html).
