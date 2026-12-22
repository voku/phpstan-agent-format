# Changelog

All notable changes to `voku/phpstan-agent-format` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- `phpstanVersion` names the PHPStan version that runs instead of always `2.1.x`; it is `unknown` if the version cannot be determined.
- Errors inside a trait are located in the trait file, with its snippet, docblock and related definition, instead of the line of the trait in the file of the using class. A `trait-context` hop, which replaces `trait-declaration`, names the using class. Reformatted JSON exports no longer keep `(in context of …)` in the path.
- Superfluous null handling is no longer reported as `nullable-propagation` with the advice to accept null. Fix hint and cluster kind now come from one table of error identifiers, so they always agree, and class names such as `NullLogger` or `TemplateRenderer` no longer decide them.
- `int<…>` and `float<…>` ranges are no longer treated as generics.
- `inferredType` is no longer cut at the first dot, as in `array{a: int, ...}`, `float<0.0, 1.5>` or `'a.b'`, and is also read from "might not exist on" messages.
- Unmatched and miscounted ignores get the advice to change the ignore, not the types. Malformed ignore comments have their own kind, and the quoted pattern no longer yields types or symbols.
- A PHPStan crash is no longer reported as a generics problem, and a PHP syntax error no longer as a type problem.
- PHPStan tips keep type arguments: `array<int, string>` was shortened to `array`. They also keep all their lines (up to 500 characters) instead of the first one, and name the PHPStan config file instead of `%configurationFile%`.
- `typeOrigin: returned-value` matches the `@phpstan-impure` tip that PHPStan really gives.
- Issues that are not about types, such as dead code, a missing `#[\Override]`, impure code, unused `@throws` tags or undefined variables, no longer get the advice to align types. Issues of an unknown kind only get it if PHPStan names an inferred type.
- One error in a trait is one cluster instead of one per class that uses the trait, which could use up `maxClusters`.
- `formatPhpstanJsonExport()` accepts text after the JSON, such as `Elapsed time: …` in a capture that includes stderr.

### Added

- `summary.incomplete: true` when PHPStan hit a syntax error, a crash, an unresolvable symbol or an `ignoreErrors` entry without a message or an identifier, and left out all other errors.
- `summary.omittedClusters` and `summary.omittedIssues` when there are more clusters than `maxClusters`.
- `summary.fixableIssues`, `summary.fixableIgnoredIssues` and `fixableCount` per cluster count what `phpstan analyse --fix` and `--fix-ignored` can fix (PHPStan 2.3.5+). Markdown and compact output show the counts, too.
- `identifierDocs`: the URL pattern of PHPStan's documentation of error identifiers.
- `ignorable: false` on issues that PHPStan does not allow to be ignored.
- Compact output shows the first location of each cluster (`at=…`).
- Cluster kinds `redundant-null-handling`, `invalid-null-syntax`, `known-condition`, `too-wide-type`, `value-range-mismatch`, `undefined-variable`, `dead-code`, `discarded-result`, `missing-return`, `missing-override-attribute`, `purity-contract`, `throws-contract`, `deprecated-usage`, `debug-output`, `invalid-ignore-comment`, `syntax-error`, `phpstan-internal-error` and `unresolvable-symbol`.
- README: how an agent should use `phpstan analyse --fix`, and example reports from a real run.

### Changed

- The lock file and CI use PHPStan 2.4.1, CI also runs on PHP 8.5, and the analysis of `src` against the real PHPStan classes is part of it.
- The hint for `nullable-propagation` no longer leads with widening the target type.
- `affectedFiles` is empty for errors without a file; the synthetic location `unknown.php:1` remains on the issue.
- The seventh parameter of `ContextTraceBuilder::build()` is `?string $traitContext` instead of `?FileLocation $traitLocation`.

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
