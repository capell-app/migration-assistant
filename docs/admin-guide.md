# Using Migration Assistant

This guide is for editors running a content import and owners planning a migration. Every step uses the labels you see on screen.

## Using Migration Assistant (editor how-to)

### How to start an import

1. Open **System > Import history** and choose **Import pages** or **Import sites**.
2. Upload the Capell package archive (`.zip`), give the workspace a name, and optionally add a note.
3. Continue to create an import session you can return to from **Import sessions**.

![An administrator reviews import sessions and their current migration state.](screenshots/import-session-index-or-host-admin-surface.png)

### How to review imported pages

1. After the archive is read, review each proposed page action.
2. Keep the proposed action, skip an item, or record a note where the preview needs a decision.
3. Continue to relation resolution when the page review is complete.

### How to check validation before importing

1. Complete page review and relation resolution, then open the validation step.
2. Read the errors and warnings for the package and your decisions.
3. Fix the package or review decisions for anything marked as an error, then validate again.
4. Warnings do not block dispatch, but each needs a deliberate review decision. Resolve the warning or record why you accept its consequence in the relevant page or relation review notes before confirming the import.

A `create` decision whose URL already exists on a live page requires you to check the affected page and intended destination: change the URL, choose the correct update target, or skip it as appropriate. A low-confidence relation alternative shows the reference, candidate record and confidence; inspect those records and choose the intended match rather than trusting the suggested mapping. Return to validation after changing a decision. A warning is not an assurance that the import is correct. Keep a current backup and preview a small sample before the full run.

![An operator reviews validation errors and warnings before executing an import.](screenshots/import-validation-summary.png)

### How to match references to existing records

1. When your import links to other content (for example an author or a category), open the relation review step.
2. For each imported reference, choose the matching record that already exists in Capell.
3. Save your choices before you run the import, so links point to the right place.

![An operator maps imported references to existing records before execution.](screenshots/relation-resolution-review.png)

### How to validate and run

1. Use the page review and validation steps to see what will be imported.
2. Check the validation summary carefully before dispatching.
3. Confirm the import when prompted, then let the queued job run.

### How to import pages through Recovery Center

1. Open **System > Import history** and choose **Import pages**.
2. Upload a Capell page package, then work through page review, relation resolution, and validation.
3. Dispatch the import and watch its progress.
4. If something goes wrong, note the import reference and problem details and ask an authorised administrator to assess recovery. Rollback runs from the command line; this screen has no rollback button.

![An operator imports pages through Recovery Center and reviews validation, relation resolution, execution, and rollback state.](screenshots/recovery-page-imports.png)

### How to review the results

1. Open the finished import session.
2. Read the status and the list of anything that was skipped.
3. Fix and re-import any items that didn't come across.

### How to undo an import

1. As an editor, give your administrator the import reference and the errors or unexpected results you can see. You may not have access to the session or its reports.
2. A global administrator with `import-session.view` opens the session and reads its rollback reports. With a current backup, the operator inspects `migration-assistant:rollback-report <session-id-or-uuid>` and runs `migration-assistant:rollback-execute <session-id-or-uuid> --actor=<user-id> --dry-run`.
3. After reviewing what would go, an authorised operator runs that execution command without `--dry-run`. It says how many pages go to the bin and how many stay, and goes on only after a yes. The named actor must hold `import-session.rollback` and be permitted to delete the affected records. Review the resulting audit and manual instructions.

Rollback decides for a whole page at once: the page, its words in every language, its addresses, its pictures, and tags, notes or attachments somebody gave it.

Rollback deletes nothing for good. A page that nobody touched goes to the bin, and you can restore it from there whole.

| Since the import                                                         | What the rollback does                                                                 |
| ------------------------------------------------------------------------ | -------------------------------------------------------------------------------------- |
| Somebody changed, added or binned anything of the page                   | The whole page stays as it is, with the imported pages above it and its site.          |
| Something that remains points at it, such as a menu, a form or a draft   | The whole page stays, and the command names it.                                        |
| The rollback cannot read what belongs to the page                        | The whole page stays, and the command names it.                                        |
| Nobody touched it, or only the server wrote about it, such as in the log | The whole page goes to the bin, with its words, addresses, pictures, tags and details. |

The same goes for an article and for an imported site with its domains. The other records of an import:

| Record                    | What the rollback does                                                       |
| ------------------------- | ---------------------------------------------------------------------------- |
| Menu                      | It goes to the bin. A changed menu stays.                                    |
| Picture of a page or site | It stays or goes with its page or site, and its file is kept.                |
| Picture on its own        | It goes to the bin. It stays when anything shows it, also a page in the bin. |

What has no bin stays, because nobody could bring it back. The command lists it by number and kind:

| Record                     | Where to remove it by hand                                                |
| -------------------------- | ------------------------------------------------------------------------- |
| Person                     | **Users** in the admin                                                    |
| Role or permission         | **Roles** in the admin                                                    |
| Setting                    | **Settings** in the admin                                                 |
| Category or tag            | Take it off the pages that use it. The admin has no screen to delete one. |
| Redirect                   | **Redirects** in the admin                                                |
| Words added to an old page | Open the page in the admin and remove the text in that language           |
| Record of another package  | Where that package shows it                                               |

