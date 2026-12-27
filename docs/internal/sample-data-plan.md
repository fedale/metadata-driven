# Plan: sample records in a package

Asked on 2026-12-27, after installing `fedale/crm`: it looks good, and it is empty. To see it work one
has to write companies, people and opportunities first. **Status: approved the same day with every
recommended choice below.**

## What it does

A package may carry **sample records** beside the ones it needs. Whoever installs it chooses whether
to have them, can load them later, and can take them away once done trying.

| Records | Example | At install | At an upgrade |
|---|---|---|---|
| **Needed** (`mode: managed` or `once`, as today) | airports, regions, vehicle makes | always written | as today |
| **Sample** (`mode: sample`, new) | invented companies and opportunities | only if asked for | never written, changed or deleted |

The author says which records are which; whoever installs chooses about the samples only. Leaving out
needed records is not offered: a package's seeds may point at the records of a package it requires, by
key, and its install fails when they are missing (`package.install.seed_key_missing`).

The packages published so far do not change, nor does how they install.

## What stands in the way today

- **A seed needs a unique field** as its key. In `fedale/crm` only `member` has one (`email`): companies,
  people, opportunities, tasks could have no seed at all.
- **One seed per object** (`PackageIndex::uniqueName()`), and the code relies on it: `PackageChecker`,
  `SeedWriter::inOrder()`, `SeedPlanner::byObject()` and `PackageUninstaller::unchangedRecords()` index
  the seeds by object.
- **An upgrade writes every seed new in the version**: a `crm` 1.1.0 would put its samples into a
  workspace already at work.
- **Fingerprints include the computed fields** (known, in status.md): deleting a sample opportunity
  would make its company, with a rollup over it, look changed by the user.
- **Dates are fixed**: a few months after a release, every sample opportunity would be overdue.

## The format (2.14.0)

```yaml
format: metadata-driven/v2
kind: Seed
id: fedale.seed.opportunity_sample
spec:
  object: fedale.opportunity
  mode: sample
  records:
    - { _key: acme-renewal, name: Acme renewal, company: acme, stage: proposal, close_date: '+12 days' }
```

- **`_key`** names a record inside the package, for the references to it. It is no field of the object
  and is not stored in the record (a field's name can't start with `_`). Every sample record has one; a
  sample seed has no `spec.key`. In a CSV it is a column like the others.
- **Two seeds per object at most**: one needed, one sample. Their keys must differ from each other, so
  that a reference names one record.
- **References**: a sample points at samples of the same package, at its needed records, or at the
  needed records of a required package. A needed record never points at a sample, and nothing points at
  the samples of another package: they may not be there.
- **Relative dates**, in `date` fields of sample seeds only: `today`, `+12 days`, `-3 weeks`, `+1 month`,
  followed by a time when the field has one (`+2 days 14:30`). Counted from the day the samples are
  loaded, in the workspace's time zone (UTC when it sets none). Any other value is a date, as now.
- **No files**, for now: the checker refuses a sample with a value in a `file` field (see "Loading later").

`PackageChecker` checks all of this. An application before this version refuses `mode: sample`, naming
it, so a package with samples needs the new application, as the boards did.

## Installing

- **Admin**: the page of the trial install shows, only when the package has samples, a checkbox **Load
  the sample records too (N)**, not ticked. The details page and the list count samples apart from
  records (`PackageSummaries`, whose cache `KEY` changes).
- **Console**: `metadata:package:install --with-samples`. The report has a line of its own.
- **MCP**: `install_draft` takes `samples`, false by default; `PlatformGuide` explains the mode.
- **Workflows of the system admin** (`PackageInstallationInterface`): no samples.
- The **trial always goes through the samples**, whatever is chosen after: a sample that does not fit
  shows before the install, not in it.
- With several packages installed together, only the samples of the **one asked for** are loaded.
- Samples are written last, as seeds are: through the record pipeline and with no workflow run.

## Remembering which records are samples

