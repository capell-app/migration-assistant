# Changelog

All notable changes to `capell-app/migration-assistant` will be documented in this file.

## Unreleased

- An import into the same database with restricted accounts can write pages and be rolled back again. Core keeps the order of page changes in `site_domain_claim_locks`, and the plan did not name that table, so the database or the plan itself refused.
- An import into the same database that lacks a right names the right and the table before it writes anything.
- An import of pages into the same database that was made before this version can still be undone once its account has the new right. A refused undo says why, instead of ending in an error.
- Undoing an import now decides for a whole page at once: the page, its words in every language, its addresses, its pictures and what somebody gave it. When a person changed, added or binned any of that since the import, the whole page stays, with the imported pages above it and its site. It used to decide record by record, so a page could stay behind empty, or an edited page could go because only its words had changed.
- Undoing an import takes a page back again when only its place in the tree changed, because somebody added, moved or removed another page, or when an update added a column since. It used to count as edited, and an import into the same database could not be undone at all after such an update. This needs a report made with this version; for an earlier import such pages stay, whole.
- Undoing an import deletes nothing for good. A page that nobody touched goes to the bin with its words, addresses, pictures, tags and details, and can be restored whole. The same import can then run again: a page in the bin does not hold its address. Menus and pictures go to the bin too.
- People, roles, permissions, settings, categories, redirects and words added to an older page have no bin, so they stay when an import is undone. The command lists them by number and kind, says where to remove them and ends with exit code 3. The same import uses them again. They used to be deleted when nobody had changed them.
- Undoing an import leaves a page or site alone when somebody made something for it since: a draft, a layout, a form, an event, a booking or a record of a package it does not know.
- Undoing an import leaves a page that something else still points at: a real key, a column named `page_id`, a pair of type and id, a menu item, or a page named in the content of another page. The command names each page that stays and says why.
- `migration-assistant:rollback-execute` says how many pages go to the bin and how many stay, and asks before it changes anything. `--force` goes on without asking. Scripts, `--json` and `--no-interaction` need `--force`, otherwise nothing is changed. The dry run says the same numbers.
- Undoing an import takes a picture on its own only when nothing shows it, not even a page in the bin: no words, blocks, menus or settings, also of other imports.
- Undoing an import leaves what it cannot be sure about and says so, for example a page whose words the reading account of an import into the same database may not read.
- Undoing an import from an archive finds words, addresses and pictures that were saved after the import, and leaves such a page whole. Its other pages go to the bin, because the record of such an import names no words.
- Visits to an address and the smaller copies the server makes of a picture no longer count as an edit when an import is undone.
- Importing from the same source again no longer skips or refuses a page as changed when only its place in the tree changed.
- An import into the same database also names the tables its reading account may not read, and a right that an account must not have. These messages are in German too.
- A page whose parent is on this site already goes back under it, also when the file does not hold the parent. It used to land at the top level. The parent is found by its identity, or by its address when no page has that identity, on the same site only. The import says when it cannot tell which page is the parent. Export the page again: a file from an earlier version does not name the parent, and the import says so.
- The import says how many sections, and how many pictures in them, stay behind because they are in the layout of a page: "Left behind: 3 sections with 2 pictures."
- The permission of the Import pages screen, `View:ImportPagesPage`, is declared, so an application can give it to a role. No role has it by default: importing is a tool of the whole install, and the screen also needs `page.import`.
- An import adds nothing to a workspace after somebody sent it for approval, approved, published or discarded it. A retry after that stops and says what to do. It used to go on, so pages went live under an approval given before they were there.
- A retry asks again whether the person it runs for still has the right to import.
- On a site where changes wait for approval, an import that writes to the site itself, such as from Statamic or Voyager, brings new pages and posts unpublished and leaves those that visitors can see as they are.
- People whose role belongs to one site can run an import into that site from a command and in the queue.
- New for packages: `ImportTargetGuard`, to say whether a draft still takes changes, and `ImportTarget::write()`, to write to the draft of an import.
- New for packages: `afterCreating` on `ExecuteExternalPageImportAction`, to write to the new pages of an import before anybody else can see or change them.
- An import from another database on MySQL is no longer refused as "bound to a different database server". MySQL gives stored keys back in its own order, and that read as another server. A changed host, port, driver or database is still refused.
- An import from another system asks every check about the person it runs for, also in a command, where nobody is signed in.
- `migration-assistant:import` answers a refusal with its reason and no stack trace.
- Importing pages and undoing an import now wait their turn before they touch a page, so they no longer block each other with somebody who creates or moves a page at the same moment. If the database stops an import halfway, the whole import stops with an error. It used to go on, and could report pages that were gone.
- A finished import says where its pages are and what to do next, with a link to them: on the screen, in the command, in the import history and in the mail. `--json` has it as `destination`. Before the import starts, the screen and the command say whether the pages go live at once or wait in a workspace.
- With Publishing Studio installed and **Workspaces** off, imported pages go straight to Pages, as they do without Publishing Studio. Pages that are published in the file are live at once. They used to land in a workspace that nobody could open.
- A page picture added with **Upload a file** travels in the export and arrives with the page. The file held only its path. The import names a page whose picture is missing or cannot be stored, such as an SVG.
- The mail about a finished import gives the number of pages. It showed the text `:workspace`.
- An import from another system, such as WordPress, brings a page as a draft when the person it runs for may not publish it, and names the page. In a command nothing asked for that right, so such a page could go live.
- New for packages: `PageImportDestination`, to say where an import has put its pages.
- An export carries the words of each page and site in every language: titles, text, blocks, search texts and every other field of the page editor. `--without-translations` and the choice in the admin leave them out, and the file says so.
- An import brings them back. Languages match by their code. Text goes through the same cleaning and the same block checks as text typed in the editor, with the rights of the person importing.
- An export carries the record of each picture with its bytes, so pictures arrive with their place, focal point, crops and text in every language. Before, a picture went into the file and never came out again.
- A picture that another page here already has stays with that page. The imported page gets its own copy.
- An imported page below another one takes its place in the page tree, so breadcrumbs and lists of subpages show it.
- The preview and the result name everything that does not arrive: a language the site lacks, tags, polls, sections, comments, menus and more. The command prints the same list, and `--json` has it as `result.notes`.
- A file without words, such as one from version 1.0.61 or older, says so before the import. Its new pages stay drafts.
- `--update-existing` keeps a version of each page as it was before the import.
- A page can move to a website with another address. The import asked for the address of the old website here, and refused.
- A page gets its own page type. Site, theme and widget types can have the same key, and the import could pick one of those.
- A whole site arrives with its pages when another site here has the number it had before. Every page used to be skipped as already there. The port of its addresses arrives too.
- The preview names a site, layout or page type this website lacks, because the import is refused without it.
- `migration-assistant:import` names the pages it skips because an open draft has their address.
- The finished import shows how many pages and pictures it wrote. It always showed 0.
- `migration-assistant:import` exits with an error when the import failed.
- An import never changes a page visitors see for somebody who may not publish it. The page stays as it was, and the preview and the result name it.
- A new page that visitors would see arrives as a draft when the person importing may not publish. The preview says so beforehand.
- The redirects in a file are taken only when the person importing may add redirects on that site, and second addresses only when they may add addresses. The preview and the result name the ones left out.
- Every redirect that leads to another website is named before and after the import. One that Capell does not allow, such as `//other.example`, is left out.
- A redirect or second address never takes the place of an address that is in use, in upper or lower case.
- The review before an import names the site each page goes to, instead of its internal reference.
- A canonical link to a page of the old website no longer points at an unrelated page here. One to another website is named.
- A web address for a site that is here already needs the right to edit that site. A new site needs the right to add sites, and the preview says so.
- A file with the same page number twice is refused, in the preview and by the command. Nothing of a page that was skipped or refused is stored on another page. Before, its redirects could go live on a page with the same number.
- An imported page takes only a layout of its own site or a shared one, as in the page editor. The preview names a layout of another site and refuses the file.
- A site import asks for the right to import on every site that is here already, on every kind of queue. Before, somebody with a role on one site could bring draft pages into another when imports ran in the same request.
- A new site takes its theme and type by key, never by a number from the other website. Its settings are cleaned as page settings are, its admin settings stay behind, and the default site stays the default.
- An update saves the order, focal point and crops of a picture only when they differ from the file. With a draft open they stay as they are on the live page, and the preview and the result name them. Before, updating a page with a cropped picture failed with a database error.
- An import that has written its pages is finished, even when a later step fails, such as clearing unused pictures. The failure is reported. Before, the import ran again and could write the pages twice.
- An import on a queue worker accepts a person whose role is on the site the pages go to. It uses that role only.
- With a draft open, tags and pictures of an updated page wait in the draft too. When nothing else about the page had changed, they went live at once. Needs the Publishing Studio release that copies a page for an import; with an older one the page is left as it is.
- A rollback marks the cached URLs of the affected sites stale when the HTML cache is installed.
- Refuse a PostgreSQL source identity for a role without EXECUTE on `pg_control_system()` and name the missing privilege.
- Rollback reports can journal created role assignments (`model_has_roles`), and rolling back a created row purges it instead of soft-deleting it.
- Bound database source labels and manifests to the live server identity, and refuse a prepared session whose label has since been repointed.
- Stored database import failures now include the underlying exception class and message, without row values.
- Added guarded database-source manifests, persistent source-key tracking, and encrypted before-images for database import rollback.

