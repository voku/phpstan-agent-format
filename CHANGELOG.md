# Changelog

All notable changes to `voku/phpstan-agent-format` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.8.0] - 2026-12-24

Two new hints warn agents before they change the signature of a method that other classes override. Only reports with such errors change.

Check this point when you update from 0.7:

- Scripts that use `kind` or `clusterId` get new values for the rules `method.childReturnType`, `method.childParameterType` and, if a method other than a constructor gets too many arguments, `arguments.count`.

### Added

- Cluster kinds `incompatible-override` and `extra-arguments` with their own repair hints. In some test runs, agents fixed these errors with new native types or parameters, and then classes that override the method would no longer load.

## [0.7.0] - 2026-12-23

TOON, markdown and compact text now switch to the list by file much earlier, so agents can read a report with about 20 errors at once. With many more errors, the list is still longer than that. JSON and NDJSON keep their format.

Check this point when you update from 0.6:

- Scripts that parse TOON, markdown or compact text get the list by file for much smaller reports than before. In TOON, the report then has `files` and no `clusters`, and it can have `declarations`.

### Added

- TOON, markdown and compact text show the declarations of the methods, functions and classes that the messages are about below the list by file, as long as the report stays within 60 lines.

### Changed

- TOON, markdown and compact text list every issue by file if the report would have more than 60 lines. Before, the limits were only `maxClusters` and `tokenBudget`, so 12 errors could take 120 lines. In test runs, agents read only the last 80 lines or so and ran PHPStan a second time for the rest. Shorter reports still show the code.
- The hint for checks that are always true says to keep a check in a trait or a class that others extend if code that PHPStan does not see can need it.

## [0.6.0] - 2026-12-23

Reports with many errors now show every message instead of the code around some of them. Reports with few errors, JSON and NDJSON stay as they are, apart from the text of `nextStep`.

Check these points when you update from 0.5:

- Scripts that parse TOON, markdown or compact text have to expect a list by file instead of clusters: in TOON, the report then has `files` and no `clusters`.
- PHP code that reads `IssueCluster::$issuesPerFile` has to use `IssueCluster::$listedIssues`.

### Added

- TOON, markdown and compact text list every issue by file if there are more clusters than `maxClusters`, or if the clusters cannot show every message within `tokenBudget`. Each message appears once per file, with its rule and all of its lines. Before, the report had the code of some errors and only the number of the others. JSON and NDJSON keep their format.
- In these formats, issues beyond `tokenBudget` are listed in `omittedFiles` by rule and line, for example `argument.type:12,40`.

### Changed

- `nextStep` asks for one new run of the whole project. Before, it also suggested to analyse single files.
- Compact text prints one line per omitted file.
- `IssueCluster::$listedIssues` replaces `IssueCluster::$issuesPerFile`. It has every message of the cluster with its file, rule and lines.
- The README no longer promises token-efficient repair loops. In test runs with many errors, agents needed about as many tokens as with PHPStan's normal output.

## [0.5.1] - 2026-12-23

Update from 0.5.0 if you reformat stored PHPStan JSON exports: 0.5.0 can report 0 issues for a text that contains more than one export.

### Changed

- The instructions for agents in the README say that a missing or empty report is never a success.

### Fixed

- `formatPhpstanJsonExport()` no longer reports 0 issues for JSON that does not say so, for example `{}`, `[]` or an export with errors only in its `totals`. It throws an `InvalidArgumentException`.
- `formatPhpstanJsonExport()` rejects a text with more than one export: with a `JsonException`, or with an `InvalidArgumentException` if the exports are in one JSON array or object. Before, it could read only one of them and lose the errors of the others.

## [0.5.0] - 2026-12-23

The report is reworked around one question: what does an agent need to fix the cause of these errors? Programs that read JSON or NDJSON keep their fields. The layout of TOON, markdown and compact text changes.

Check these points when you update from 0.4:

- Scripts that parse TOON, markdown or compact text have to follow the new layout.
- Stored `clusterId` values no longer match, and some errors have another `kind`.
- An invalid regex in `redactPatterns` now stops PHPStan with a configuration error.
- `AgentErrorFormatter` and `AgentSerializerInterface` stay the same for PHP code. Constructors and methods of the classes behind them changed, for example `RelatedDefinitionExtractor::extract()`.

### Added