A new nullable JSON column, `samples`, on `core.package_installation` (a migration): for each object id, each
`_key` with the record's id and its fingerprint as written.

- Not in the snapshot, which an upgrade writes again from the new version: a sample loaded from 1.1.0 must
  stay removable after an upgrade to 1.2.0, even if 1.2.0 no longer has it.
- By record id, so a record of the user's that looks like a sample is never taken for one.
- This fingerprint names the fields by id and leaves out the computed ones: a rename or a rollup changes
  nothing. The needed seeds keep the fingerprint they have; changing it would void those stored.

## Loading later

**Load the sample records** on the Installed page, and `metadata:package:samples:load <package>`. For
whoever did not tick the box, or upgraded from a version without samples.

- The records come from the installation's snapshot, which keeps the seeds' records already: no
  download, and it works for an uploaded archive too. The snapshot does not keep files: hence no files in samples.
- All or nothing. Refused, with the reason, when they are already loaded, or a record no longer fits
  (a required field added since, a unique value taken, an object archived).
- Fields and objects renamed here are followed, as an upgrade does (`CurrentNames`).

## Removing

**Remove the sample records…** on the Installed page, and `metadata:package:samples:remove <package>`, with
a preview that changes nothing. Two ways, because trying a package means changing its samples:

1. **Those not changed** (the default). A sample stays if the user changed it, or if a record that stays
   points at it, by a relation or a many-to-many link; then so does what it points at, and so on. No
   record of the user's loses anything.
2. **All of them**, changed ones too. Here each relation's `onDelete` applies, as for any delete: the
   user's records pointing at a sample are emptied of the reference, or deleted with it. In the CRM a
   contact or a history line goes with its opportunity. The preview counts both, by object, and the
   removal is confirmed by typing the package's name, as an uninstall. A sample that a `restrict`
   relation holds stays, and is counted.

- The preview gives counts by object, no values: whoever administers the packages may not read the records.
- In one transaction, each object after those pointing at it, with no workflow run. The form carries a
  fingerprint of the preview, as the uninstall's: if something changed since, the preview shows again.
- The samples that stay remain known as such, so a second removal finds them. With none left, they can be
  loaded again.

## Elsewhere

- **Upgrade**: `SeedPlanner` skips the sample seeds; the `samples` column is carried over. The report says when the new
  version brings samples, and where to load them.
- **Uninstall**: nothing new to do, the records go with their objects. The preview counts the samples
  not changed among those the package brought.
- **Export**: `--sample OBJECT` writes an object's records as a sample seed, `_key` numbered
  (`company-1`); the author writes the relative dates by hand. An object in both `--seed` and `--sample`
  is refused. `--seed` leaves out the records loaded as samples, and refuses one pointing at them.
- **`export_draft`** keeps the sample seeds of the package as installed.
- **Requirements**: `RequiredPackages::records()` and `seededKeys()` skip the samples.
- **Catalog**: the site's "Records" table (`PackagePage`) shows them as "sample, only if you ask".

## Choices (the recommended ones, approved)

| # | Question | Recommended | Alternative |
|---|---|---|---|
| 1 | The checkbox at install | Not ticked: a workspace at work gets nothing invented by mistake | Ticked: a first look is richer, cleaning is on the user |
| 2 | Leaving out needed records | Not offered | An "only the structure" option: packages requiring this one would then fail to install |
| 3 | Removing | Both ways, "not changed" by default | Only those not changed: after a real trial, most samples would stay |
| 4 | Who, in the admin | Install and load, whoever can install. Remove "not changed", the same; remove "all", super admins, as the uninstall | The same right for everything |
| 5 | Samples of the required packages | Not loaded along; each can be from the Installed page | Load those of the whole chain |
| 6 | Files in samples | Not now | Keep the files at install: they take space even in a workspace that never loads the samples |

Choices 1, 4 and 5 can change later at little cost; 2, 3 and 6 change what is built.

## Phases

One branch each, reviewed before the next.

