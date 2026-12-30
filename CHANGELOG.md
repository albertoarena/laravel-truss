# Changelog

All notable changes to `laravel-truss` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Entries say what changed and what it means for you. The reasoning behind a change
lives in its commit, and the decisions behind a feature in `docs/`.

## [Unreleased]

## [1.17.0] - 2026-12-30

### Added

- **`truss:doctor --format=github`** writes each finding as a GitHub Actions annotation, so findings show on the workflow run and in the pull request checks. An annotation names no file, because a schema finding has none. GitHub shows only the first 10 error and 10 warning annotations in a step, so a run with more ends with a line that gives the real counts. Inside GitHub Actions, the findings also go to the job summary as a table, which has no annotation limit. No other format writes the job summary.
- **`truss:doctor --format=junit`** writes a JUnit XML report for CI test reports. Each active rule is a check, and a rule with no findings is a passing test. A finding is a failure only at or above `--fail-on`, so the test report and the exit code agree. The report needs no PHP XML extension.
- **A suppression file for accepted findings.** `truss:doctor --generate-suppressions` writes every current finding to `truss-doctor-ignore.json` in the application root. Commit it, and the next runs do not fail on those findings, so a build fails only on new problems. Every format still counts what the file accepted: the console and GitHub formats print a line, JSON adds `summary.suppressed` and `summary.ignored`, JUnit reports each one as skipped, and the dashboard Health panel and the MCP review say how many. An entry names a finding by its rule code, table and column, so one file works under any connection name, on the same database driver. An entry records its driver and applies only on that driver, because findings differ by driver: generate the file where CI runs. `--generate-suppressions` replaces the entries for its driver and says how many it removed. It keeps the entries that the config only hides, such as a rule outside the preset. It refuses to run with `--table`, `--only`, `--skip` or `--preset`, so it never writes a partial file.
- **`truss:doctor --review-suppressions`** lists the entries that nothing produces any more (stale), the entries the config hides (inactive: the rule is off or outside the preset, the table is excluded, or an ignore pattern covers it), and the entries for another driver (not compared). It exits `1` only when an entry is stale, so it can run in CI. Run it after you upgrade Truss: a minor release can change the table or column that a rule reports, and a patch release never does.
- **`truss.doctor.suppressions`** (env `TRUSS_DOCTOR_SUPPRESSIONS`) sets the file. A relative path is read from the application root. Set it to null to read no file. A config published before this release has no such key, and then the default file is read. The binary reads `truss-doctor-ignore.json` from the working directory, or the file given with `--suppressions` on `truss doctor` and `truss export`. A malformed file stops `truss:doctor` and `truss:export --format=html` with exit code `2`, with the path and the reason, and is never read as empty. The dashboard and the MCP review show every finding instead, say that the file could not be read, and log a warning at most once an hour for each version of the file. Without a file, every doctor output, the dashboard payload, the MCP review and the data in the HTML export keep their exact shape.

### Changed