- Omitted issues are reported. A report that hits `maxClusters` or `tokenBudget` now has `summary.omittedClusters`, `summary.omittedIssues`, `summary.omittedFiles`, an `omittedFiles` list and a `nextStep`. Before, the remaining issues disappeared without a trace.
- `issueCount`, `additionalIssues` and `additionalIssuesOmitted` per cluster: distinct messages beyond `maxIssuesPerCluster` are listed or counted instead of being called duplicates.
- Cluster kinds `untyped-mixed-value`, `redundant-condition`, `unknown-class` and `syntax-error` with their own repair hints.
- `includeRelatedDefinition` finds declarations in other files, for example the signature of the called method, also when it comes from a trait or parent class. `relatedDefinition.relation` tells whether it is the `target` of the message or only the `enclosing` declaration.
- `scope` (function and line range around the issue) and the PHPStan `tip` per issue.
- `summary.incomplete` and a `nextStep` when PHPStan stopped early (syntax error, crash, unresolvable symbol or an `ignoreErrors` entry that names no error) and hides all other errors.
- `summary.fixableIssues` and `summary.fixableIgnoredIssues`: how many issues `phpstan analyse --fix` and `--fix-ignored` can repair (PHPStan 2.3.5+), also the ones that the report does not show.
- Cluster kinds `phpstan-internal-error`, `value-range-mismatch` and `ignore-count-mismatch` with their own repair hints.
- `identifierDocs`: the address of PHPStan's documentation of error identifiers, if a cluster has no repair hint.
- `ignorable: false` in JSON and NDJSON for issues that PHPStan does not allow to be ignored.

### Changed

- TOON, markdown and compact text are a lean projection of the report: relative paths, no empty fields, each repair hint once in `repairGuide`, no repeated snippets, tips or paths. Markdown now contains code and tips, compact text contains the messages with file and line.
- Clusters follow the likely cause: the same message about one symbol is grouped across files, `mixed` errors are grouped per function or with the undefined method that causes them, all users of an unknown class are one cluster.
- Clusters are sorted by importance: blocking problems first, then the clusters with the most issues.
- `clusterId` no longer depends on line numbers. All ids change once with this release.
- `tokenBudget` is measured on the serialized report and is a limit now. Before, reports could exceed it by half.
- `nullCoalesce.*`, `isset.*`, `empty.*` and "always true/false" errors are `redundant-condition` instead of `nullable-propagation`: there is no null to handle.
- The hint for unspecific errors no longer claims a cause and refers to the PHPStan message.
- `redactPatterns` now also covers issue messages, PHPStan tips, context trace summaries, expected and inferred types, symbol names and `scope`. Before, a message could show the secret that was redacted in the snippet beside it. File paths, rule identifiers and ids are not rewritten. Reports in which no pattern matches stay the same.
- An invalid pattern in `redactPatterns` is now a configuration error, also on green runs. Before, it was skipped with a PHP warning and the report was written without it. `redactPatterns` that is not a list of strings, which only the PHP API lets through, is an error too.

### Fixed

- Errors in traits point to the file of the trait and show its code. Before, they named the file of the class that uses the trait, with a line number of the trait.
- `phpstanVersion` reports the installed version instead of `2.1.x`.
- Hints are derived from the identifier and the types. A method name that contains "null" no longer makes an error a nullability problem.
- Symbols and types are extracted correctly from more messages (constructors, closures, generic classes, `Cannot … on mixed`).
- Tips no longer advise agents to disable `treatPhpDocTypesAsCertain`.
- Source files that are not UTF-8, tips with certain Unicode characters and attributes with `INF` or `NAN` no longer stop the report with a `JsonException`. Bytes that are not UTF-8 are replaced.
- `relatedDefinition` compares full class names, so it cannot show a class with the same short name from another namespace.
- `redactPatterns`: patterns with delimiters, such as `/api_key=\S+/i` or `~token=\S+~i`, silently redacted nothing. They are now applied with and without the delimiters. A pattern that is meant literally but looks like that, such as `#[0-9]+#`, can redact more than before; write `\#[0-9]+#` to avoid it.
- `redactPatterns`: a pattern with an escaped slash, such as `path\/key=\S+`, was rejected as invalid.
- `redactPatterns`: if a pattern fails on a text, for example because of PCRE's backtrack limit, the text is replaced by a marker. Before, it was printed unredacted. The same marker replaces a text in which a pattern such as `key=.{3}` cut a UTF-8 character; before, such a text ended the run without a report.
- `relatedDefinition`: a secret that contains `;` or `{` is redacted before the declaration is cut there, so its first part no longer stays visible.
- Markdown and compact output: line breaks and quotes in messages, titles, refs, rule identifiers and file names can no longer add lines or fields to the report. Quotes and backslashes in quoted compact values are escaped now.
- Markdown output: messages, tips, definitions and notices that rendering would change, for example `list<Error>`, `image/*` or `__DIR__`, are written as code.
- `int<…>` and `float<…>` ranges are no longer taken for generic types.
- The content of quoted string types such as `'HTTP 200 OK'` is no longer taken for a range, a number or a generic type.
- "Always true/false" errors on one side of `&&`, `||`, `and` and `or` are `redundant-condition`, too, and an unknown attribute class is an `unknown-class`.
- `empty.notAllowed` and `missingType.checkedException` no longer get hints about dead checks and missing types.
- Types and symbols are no longer read from the pattern that a message about an ignored error quotes.
- Tips keep type arguments: `array<int, string>` was shortened to `array`.
- `typeOrigin: returned-value` matches the tip that PHPStan really gives.
- `formatPhpstanJsonExport()` accepts text after the JSON, such as `Elapsed time: …` in a capture that includes stderr.