A setting that was there before the import and that nobody changed since goes back to its old value.

Before it changes anything, the command says how many pages go to the bin and how many stay, and asks. The dry run says the same and changes nothing. With `--force` the command goes on without asking. Without a terminal, or with `--json`, nobody can be asked: it then changes nothing unless `--force` is given.

You can run the same import again after a rollback: a page in the bin does not hold its address, and the import uses the people, roles, settings, categories and redirects that stayed. While the new page has that address, the old one cannot be restored; Capell says so.

With Redirects installed, the address of a page in the bin answers that the page is gone, until a page has that address again. A redirect that was there stays.

If you restored a page before you run the import again, the import does not always know it as its own. WordPress skips it. Voyager stops and names the address before it writes anything. Statamic makes a second page without an address and says so. Put the restored page back in the bin first if you want the import to make it again. A WordPress page that a person put in the bin is not imported again, unless its import was undone since.

An imported site that comes back from the bin brings its pages, addresses and layouts. Restore its articles and menus one by one.

An import from an archive records its pages, but not their words. The rollback then goes by the time words, addresses and pictures were last saved: later than the import means that the page stays. When only the details of a picture were saved later, the page goes to the bin, because the server saves a picture again by itself.

Rollback does not restore edits to reused records, external effects or backups. Follow the [rollback procedure and recovery limits](overview.md#roll-back-created-records) before executing it; skipped records need an administrator's manual recovery assessment.

![An operator reviews what rollback changed and what manual cleanup remains.](screenshots/import-rollback-report-view.png)

### How to export content as a package

1. Choose to create an export package.
2. Confirm which resources are included before you download.
3. Download the package so you can move that content to another site.

## Rolling out Migration Assistant (for owners)

### Turn on first

- A backup and a small test import. Always back up first, then import a small batch to confirm the mapping before importing everything.

### Add when needed

| Need                               | Enable                                                   |
| ---------------------------------- | -------------------------------------------------------- |
| Import from a specific system      | The matching source (for example the WordPress Importer) |
| Repeat or resume a large migration | Multiple import sessions                                 |

### Don't enable yet

- Don't run a full import before previewing a sample. Map and preview first, then run.

### Who does what

| Role       | First useful screen                                 |
| ---------- | --------------------------------------------------- |
| Editor     | Recovery Center: review, resolve, validate, and run |
| Site owner | **Import sessions**: track progress and results     |

## Troubleshooting for editors

| What you see                              | What it means                                                   | What to do                                                                |
| ----------------------------------------- | --------------------------------------------------------------- | ------------------------------------------------------------------------- |
| Imported content is not what you expected | The page review or relation decisions were incorrect            | Fix the package or decisions, then create a new import session            |
| Some items were skipped                   | The review or validation found a blocking issue                 | Review the session result, fix the package or decisions, and import again |
| The import session will not start         | The archive was missing, unreadable, or not a valid package     | Upload a valid Capell ZIP package and check the validation message        |
| Images did not come across                | The package did not contain usable media, or ingest rejected it | Read **What was left out or changed** in the result                       |
| The words are missing                     | The file was made without words, or by version 1.0.61 or older  | Update Migration Assistant on the other site and export again             |
| A new page stays a draft                  | Its words did not arrive, or you may not publish                | Add what the result names. Somebody who may publish does the rest         |
| A page was left as it is                  | Visitors see it, and you may not publish it                     | Ask somebody who may publish to import the file                           |
| A redirect did not arrive                 | You may not add redirects, or the address is in use             | Read **What was left out or changed** in the result                       |

## File readers and command-line review

The shipped Import Pages wizard accepts Capell ZIP archives. CSV, XML and spreadsheet readers and field mapping are APIs for integrations; the wizard does not offer a CSV/XML upload or mapping screen. The target registry contains `page`, `type` and `collection` mappings for integrations; these do not add target choices or mapping screens to the wizard. The default page resolver is the live database unless an enabled integration replaces it.

`migration-assistant:import <archive>` validates without executing. `--execute` queues the validated import and `--sync` executes it immediately in the foreground. Both writing paths require `--actor=<user-id>` and recheck that actor's import permission and site scope. Pages whose URL already exists are skipped unless `--update-existing` is given, which overwrites them. Each page keeps a version of how it was before, which its version history can bring back; import rollback does not. The CLI is a trusted operator path: it does not require the wizard's interactive review or confirmation phrase. Preview a small sample and inspect the validation result before choosing either writing option. Retention pruning remains an explicit operator command; the stale-session reclamation schedule does not prune retained evidence.

Version-one rollback reports preserve each failed deletion in place and report `delete_failed`, while recovering other independent recorded creations. The command exits with failure when a deletion fails. Review the report and application log before manual recovery. Planned database rollback remains atomic; connection failures and programming errors still abort. Extended reports are new signed snapshots: the earlier provenance stays immutable. Appended creations carry keyed attribute fingerprints so edits at the same timestamp still block their deletion.
