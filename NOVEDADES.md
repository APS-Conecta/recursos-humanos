<!-- SPDX-FileCopyrightText: 2026 APS Conecta -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
# Novedades de Recursos Humanos

## 0.4.1 - 2026-12-26

- La aplicación empieza con el indicador de carga de Nextcloud. Si no ha empezado en 20 segundos, una línea dice que no se pudo cargar y qué hacer.
- Cada espera muestra ese mismo indicador, y el botón que guarda, envía o descarga muestra uno pequeño hasta que llega la respuesta.
- La vista previa de «Carga inicial» y la de una planilla de respaldo corregida nombran la jefatura de cada fila que la cambia, antes y después.
- En «Permisos locales», cada tipo tiene su propio formulario para una versión nueva: abrir, guardar o cancelar uno conserva lo que escribiste en los otros.
- En el teléfono, las etiquetas de una solicitud en «Por decidir» y «Por registrar» quedan dentro de su tarjeta.
- Los totales de la planilla de respaldo siguen un feriado agregado o quitado sin esperar un reinicio.
- Si descargas la planilla de respaldo mientras la aplicación la reescribe, la descarga llega completa.

## 0.4.0 - 2026-12-25

- «Carga inicial» propone la jefatura de cada persona sin una: la de su sector o unidad. Recursos Humanos la confirma, la cambia o la borra en la planilla antes de «Guardar».
- «Ajustes» muestra sus datos aunque lo abras desde un enlace directo.
- Los días que vuelven por un feriado se llaman «Devolución por feriado» en «Mis días» y en la ficha, igual que en la cartola.
- La planilla de respaldo y las tareas automáticas conocen un permiso local recién agregado sin esperar un reinicio.

## 0.3.0 - 2026-12-23

- Antes de actualizar: la actualización borra el RUT y los nombres y apellidos escritos en cada ficha. La ficha se identifica por la cuenta y muestra su nombre.
- Antes de actualizar, si conectaste otro sistema: la API v1 cambia una sola vez. Las rutas de personas usan la cuenta en lugar del RUT, y pedir días exige `givenNames` y `surnames`.
- Cada cuenta habilitada tiene su ficha sin que nadie la cree. Recursos Humanos la corrige.
- Cada solicitud lleva una firma escrita, con «Nombres» y «Apellidos», que sale en el comprobante.
- «Descargar cartola» entrega un PDF con los saldos y los movimientos de un año.
- Quien decide ve «También ausentes esos días»: quiénes más de su equipo faltan en esas fechas.
- La plataforma muestra «Ausente hasta el …» durante una ausencia, sin el motivo.
- Una solicitud que espera dos días hábiles recuerda una vez a quien debe decidirla o registrarla.
- Recursos Humanos puede corregir el servicio anterior y el turno de una persona, y «Carga inicial» corrige muchas fichas a la vez.
- Mientras no se registre la delegación, decide el Director/a, o el Subdirector/a si está ausente. «Puesta en marcha», en «Ajustes», dice qué falta para empezar.
- En el recuadro «Mis días», «Pedir días» abre la solicitud.

## 0.2.0 - 2026-12-22

- El recuadro «Mis días» muestra en Inicio tu próxima ausencia y tus días disponibles. Si eres jefatura, muestra también lo que espera tu decisión y quién falta hoy.

## 0.1.3 - 2026-12-19

Sin cambios visibles.

## 0.1.2 - 2026-12-19

Sin cambios visibles.

## 0.1.1 - 2026-12-08

- La aplicación ya no cambia los permisos que otros grupos tienen sobre la carpeta `Unidades/Recursos Humanos`. Solo cambia los del cargo Recursos Humanos y los de los «Grupos con vista general».
- Un grupo que quitas de los «Grupos con vista general» pierde su permiso sobre esa carpeta.

## 0.1.0 - 2026-12-03

Primera versión publicada.

- Pides el feriado legal, los días administrativos y los demás permisos en «Nueva solicitud», ves tus saldos en «Mis días» y sigues cada solicitud en «Mis solicitudes».
- La jefatura, o quien la subroga, decide en «Por decidir» y ve a su equipo en «Mi equipo».
- Recursos Humanos registra lo aprobado en «Por registrar» y completa las fichas en «Personal».
- Al registrar una solicitud, su «Comprobante» queda listo para descargar en PDF.
- Una persona a honorarios informa su ausencia con «Aviso de ausencia».
- Las jefaturas y la dirección ven las ausencias registradas en el calendario «Ausencias del personal», sin el motivo.
- En «Ajustes», Recursos Humanos agrega permisos locales y días feriados, y carga las fichas desde un Excel con «Carga inicial».