- Added structured import execution errors and corrected the manifest admin wizard query budget to a pinned `120`.
- Added `migration-assistant:export` and `migration-assistant:import` for headless package export/import workflows in CI and scripted migrations.
- Added `ExecuteImportRollbackAction` and `migration-assistant:rollback-execute` for dry-run capable rollback execution from recorded created models.
- Corrected rollback report storage from `import_rollback_rollback-report` to `import_rollback_reports`, including a safe rename migration for existing installs.
- Added `migration-assistant:status` and `migration-assistant:rollback-report` console commands for headless status and rollback-report audits.
- Scoped manifest permissions and health checks to shipped page-import behavior while site import remains a hidden placeholder.
- Moved rollback instructions into package translations.

## 2026-06-03

- Rewrote the marketplace summary, manifest description, and composer description to be buyer-facing (preview, validate, rollback).
- Promoted the existing desktop hero plus session-index, validation-summary, relation-resolution, rollback-report, and package-export screenshots into the marketplace manifest.
- Replaced the stub `MigrationAssistantHealthCheck` with real diagnostics covering storage tables, model morph aliases, source readers, and the media ingest limit.
- Removed the unused `WordPressImport` and `SpreadsheetImport` import-session kinds that were never assigned to a session.
- Repaired garbled prose ("rollback-report", "Migration Assistant") in the collision-detector contract, review-row builder, overview/workflow docs, and the boost guideline.