1. **Format 2.14.0** (`metadata-driven-package-format`): schema, `PackageIndex`, `PackageChecker`, the relative dates (a
   class of their own, used by the application too), README. Tests: each refusal; a package without samples checked as before.
   **Done on 2026-12-27**: merged into the format's `main`, released as v2.14.0. Phase 2 takes from it
   `SeedRecords::isSample()`, `keyOf()`, `SAMPLE_KEY` and `RelativeDate`, and translates its new messages
   (`errors.it.yaml`). The application must not move to 2.14 before phase 2: it would write the samples at every install.
2. **Install and upgrade** (application, one migration; written on 2026-12-27, see [below](#phase-2-as-delivered)): the checkbox and `--with-samples`, `SeedWriter` with two
   seeds per object, the column, summaries, upgrade, uninstall's counts, requirements, export, MCP. Tests:
   install with and without over HTTP and from the console; an upgrade bringing samples writes none; dates around
   midnight in the workspace's time zone.
3. **Load and remove** (application; written on 2026-12-27, see [below](#phase-3-as-delivered)): both, in the admin and the console. Tests: a changed sample and all it points
   at stay; a user's record linked to a sample; "all" with `cascade`, `set_null` and `restrict`; after a
   rename; after an upgrade that dropped the samples; load, remove, load again.
4. **`fedale/crm` 1.1.0** (catalog), after the application's release. First the catalog's own update to the format and the site's table.

Phases 2 and 3 go out in one release: samples that can be loaded but not removed would be a trap. Each
phase updates [packages.md](../packages.md), [admin.md](../admin.md), [console.md](../console.md) and [mcp.md](../mcp.md) where it applies.

Phase 2 changes the page of the trial install, which the branch `install_labels` is changing too: merge that one first.

### The CRM's samples

About 6 members, 15 companies, 30 people, 25 opportunities in every stage and three currencies, with
contacts, activities, tasks and notes: enough to fill the pipeline and both dashboards.

- **Stage history** is written as samples: the workflow that writes it does not run on a package's records.
- The rules the workflows would apply must already hold in the data (the probability of each stage, the
  reason of a loss, the closing date): a test checks them.
- Emails and domains use `example.com` and its like, which reach no one.
- **My work** shows the records of the member with the reader's email, so it stays empty at first. The README says to
  change the email of a sample member to one's own.
- `person.avatar` stays empty (no files).

An application before the new one is still offered `crm` 1.1.0, the newest in the index, and refuses it. It can install
`fedale/crm@1.0.0` by name; the README says so.

**As delivered** (2026-12-27): 240 records. One opportunity is in Swiss francs, so that the tile *Open in other
currencies* has a line too. The domains end in `.example`, which RFC 2606 keeps unregistered as it does `example.com`, and
read better. In the first days of January little is *won this year*: the dates are relative, the year is not.

## Phase 2 as delivered

As planned, but for:

- **A trial whose samples do not fit** does not refuse the package: it says why, offers no checkbox, and the package
  installs without them. An install that asks for them is still all or nothing.
- **The column** keeps a print of each value, by the field's id, rather than one per record: a field added or archived by a
  later upgrade then makes no sample look changed.
- **The upgrade** says how many samples the new version has, when none are loaded here. Phase 3 adds
  where to load them.
- **`--sample`** is the console's only; the admin's export page does not offer it.

## Phase 3 as delivered

As planned, but for:

- **Unique values**: the application keeps those of a deleted record reserved, so samples removed could not be loaded
  again (a member's email in the CRM). Removing a sample empties the unique fields of its deleted row.
- **Archived objects**: their samples stay and remain known; their records hold what they point at, as they may be restored.
- **All of them, with a `restrict` relation**: the samples whose delete would cascade to the one held stay too, instead of
  the whole removal failing.
- **References the user may not read** count too: `WholeRecordsInterface` reads them, and the preview gives only numbers.
- The fingerprint of the preview covers which records go, not only how many.

## Not in this plan

Several sets of samples in one package; samples in the language of the user; generating them with the assistant.
