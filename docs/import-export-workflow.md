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

## What a page brings along

| Of a page                                                                                                                      | On the other site                                                                      |
| ------------------------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------- |
| Titles, text or blocks, search texts, menu label and every other field, in every language                                      | Arrives, if the site has the language. Languages match by code; a missing one is named |
| Addresses and redirects                                                                                                        | Arrives, as far as the person importing may add them. See below                        |
| Parent, order, publish dates, page settings                                                                                    | Arrives. A parent that is neither in the file nor on the site is named                 |
| Pictures and other media, with focal point, crops and text in every language                                                   | Arrives. A kind an import does not store, or a file that could not be read, is named   |
| Tags                                                                                                                           | Set where the site has the tag, named where it does not                                |
| Layout and page type                                                                                                           | Matched by key, never created. A layout must be shared or belong to the page's site    |
| Sections and widgets of the page's own layout                                                                                  | Named. The new page stays a draft                                                      |
| Pictures inside text                                                                                                           | Named. The text keeps their old address                                                |
| Polls, properties, attachments, AI search settings, campaigns, comments, document reviews, menu entries, staff notes, products | Named                                                                                  |
| Logo, menus, forms, tags and settings of a site                                                                                | Named, when a whole site is moved                                                      |
| History, statistics, caches                                                                                                    | Stay behind without a word                                                             |

`PageBelongings` holds this list for every table that points at a page. `PageBelongingsTest` fails when a migration adds a table or a column the list does not know, and `ExportedPageArrivesForVisitorsTest` moves a page with every field filled in and compares what visitors get.

A file is untrusted input. Its text goes through the cleaning and block checks of the editor, with the rights of the person importing. It cannot choose its author, site, workspace or admin settings. A page number that comes twice in one file refuses the file, because nobody can tell which of the two a subpage belongs to. Numbers of the other website, such as those of a layout, theme or address, are never used here.

A new page without words, or with sections of its own, stays a draft. `--without-translations` leaves the words out on purpose, and the import says so. Files from version 1.0.61 or older have no words at all.

An update keeps the page's address, place and dates. It changes words only in the languages the file has, and keeps a version of the page as it was. A picture the page already has in the same single place stays, and the one in the file is named. The order, focal point and crops of the very same picture follow the file, except while a draft is open: a draft has no copy of the picture, so they stay as they are and are named.

## What the person importing may do

A file never brings more than the person importing may do by hand. Rights count on the site the pages go to.

- **A page visitors see** changes only for somebody who may publish it. For anybody else it stays as it was, and the preview and the result name it.
- **A new page that visitors would see** arrives as a draft when the person importing may not publish. The preview says so.
- **Redirects** need the right to add redirects, and a second address needs the right to add addresses. The ones left out are named. A redirect to another website is always named, with its target. One Capell does not allow is left out.
- **An address in use** stays with the page that has it, in upper or lower case.
- **A site import** needs the right to import on every site that is here already, as a page import does. It makes no difference whether imports run in the same request or on a queue worker.
- **A web address for a site** needs the right to edit that site, and a new site needs the right to add sites.

With Publishing Studio and **Workspaces** on, all of this waits in a workspace until somebody who may publish it does. With that setting off, nobody can open a workspace, so the pages go straight to Pages as they do without Publishing Studio: pages that are published in the file are live at once.

A finished import says where its pages are, on the screen and in the command, with a link to them.

An import that has written its pages is finished. When a later step fails, such as clearing unused pictures, the failure is reported and the import does not run again.

## What the other website needs

- For pages: a site with the same name as the one they come from. You can change the name back afterwards. The addresses of the two sites may differ.
- A layout and a page type with the same key as each page has. The layout is shared, or belongs to that site.
- The languages, and the tags you want to keep.

The preview names what is missing. When an open draft already has a page with the same address, that page is skipped: publish or discard the draft, then import the file again.

## Source Packages

Source packages register an implementation of `ImportSourceReader`. A reader provides rows, columns, metadata, and a suggested target. `capell-app/wordpress-importer` uses this extension point for WordPress WXR exports, keeping WordPress parsing in its own package while recording import sessions in Migration Assistant. This does not add a WXR upload screen to the ZIP wizard.

## Pitfalls

- Configure disk and queue settings before large imports.
- Review preview and relation resolution before executing an import plan.
- Check package size limits before accepting client archives. The text of one language of a page may be 1,000,000 characters long; `migration-assistant.limits.max_page_text_characters` changes that. Longer text is left out and named.
