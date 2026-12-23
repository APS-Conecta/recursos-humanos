<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# 7. The account is the person key

Accepted, 2026-12-23.

The Nextcloud account keys each person's record and every reference to it: the API v1, the events, the Receipt, the
Record sheet, the Initial load and the audit lines. Nextcloud account ids do not change, no outside system knows the
RUT, and days do not need it, so the app keeps no RUT. A later use that needs the RUT, such as ratings or career
scores, decides it again then. Supersedes [ADR 0006](0006-rut-is-the-person-key.md).

The owner made this a one-time exception to «API v1 only grows»: the person routes of v1 take the account id where
they took the RUT.

## Considered Options

- The RUT (ADR 0006): personal data the app does not need in order to give days. Rejected.
- An internal number: stable, but nobody outside the app knows it, and the account id is stable already. Rejected.
