# Migration Assistant Import Export Workflow

This focused guide extends [Overview](overview.md) for the Migration Assistant package.

## Purpose

Migration Assistant separates export, package validation, flat-file source reading, field mapping, preview, dependency graph review, relation resolution, import execution, and rollback reporting.

## Export Workflow

1. Build the dependency graph.
2. Serialize package payloads and metadata.
3. Write the package archive to the configured export path.
4. Review package limits before moving archives between environments.

## Import Workflow

The admin wizard accepts Capell ZIP packages. CSV/XML reading, field mapping and the target registry below are integration APIs, not extra upload or mapping screens in that wizard.

1. In an integration, read CSV, XML or a source registered by another package; in the wizard, upload a Capell package.
2. Integrations can map source fields with `FieldMapper`; the wizard reviews the page descriptors already in its archive.
3. Preview creates, skips, warnings, and blocking errors before execution.
4. Review page collisions, dependency graph data, media ingest expectations, and relation resolution rows.
5. Execute the import plan on the configured queue.
6. Review `ImportCompleted` or `ImportFailed` output.
7. Review the rollback report for created model class/id pairs, imported URL/media counts, source filename/checksum, executing user/time, and manual rollback instructions.
8. Keep source archives until the import result summary and rollback report are accepted.

## Console Workflow

- `migration-assistant:status {session?} --json` gives operators and CI jobs a headless status view for recent imports or one import session.
- `migration-assistant:rollback-report {session} --json` returns the rollback report payload for audit and scripted sign-off.
- `migration-assistant:export --page={id} --json` and `migration-assistant:export --site={id} --json` create deterministic page/site ZIP packages for CI and scripted server-to-server moves.
- `migration-assistant:import {archive} --json` creates and validates an import session through the same review/validation Actions as the admin wizard; add `--execute` to queue the import or `--sync` to run it immediately for controlled maintenance windows. Both need `--actor=<user id>` naming a user who may import pages, because the execution job re-checks that user before it writes; a validation-only run may omit it. Pages whose URL already exists are skipped unless `--update-existing` is given.

## Source Packages

Source packages register an implementation of `ImportSourceReader`. A reader provides rows, columns, metadata, and a suggested target. `capell-app/wordpress-importer` uses this extension point for WordPress WXR exports, keeping WordPress parsing in its own package while recording import sessions in Migration Assistant. This does not add a WXR upload screen to the ZIP wizard.

## Pitfalls

- Configure disk and queue settings before large imports.
- Review preview and relation resolution before executing an import plan.
- Check package size limits before accepting client archives.