## [0.4.1] - 2026-12-18

### Fixed

- The Composer dist archive no longer ships `.release/`, `composer.lock`, `phpstan.neon.dist` and `renovate.json`.

## [0.4.0] - 2026-11-19

### Fixed

- Register `ArchitectureNoticeBuilder` explicitly for PHPStan 2.1 DI compatibility; keep the existing formatter constructor and optional architecture context behavior.

### Added

- Preserve PHPStan 2.3.5+ explicit `isFixable()` / JSON `fixable: true` evidence as optional `fixable: true` on representative agent issues; omit when false or unsupported. Keep fix hints advisory and do not execute `--fix`.
- Regression tests for upstream CLI/JSON fixability parity, legacy reports, and immutable issue transformations; test compatibility with PHPStan 2.1.50 and strict-rules 2.0.11 in CI.

## [0.3.2] - 2026-10-18

### Fixed

- `agentFormat.itpContext`: errors reported inside a trait now also resolve the rules of the trait's source file (`getTraitFilePath()`), even when `getFile()` is only a display label and `getFilePath()` names the using class.
- `agentFormat.itpContext`: a broken architecture context can no longer abort the report. An unresolvable rule becomes one advisory `architecture[unavailable]` notice, and a rule id matching `redactPatterns` is dropped and counted in an `architecture[omitted]` notice; all PHPStan issues and the exit code stay unchanged. A missing `voku/itp-context` remains a loud configuration error.

## [0.3.1] - 2026-10-15

### Fixed

- Added regression coverage for advisory notice redaction: stable opaque notice IDs remain unchanged, sensitive IDs fail closed before redaction can collapse distinct IDs, and all supported serializers preserve deterministic notice output.

## [0.3.0] - 2026-10-14

### Added

- Optional `agentFormat.itpContext`: appends the `voku/itp-context` architecture rules of the files that carry file-specific PHPStan issues as advisory, redacted, budget-aware `notices` (one `architecture[<rule id>]` notice per rule; none for green runs, for issues in unannotated files or for file-independent errors; never affecting issue counts or the exit code). Stateless: no Git, JSON sidecar, collector or hook is involved.

## [0.2.1] - 2026-07-30

### Fixed

- Render enum attribute arguments as `EnumClass::Case` labels before serializing related-definition context, including non-backed enums.

## [0.2.0] - 2026-07-08

### Added

- Implemented `includeDocblock` and `includeRelatedDefinition` as active formatter options.
- Added parser-backed symbol scanning with `voku/simple-php-code-parser` for related declarations, attributes, and docblock lookup.
- Added optional related-definition attribute context to help agents understand framework annotations/attributes near reported symbols.

### Changed

- Redaction is shared across snippets, docblocks, related declarations, and related attributes.
- Token-budget reduction now removes optional extracted context before trimming core issue summaries.

## [0.1.1] - 2026-04-28

### Fixed

- Fixed the config : extension.neon

## [0.1.0] - 2026-04-28

### Added

- Initial release of `voku/phpstan-agent-format`.
- Added a custom PHPStan error formatter named `agent`.
- Added compact, deterministic repair envelopes for coding agents.
- Added clustering for related PHPStan findings to reduce repeated symptom-fixing.
- Added structured repair metadata, including:
    - schema information
    - representative issue context
    - symbol hints
    - source snippets
    - context traces
    - root-cause summaries
    - repair-strategy summaries
- Added multiple output modes for different agent and CI workflows:
    - TOON
    - JSON
    - NDJSON
    - Markdown
    - compact text
- Added default formatter configuration through `extension.neon`.
- Added support for reformatting existing PHPStan `--error-format=json` exports through
  `AgentErrorFormatter::formatPhpstanJsonExport()`.
- Added richer issue normalization based on PHPStan identifiers, symbol context, and type-origin hints.
- Added metadata normalization for sparse PHPStan issues while preserving nested metadata.
- Added support for detecting generic type identifiers that contain digits.