- **A committed HTML export reports drift under `--check` after this upgrade**, because the viewer it embeds changed (the Health panel's suppression note). Your schema did not change; regenerate the file.
- **The `truss.phar` binary bundles a newer runtime:** Carbon 3.17.0, Illuminate 12.78.0, Symfony 7.4.27 and Monolog 3.14.0. These Carbon versions include the fixes for CVE-2026-140253 (`CarbonInterval::fromString()`) and CVE-2026-141398 (`isoFormat()` and `translatedFormat()`), both quadratic-time issues. Truss passes no user input to those methods, so this is a routine dependency refresh. A Composer install is unaffected, because it uses your application's own versions.

## [1.16.1] - 2026-12-06

### Added

- **Cmd-K (Ctrl-K on Windows and Linux) jumps to the Focus picker** from anywhere on the dashboard, including from inside the Filter field, with its list of tables open and ready to type into. On a narrow toolbar, where the picker is folded behind the ⋯ button, the shortcut opens that panel first. The shortcut is announced to screen readers through `aria-keyshortcuts`. If you published the dashboard view, republish it to get the attribute; the shortcut itself works either way.

### Changed

- **Truss no longer installs `spatie/laravel-package-tools`.** The service provider now extends Laravel's own `ServiceProvider`, so there is one less package in your `vendor/` directory and one less release to wait for when Laravel ships a new major. Nothing else changes: the config still merges under `truss`, and `vendor:publish --tag=truss-config` and `--tag=truss-views` publish to the same paths as before. If your application requires that package for its own use, it stays installed. Reported by @valpuia in #45.
- **The dashboard paints before Mermaid has loaded.** The diagram library, about 1 MB, used to block the page from rendering until it had downloaded and run, which on a slow connection meant several seconds of blank screen. It now loads in the background, so the toolbar and page appear straight away and the diagram follows. This applies to the self-hosted copy and to a `truss.diagram.mermaid_url` CDN alike. Nothing to configure, and a published copy of the dashboard view keeps the old behaviour until you republish it.

### Fixed

- **Light-theme muted text and relationship labels raised from 4.24:1 to 4.9:1 contrast**, the same value trussphp.com uses. The default muted and relationship-label colour was `#5f7396` and is now `#56698a`, measured against the page background. The dark theme is unchanged. Contrast checkers such as Lighthouse and axe also reported the relationship labels at around 1.5:1, because they read a background Mermaid sets but never paints; that background is now transparent, so what they measure is what you see. A `truss.theme` palette that sets its own `muted` colour keeps it.

## [1.16.0] - 2026-11-11

### Added

- **Three new schema doctor rules.** The first two are on by default under the `recommended` preset, so a `truss:doctor` run in CI can report findings it did not report before. `--fail-on=error` turns the build red on `TRUSS-INT-008`.
  - `TRUSS-INT-004` (warning): the same foreign key declared more than once on a table, usually two migrations that each add the same key. Composite keys are compared as a set of column pairs, so listing the columns in another order is still a duplicate.
  - `TRUSS-INT-008` (error): a foreign key that references columns which are not exactly the primary key or the key of a unique index. MySQL up to 8.3 (or 8.4 with `restrict_fk_on_non_standard_key` off), MariaDB and SQLite accept this. On MySQL and MariaDB one child row can then match several parent rows, and SQLite fails writes to the child table with "foreign key mismatch". A unique index on an expression, such as `lower(email)`, does not count as making the plain column unique.
  - `TRUSS-TYP-009` (warning, heuristic, `strict` preset only): a `uuid` or `ulid` column, or a `*_uuid` or `*_ulid` foreign key column, stored as a varchar wider than the identifier (more than 36 characters for a UUID, 26 for a ULID). That includes the `varchar(191)` of `Schema::defaultStringLength(191)`. The hint points at the native `uuid` type on PostgreSQL and MariaDB 10.7 and later, `char(36)` on MySQL, and `char(26)` for a ULID. SQLite is skipped, because it reads every string back without a length.

## [1.15.5] - 2026-11-10

### Fixed

- **The `truss` binary says when a database refused the password, or has no database by that name.** A wrong user name, password or database name used to be reported as "Truss could not reach the database", with advice to check the host, the port and the VPN. The binary now says the server refused the credentials, or that the database does not exist on its server, on MySQL, MariaDB and PostgreSQL, and for both databases in `truss diff`. A SQLite path with no file behind it is reported as exactly that, rather than as a database the binary could not reach. The exit code is still `2`, and the message still names only the driver, host, port and database. A schema that fails to load after connecting is still reported as "Could not load the schema", now with any password from the connection strings taken out of the error message.
- **`truss show` exits `2` when the schema cannot be read.** It used to let the error through, printing Symfony's raw exception and exiting `1`, which the binary reserves for a verdict about the schema. It now prints "Could not load the schema", exactly as `truss doctor` and `truss export` do.

## [1.15.4] - 2026-11-05

### Changed

- **The bundled Mermaid is now 11.17.2.** Nothing in how Truss draws your diagram changes, and the Mermaid export is byte for byte the same. Mermaid 11.17 now accepts a table name that starts with a non-ASCII space (a no-break space, an ideographic space or a byte order mark), which 11.16 rejected. Truss keeps rewriting such a name for Mermaid, with the real name as its label, so the diagram and the export still render on 11.16. If you load Mermaid from a CDN through `TRUSS_MERMAID_URL`, 11.16.1 or later still works.

### Fixed

- **The theme and legend buttons look the same in every browser.** Their icons were text characters no Truss font carries, so each browser drew them from its own fallback font: in Firefox the half circle was smaller, the sun was a thin asterisk and the moon was filled. They are now drawn as SVG at the same size and stroke as the other toolbar icons.
- **An index that mixes a column and an expression is no longer shown as a plain index on the column.** Laravel's introspection drops the expression part of an index on every driver, so an index on `(tenant_id, lower(email))` appeared everywhere as an index on `tenant_id`: in every export format, in the MCP tools and in the schema diff. For a unique index that claimed `tenant_id` was unique, and the doctor could report a duplicate or redundant index that did not exist, or take a pivot pair as covered when it was not. Truss now reads the key parts from each database itself, and an index with an expression carries them in a new `parts` field, in key order. `columns` keeps only real column names, and a plain column index is serialized exactly as before, so a committed `truss:export --check` file only moves where a schema has expression indexes. A diff baseline saved before this release reports each such index as changed once.
- **On MariaDB, a nullable column with no default no longer shows a default of NULL.** MariaDB reports such a column as having the default NULL, written as the bare keyword, and Truss passed that on, so every nullable column looked like it had a default in the dashboard, in every export and in the MCP tools. It now has no default, as on MySQL, Postgres and SQLite. A string default that is the word NULL is still kept, since MariaDB quotes that one. A diff against a baseline saved before this release is unaffected, because the diff already read the two the same way.
- **The DBML export writes a string default as a DBML string on SQLite, Postgres and MariaDB.** Those databases report a string default as SQL (`'draft'`, or `'draft'::character varying` on Postgres), and the DBML export quoted it again, so the default came out as `'\'draft\''`. It now reads the SQL literal, drops the Postgres cast, and writes `'draft'`. MySQL, which reports the bare value, was not affected, and the other formats still show the default as the database reports it.
- **The DBML export no longer fails on a table with an expression index.** An index on an expression, such as `lower(email)`, made `truss:export --format=dbml`, the web export, the `truss` binary and the MCP `get_schema` tool stop with "Undefined array key 0", on Postgres, MySQL and SQLite alike. The DBML export now writes it as a DBML expression index (`` `lower(email)` ``). Reported by @hmzisb in #107.

## [1.15.3] - 2026-10-28

### Security

- **The bundled Mermaid is now 11.16.1.** It fixes GHSA-c4c3-pg64-4m4v, a low-severity prototype pollution in Mermaid's configuration APIs. Truss only ever passes Mermaid its own fixed configuration, so the dashboard was not exposed in practice, but the copy it served is the one dependency scanners flag. Nothing in how Truss draws your diagram changes: every name Mermaid accepted before is still accepted, and the Mermaid export is byte for byte the same. If you load Mermaid from a CDN through `TRUSS_MERMAID_URL`, point it at 11.16.1 or later.

## [1.15.2] - 2026-10-28

### Fixed

- **One table or column name Mermaid rejects no longer blanks the whole diagram.** A column starting with a digit (`429_error_date`), a column called `pk`, `fk` or `uk`, a `$`, a space or a quote in a name, or a table called `style`, `one` or `to` made Mermaid reject the whole definition, so the dashboard showed "Diagram failed to render" in place of every table. `truss:export --format=mermaid` (and the `truss` binary, the web export and the MCP `get_schema` tool) wrote the same definition, which failed wherever it was rendered. Such names are now rewritten for Mermaid only. The dashboard still shows every real name. In the Mermaid export a rewritten table keeps its real name as its label, and a rewritten column keeps it in the column's comment. Only names Mermaid would reject are touched, accented and non-Latin names included, so a schema that rendered before exports byte for byte as it did, and a committed `--check` file does not move. Reported by @ddoddsr in #94.
- **The DBML export opens in dbdiagram.io whatever your table and column names are.** `truss:export --format=dbml` (and the `truss` binary, the web export and the MCP tools, which default to DBML) wrote every name bare, so a name with a space, a `$`, a `%`, an accented or non-Latin letter, or any character other than a letter, digit or `_` made the file invalid DBML. Such names are now double-quoted, in the table, its columns, its indexes and its `Ref:` lines. DBML cannot hold a double quote or a line break inside a name at all, so those two become `_`. Names that were already valid DBML, a leading digit included, export byte for byte as before, so a committed `--check` file only moves if it held DBML that no tool could read.
- **The MCP `list_tables` tool says "1 column", not "1 columns".**

## [1.15.1] - 2026-10-17

### Added

- **The Homebrew tap follows every release.** Installed with `brew install albertoarena/truss/truss`, the binary now moves to each new release through `brew upgrade`, because publishing a release rewrites the tap's formula to the new `truss.phar` and its digest. The digest is read back from the published asset before anything is written, so the formula always describes the file you download. A release on an older line never moves the tap backwards.

### Fixed

- **A diff between MySQL and MariaDB reports only what differs.** Comparing a MariaDB database with a MySQL one, such as staging against production with `truss diff`, listed dozens of columns as changed when only the two servers' spelling differed. MariaDB prints an integer display width MySQL 8 dropped (`int(11)` against `int`), quotes a string default, writes the text `NULL` for no default, and writes `current_timestamp()` where MySQL writes `CURRENT_TIMESTAMP`. It also reports a foreign key with no `ON UPDATE` clause as `restrict` where MySQL says `no action`, which marked every Laravel foreign key as changed. On a stock WordPress schema that was about 70 false changes. The diff now compares what a column or foreign key means, so those no longer count, while a real change still shows both sides as each server wrote them. `tinyint(1)` and zerofill widths are still compared, because they change what the column holds, and `restrict` against `no action` still counts on PostgreSQL and SQLite, where the two differ. Exports and snapshots are untouched, so committed `--check` files do not move.

## [1.15.0] - 2026-10-17

### Added

- **A framework-free `truss` binary, run from a connection string with no Laravel application and no project.** It serves Symfony and plain PHP developers, CI, and anybody who has a database and a connection string, without Truss becoming a multi-framework package. Four commands: `truss show` prints the structure as a table, `truss export` writes any of the seven formats, `truss doctor` reviews the structure, and `truss diff` compares **two live databases**, which is the one thing the package itself cannot do. Inside an application `truss:diff` answers "what changed since the last migration", a question about time; given two connection strings it answers "what differs between staging and production right now", a question about place, and that one is asked often and is awkward to answer any other way.

- **Nothing new arrives in your application.** The console layer, its entry point and the build manifest are `export-ignore`d, so `composer require albertoarena/laravel-truss` brings no new dependency and no `vendor/bin` link. One internal change does reach every install: `truss:show` and `truss:diff` now share their table filtering and diff rendering with the binary (`src/Support/ExcludedTables.php`, `src/Diff/DiffRenderer.php`), so the two surfaces cannot answer differently about one database. Their output and behaviour are unchanged, and the existing tests hold them to it. The binary ships as a `truss.phar` asset on the release, built from the tag by CI so that the binary and the package can never disagree about one database, and smoke-tested on PHP 8.2, 8.4 and 8.5 before it is attached.

- **The binary and the artisan commands produce the same answers, and tests hold them to it.** Every text export is byte-identical through both, the doctor's console report is byte-identical, and its findings arrive in the same order, because both surfaces call one implementation rather than two. The exit codes match too, which matters most in CI: 0 clean, 1 findings or drift, and **2 for anything else**, so an unreachable host can never be mistaken for a schema with problems.

- **Credentials are read from the environment by preference.** `TRUSS_DSN` is the documented path, and `TRUSS_AGAINST_DSN` is its counterpart for the second database `diff` compares against, because a connection string passed as an argument lands in shell history and is visible in `ps` to everyone on the machine; `--dsn` and `--against` stay as a convenience, and win when both are set. No error message ever contains a connection string: a failure names the driver and the host, and never the password. **The binary has no `viewTruss` gate and is never described as having one**: there is no route to protect, and the protection is that whoever runs it already holds the credentials. The structure-only guarantee is unchanged, and it is the line to read first.

- **It needs PHP 8.2 or newer, and says so before anything else can fail.** The binary runs on whatever PHP you have rather than one it installs, so its first act is to check the version and, if it is too old, print one sentence naming both the version required and the version found. That check runs before the autoloader, which is what stops the failure arriving as a parse error from inside a vendored component.

## [1.14.1] - 2026-09-25

### Fixed

- `truss:export --format=html` escapes `<` and `>` in the payload it embeds, so a schema whose names or column defaults contain a closing `</script>` can no longer break out of the JSON block. A structural value is not always tame: identifiers can be quoted, and a column default is ordinary application text that happens to be part of the table definition. Before this, such a value ended the script element early, which at best truncated the payload so the file opened blank, and at worst left the remainder of the value to be parsed as markup by whoever opened the file. Exports are made to be sent to other people, so the encoder now protects the document whatever the schema holds. Only the HTML format was affected; `json`, `dbml`, `csv`, `markdown`, `mermaid` and `llm` are not embedded in a document and are unchanged. Found with `/code-smell`, an audit command published by [@pushpak1300](https://github.com/pushpak1300).

## [1.14.0] - 2026-09-19

### Added

- `php artisan truss:export --format=html` writes the whole dashboard as a single file: the diagram, the filter, the focus picker, the structure health panel, zoom and pan. It opens by double-clicking it, with no server, no network and no database, and whoever opens it needs neither Truss nor access to your application. Structure only, like every other format. The schema review that used to need a screen share becomes an attachment on a pull request.
- The exported file carries everything it needs, which is why it is around 3.6 MB: your structure, the stylesheet, the fonts and a copy of Mermaid. `--output` is required for this format alone, since several megabytes of minified JavaScript is not something to discover in a terminal or a CI log.
- `--mermaid=cdn` leaves Mermaid out of the file and loads it from a URL instead, taking it from megabytes to kilobytes. The file then needs a network to open. It uses `truss.diagram.mermaid_url` when you have set one, so an install that already self-hosts Mermaid points the exported file at its own copy rather than at a public CDN.
- The structure health findings travel in the file, so whoever opens it sees the same flags you do. One consequence for anyone committing an export: a Truss upgrade that changes a doctor rule changes the file, so `--check` can report drift on an upgrade rather than on a schema change. The generated-at timestamp and the diff against your baseline are deliberately left out for the opposite reason, so a committed file does not report drift on a day when nothing about your schema changed.
- The HTML export always renders the package's own dashboard view, even in an application that published its copy with `vendor:publish`. A published view is a snapshot of the release it came from, and rendering one into an export produces a file that reaches for a server whoever opens it cannot see. The dashboard itself still honours a published view, which is the point of publishing one.
- `html` is a command-line format only. The gated export route and the MCP tools continue to serve the six text formats, because a self-contained document carrying its own fonts and scripts is not a useful answer to a `GET` or to a model.

## [1.13.1] - 2026-09-18

### Fixed

- The toolbar's **Filter** field no longer collapses to nothing when the dashboard is embedded in something narrower than the window, such as a Filament panel. The bar's responsive steps asked the viewport, so a 1280px window with a ~470px panel sidebar left the bar around 810px and none of them fired; every other control is floored at its own content width, so the whole shortfall landed on the Filter field and it rendered as a small empty square. The steps now follow the toolbar's own width, at the same three sizes as before, so an embedded 810px bar folds its secondary controls behind the `...` button exactly as an 810px window already did.

## [1.13.0] - 2026-09-15

### Added

- The dashboard payload reports how many tables the exclusion list removed, as `excluded.count`. A count only, never the names, and always present even at zero. Without it there was nothing to tell a filtered diagram apart from one that had failed to see the missing tables.
- The footer says how much of the schema is on screen: `32 of 40 tables` when `excluded_tables` hides some, and a plain `32 tables` when it is drawing everything it knows about.
- A **Show hidden tables** toggle draws the tables `excluded_tables` hides, muted, and takes them away again. New config `reveal_excluded` (`TRUSS_REVEAL_EXCLUDED`) decides whether they reach the browser at all: on by default in local, off everywhere else, matching `enabled` and the `viewTruss` gate. Off, they never leave the server and only the count does, so hiding a table to keep it off a shared dashboard still works; there is deliberately no query parameter, so the decision stays the operator's and never the viewer's. The diff and the doctor always run on the filtered set, so a revealed table carries no change marks and no findings, which is why it is drawn muted.

### Fixed

- `truss:show` applies `excluded_tables` like every other surface. It printed the tables the diagram hides, while its own documentation said it filtered them, so the terminal and the dashboard disagreed about the same connection. It now prints `1 of 2 tables on <connection>` when config hid some, and says so plainly when a connection is excluded down to nothing.
- The footer no longer reports the whole schema while the diagram draws a narrowed view. Filtering or focusing now updates the count (`2 of 4 tables`), where before it was written once per schema load and never again.
- Native controls follow the chosen theme instead of the operating system. On a machine set to dark, forcing the dashboard to light left every unchecked checkbox painted black in a white toolbar, and the same mismatch reached selects, scrollbars and focus rings. `color-scheme` was declared once as `light dark`, which means "ask the OS", and that is right only while the theme is on auto.

## [1.12.0] - 2026-09-13

### Added

- `Truss::payload(?string $connection = null)` returns the array the dashboard runs on, in process and with no HTTP request: the exclusion-filtered snapshot plus the schema diff, the doctor report and the cache and baseline unavailability flags, none of which `Truss::snapshot()` carries. It runs no authorization, which belongs to whatever exposes the data.
- The diagram can run on a payload embedded in the page. Put one in a `<script type="application/json" data-truss-payload>` block inside the app container and no schema endpoint is requested or needed; filter, focus and type labels still work client-side. Truss's own dashboard is unchanged and keeps fetching.

### Fixed

- Laravel Boost discovery follows Boost v2.8.1 onto its Roster API. Nothing Truss ships changed and the integration was never broken in the field; only the contract test that proves it needed rewriting.

## [1.11.1] - 2026-09-02

### Fixed

- The details popover no longer clips its own content, which could hide the note explaining why the server-backed exports are unavailable.

## [1.11.0] - 2026-09-01

### Added

- `TRUSS-INT-010` finds a foreign key that points at the wrong table: a single-column `*_id` key referencing one table while a table named after the column exists and is a different one. Aliases like `parent_transaction_id` are not flagged, because no table carries that name; ambiguity reports nothing rather than guessing, and morph targets and composite keys are skipped. High confidence and an **error**, so it runs under the default `recommended` preset and can turn a `truss:doctor --fail-on=error` build red on an unchanged schema.

## [1.10.0] - 2026-08-27

### Added

- Truss ships Laravel Boost guidelines and a skill, so an agent set up through Boost reaches for your real schema instead of guessing at columns. Run `php artisan boost:install` and tick `albertoarena/laravel-truss (guidelines, skills)`; nothing third-party is selected by default. Additive, with no new dependencies. Turn either off from your own `config/boost.php`: `guidelines.exclude` takes `albertoarena/laravel-truss/truss`, `skills.exclude` takes `truss-schema`. Boost cannot register an MCP server for a package, so the MCP path stays independent.

### Changed

- `TRUSS-INT-007` no longer calls every table with two foreign keys a pivot: the table must also carry its key pair and little else. On twelve real applications it fired 69 times with 56 wrong, and now fires 14. Some true positives are lost on purpose. See `docs/adr/0003-pivot-detection.md`.
- **The default preset's output changed**, so `truss:doctor --fail-on=error` in CI may report differently on an unchanged schema. That is why this is a minor rather than a patch.
- The minimum PHP version is now **8.2**, down from 8.3, matching Laravel 12. Projects pinning `config.platform.php` to `8.2.0` could not install Truss before. See `docs/adr/0001-php-82-minimum.md`.

### Fixed

- Every diagram label lost its last character in Firefox on Windows. Labels were measured in the system fallback font and repainted in IBM Plex Mono, which is about 9 percent wider. The render now waits for the real font before measuring, drawing in the fallback after a short timeout on a slow connection and redrawing when it arrives. Reported by [@diboma](https://github.com/diboma) in [#59](https://github.com/albertoarena/laravel-truss/issues/59).
- `TRUSS-INT-002` asked for a foreign key on polymorphic columns, contradicting `TRUSS-INT-009` in the same report. Morph columns are now excluded.
- Truss no longer resolves the `Gate` contract while booting. An application binding no `Gate`, as October CMS does, could not run any artisan command with Truss installed, including `truss:doctor`. See `docs/adr/0002-defer-gate-registration.md`.
- The dashboard returns 404 rather than an error when the host application binds no `Gate`, so a route that cannot be authorised stays invisible.
- `TRUSS-INT-007` reported possible duplicate pairs on a table where one key already carried a single-column unique index, and recommended a redundant composite key. It now accepts a unique index over any part of the pair when those columns are `NOT NULL`. Reported by [@belabiedredouane](https://github.com/belabiedredouane).

## [1.9.1] - 2026-08-20

### Fixed

- Six export actions were offered by dashboards that cannot perform them, and choosing one failed silently: no file, no error. The structural formats are generated server-side, so a dashboard rendered without an export endpoint has nothing to ask. Unavailable items now render `aria-disabled` with the reason in words, keeping them in the tab order.
- PNG export produced nothing on a large diagram: past roughly 268 megapixels the browser returns a blank canvas. The scale is now fitted to what a canvas will rasterise, never below 1x, and refuses outright when even 1x will not fit, pointing at SVG or focusing a table instead.

## [1.9.0] - 2026-08-18

### Added

- The Focus picker is searchable, matching anywhere in the name with the matched span highlighted and the number of matches announced. It was a native dropdown, unusable at a couple of hundred tables. Reported by Alberto Peripolli (@trippo).
- The diagram is operable from the keyboard. Table names, enum type labels and health markers answer Enter and Space, Escape closes a menu and returns focus to whatever opened it, and each trigger has a visible focus ring.
- The rendered diagram names and describes itself for assistive technology (`accTitle` / `accDescr`), tracking the view you are looking at: table and relationship counts, the active filter, and the focused table with its depth.
- An accessibility check runs on every push: axe-core scans the dashboard and its overlays against WCAG 2.2 AA, as its own CI step. Run it locally with `npm run test:a11y`.

### Fixed

- The zoom slider had a tooltip but no accessible name. Nothing changes visually.

### Upgrading

- Nothing to do, unless you published the dashboard view with `vendor:publish --tag=truss-views`. Focus changed from a `<select>` to a combobox, and a published copy of the old view leaves it inert. Re-publish to pick it up.
- This closes the Level A keyboard failures found in the dashboard. It is not an audit of every success criterion and not a claim of WCAG conformance: https://trussphp.com/guides/accessibility/.

## [1.8.4] - 2026-08-17

### Fixed

- A configured but unusable cache store could fail `php artisan migrate` and take the dashboard down with a 500. Truss now treats an unreachable cache the way it treats an unreachable database: the structure is read live and not cached, the dashboard says why, and the migration listener never throws. The commands print a notice and keep working. `truss:rebuild` is the deliberate exception and still exits non-zero, since storing the snapshot is its only job. Reported by @HafizMMoaz.

## [1.8.3] - 2026-08-12

### Fixed

- On a connection with a table prefix, every table rendered as an empty block with no relationship lines, and native column comments vanished from `truss:export` annotations. Laravel reports prefixed names but prepends the prefix again to names passed back in, so introspection was asking for `portal_portal_users`. The prefix is now suspended for the duration of a snapshot. Reported by @locshino.
- Export annotations could pick up comments from another database on the same server, since the listing was unscoped. It is now scoped to the connection's own schema.

## [1.8.2] - 2026-08-12

### Fixed

- A clean install could return a 500 from the schema endpoint on any app whose default filesystem disk is remote (for example `FILESYSTEM_DISK=s3`). **The diff baseline disk now defaults to `local`** rather than following the application, every baseline operation degrades instead of throwing, and the failure is explained in the dashboard and in `truss:diff` rather than being silent.
- The dark border around a table was drawn on three sides only, leaving the body outlined in the pale hairline colour. Reported by Alberto Peripolli (@trippo).

### Changed

- A custom theme no longer flattens the table outline and the row separators into one colour: the row hairline is derived as a translucent tint of `border`. **Existing custom themes will show lighter row separators than before.** A border given as `rgb()`, `hsl()` or a colour keyword is unchanged, since tinting needs the colour channels.

## [1.8.1] - 2026-08-11

### Fixed

- Filtering while a table was focused emptied the diagram with no explanation, since the two selections compose. The empty state now names both and offers **Clear focus** when dropping the focus would show something. Thanks to @trippo for reporting it, after spotting it in @PovilasKorop's Laravel Daily video.

### Changed

- Dashboard copy no longer uses em dashes. Wording only.

## [1.8.0] - 2026-08-10

### Added

- Truss as AI context: the export doubles as grounding context for a coding agent.
  - **Annotations**: declare business meaning a type cannot express under `truss.annotations`, or read it from native database comments by keeping `'database'` in `annotations.source`. Rendered into every text format, stripped with `--no-annotations`. Structure only: a comment is part of the `CREATE TABLE` definition.
  - **`--compact`**: drop column defaults and non-unique indexes without losing any table, column or foreign key.
  - **`--focus=<table>` / `--depth=<n>`**: reduce the export to a table and its foreign-key neighbourhood.
  - **`llm` format**: a dense, token-trimmed plaintext format for feeding an agent.
  - **`truss.export.default_format`** for the format used when none is given.
- A gated `GET {prefix}/export/{format}` route serving the same export as the command and facade, so the dashboard download and any HTTP client share one pipeline.
- An optional read-only MCP server exposing the live schema to a coding agent over local stdio, built on `laravel/mcp`. Tools `list_tables`, `describe_table`, `get_schema`, `focus_table` and `get_structural_review`, plus a `truss://schema` resource. Opt in with `composer require laravel/mcp` and `php artisan mcp:start truss`; toggle with `truss.mcp.enabled`. Every tool advertises `readOnlyHint`. No row data, and the same exclusion and managed-connection safeguards as the rest of Truss.
- A fluent, immutable facade for building exports: `Truss::snapshot()->focus('orders', depth: 1)->compact()->toDbml()`, with `only()`, `except()`, `focus()`, `compact()`, `withoutAnnotations()`, `fresh()` and `connection()`.

### Changed

- The dashboard generates structural downloads (DBML, Markdown, JSON, CSV) server-side through the gated export route instead of duplicating the generators in JavaScript, so all three surfaces produce identical output. PNG and SVG are still rendered in the browser.
- CI runs the test suite against MySQL and Postgres containers in addition to SQLite.

## [1.7.0] - 2026-08-05

### Added

- A `SECURITY.md` policy documenting a private disclosure channel and the reporting scope.

### Changed

- The frontend test suites (Vitest and Playwright) now run in CI on every push and pull request.
- The development test runner (Vitest) was upgraded to 4.x. Test tooling only.

### Security

- Every GitHub Actions reference is pinned to a full commit SHA, so a moved or compromised tag cannot redirect a workflow.
- Added Dependabot for GitHub Actions, Composer and npm, weekly with a seven-day cooldown, so the pinned SHAs stay current.

## [1.6.1] - 2026-08-03

### Fixed

- Theming now re-skins the whole diagram, not just the tables. A custom `truss.theme` palette left the relationship lines and labels, the background grid and the dark-mode rows on the shipped Blueprint colours.

## [1.6.0] - 2026-08-03

### Added

- Theming and custom palettes under `truss.theme`: semantic knobs (`accent`, `background`, `surface`, `text`, `border` and more) plus two font families re-skin the whole dashboard in both light and dark. Only the knobs you set are overridden. Delivered as a same-origin stylesheet, so a strict CSP still needs only `style-src 'self'`, with no build step. Invalid values fall back to the default rather than breaking the sheet.
- `php artisan truss:export` writes the structure to DBML, JSON, CSV, a Markdown data dictionary or Mermaid. Writes to stdout or a file with `--output`, filters with `--tables` / `--exclude` (config `excluded_tables` always wins), targets a connection with `--connection`, rebuilds with `--fresh`. Output is deterministic, so `--check` fails the build when a committed export has gone stale. Exit codes: `0` written or up to date, `1` drift, `2` usage or runtime error.

### Removed

- The unused `truss.diagram.theme` config key, which was wired to nothing. Theme selection lives under `truss.theme`.

### Fixed

- The dashboard toolbar no longer overflows the viewport on a small desktop. Secondary controls fold into the more menu below 1024px, the selects are width capped, and the search field can shrink.
- On a phone the legend opens as a top-right dropdown, matching the changes and health panels, instead of a full-width bottom sheet.

## [1.5.0] - 2026-07-30

### Added

- Schema doctor: `php artisan truss:doctor` (aliased `truss:check`) reviews the structure for problems visible from structure alone, such as a table with no primary key, an unindexed foreign key, duplicate indexes, a foreign key type mismatch or money stored as a float. Thirteen rules across integrity, index and type categories, with presets (recommended, strict, none), per-rule and per-category config, ignore patterns, console and JSON output and CI exit codes. Deterministic and structure only, with no AI and no network call. Configured under `truss.doctor`.
- Schema doctor in the dashboard: a Health panel lists findings grouped by table, badges affected tables by worst severity, marks heuristic findings, marks the offending column on the diagram and focuses a table when you click it. Flagging is toggled with `truss.doctor.flag_tables`, the panel with `truss.doctor.dashboard`.

## [1.4.2] - 2026-07-29

### Changed

- The connection switcher label reads "Connections" instead of "Conn".
- The legend overlay anchors to the dashboard container rather than the viewport, so it stays placed when the dashboard is embedded below other page chrome.

## [1.4.1] - 2026-07-29

### Changed

- Toolbar and overlay labels read in sentence case instead of all caps, matching the documentation site. Diff badges read "Added" / "Removed" / "Changed". Visual only.

## [1.4.0] - 2026-07-29

### Added

- Schema diff: after each migration Truss records the previous schema as a baseline and compares it against the current one. The dashboard gains a Changes panel listing every added, removed or changed table, column, index and foreign key, and `php artisan truss:diff` prints the same in the terminal. The baseline is a structure-only JSON file, the only thing Truss writes to disk, at `truss/baselines/{connection}.json` on the disk set by `truss.diff.disk`. Set `TRUSS_DIFF_ENABLED=false` to write nothing at all.

## [1.3.2] - 2026-07-29

### Changed

- The toolbar shows the lowercase `truss` wordmark in IBM Plex Mono, matching the documentation site. Visual only.

## [1.3.1] - 2026-07-28

### Fixed

- Introspection is now scoped to the connection's own database. On a server hosting more than one, `truss:show`, `truss:rebuild` and the diagram listed every reachable database's tables, which was slow and could collapse same-named tables into each other. The current schema now resolves per driver: the database name on MySQL, the search-path schema on PostgreSQL, `main` on SQLite. Thanks to @santos-sabanari for the diagnosis and @m0shiurX for the fix.

## [1.3.0] - 2026-07-27

### Added

- Data dictionary and DBML exports. The export button saves the current selection as a Markdown data dictionary or a DBML file that opens in [dbdiagram.io](https://dbdiagram.io), and the per-table menu gains Download Markdown. Generated in the browser, structure only. DBML relationships are included only when both tables are in view, and the native type mapping is best-effort.

## [1.2.0] - 2026-07-24

### Changed

- Self-referential foreign keys (such as `parent_id` on `categories`) are marked with a `self-ref` note on the column instead of a looping relationship line, which Mermaid drew as a large sweeping curve. Ordinary relationships are unaffected.

## [1.1.0] - 2026-07-23

### Added

- `truss:show`: print the database structure as a terminal table (table, column count, foreign-key count). Structure only.
- `truss:open`: open the dashboard in the default browser, honouring the configured route prefix and app URL.

## [1.0.0] - 2026-07-23

First stable release. The API, config and authorization model are considered stable and will follow semantic versioning from here.

### Added

- Diagram image export: save the current selection as a PNG or SVG. Fully client-side and CSP-safe, with labels flattened to SVG text and the font embedded, so the output is theme-matched anywhere.

## [0.3.0] - 2026-07-23

### Added

- Per-table menu: click a table name to focus or unfocus it, copy its structure as JSON, or download it as JSON or CSV. Generated in the browser, structure only.

## [0.2.0] - 2026-07-23

### Added

- Deep-linkable views: connection, filter, focus, depth and type-label mode are reflected in the URL query string (for example `/truss?focus=projects`) and seed the initial view on load, so a view can be bookmarked and shared.

## [0.1.0] - 2026-07-23

### Added

- Introspection layer: composite-first value objects (`Table`, `Column`, `Index`, `ForeignKey`), a `SchemaSerializer`, and a `SnapshotBuilder` reading the live connection via Laravel's native schema introspection, with an in-memory SQLite replay fallback.
- Caching: a per-connection `SchemaCacheRepository` respecting `cache.ttl`, a listener that rebuilds after migrations, and `truss:rebuild`.
- HTTP layer: the dashboard page and a JSON schema endpoint behind the fixed `viewTruss` gate, with a production-gated authorization model (an email allow-list default gate, overridable per app), configurable auth-context middleware, and 404 on denial.
- Frontend: a client-side ER diagram rendered with Mermaid, with focus mode, text filter, native/Laravel type labels and clickable `enum`/`set` value popovers.
- Map-style pan and zoom (drag, wheel, pinch) with a readable auto-fit floor and a Fit button.
- A light and dark "blueprint" theme, a Node-triad brand mark, and a self-hosted, CDN-free asset pipeline (vendored Mermaid and IBM Plex Mono served from a gated package route).
- Documentation site built with Astro and Starlight.
