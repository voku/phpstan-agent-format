# Changelog

All notable changes to `voku/phpstan-agent-format` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `summary.suppressedClusters` and `summary.suppressedClusterIssues` say how many clusters `maxClusters` cut from the report, and how many issues they contain. They appear in every output mode, and only when clusters were cut.

### Changed

- `redactPatterns` now also covers issue messages, PHPStan tips, context trace summaries, expected and inferred types, and symbol names. Before, a message could show the secret that was redacted in the snippet beside it. File paths, rule identifiers and ids are not rewritten. Reports in which no pattern matches stay the same.
- An invalid pattern in `redactPatterns` is now a configuration error, also on green runs. Before, it was skipped with a PHP warning and the report was written without it. `redactPatterns` that is not a list of strings, which only the PHP API lets through, is an error too.

### Fixed

- `redactPatterns`: patterns with delimiters, such as `/api_key=\S+/i` or `~token=\S+~i`, silently redacted nothing. They are now applied with and without the delimiters. A pattern that is meant literally but looks like that, such as `#[0-9]+#`, can redact more than before; write `\#[0-9]+#` to avoid it.
- `redactPatterns`: a pattern with an escaped slash, such as `path\/key=\S+`, was rejected as invalid.
- `redactPatterns`: if a pattern fails on a text, for example because of PCRE's backtrack limit, the text is replaced by a marker. Before, it was printed unredacted. The same marker replaces a text in which a pattern such as `key=.{3}` cut a UTF-8 character; before, such a text ended the run without a report.
- `relatedDefinition`: a secret that contains `;` or `{` is redacted before the declaration is cut there, so its first part no longer stays visible.
- A PHPStan tip with a character such as `Å`, or one that starts with `„` or `…`, no longer ends the run with "Malformed UTF-8 characters" and without a report.
- Markdown and compact output: line breaks and quotes in messages, titles, refs, rule identifiers and file names can no longer add lines or fields to the report. Quotes and backslashes in quoted compact values are escaped now.
- README: the order of the token budget reduction steps, and that a report can still be over the budget after the last step.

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
