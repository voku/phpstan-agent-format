# voku/phpstan-agent-format

**Your coding agent burns repair attempts re-reading raw PHPStan lines and patching one symptom at a time; `--error-format=agent` hands it one deterministic repair envelope that groups related errors by likely root cause instead.**

You get:

- **Clusters, not lines.** Related errors become one cluster with `kind`, `rootCauseSummary`, `repairStrategySummary`, `affectedFiles`, source snippet, `symbolContext` and `contextTrace`; repeated symptoms are counted in `suppressedDuplicates` instead of repeated.
- **Same input, same bytes.** Serializer output is asserted deterministic in the tests, and when a report exceeds `tokenBudget` (default `12000`) it is reduced in a fixed order and flagged with `summary.tokenStats.wasReduced`.
- **PHPStan stays the judge.** The exit code is PHPStan's (`1` with errors, `0` when green), snippets are redacted with `redactPatterns` before serialization, and fix hints stay advisory: the formatter never runs `--fix`.

> Works with [Agent Loop](https://github.com/voku/agent-loop) — a deterministic, local-first workflow for coding agents — and on its own with any agent that reads PHPStan output.

## Quickstart

```bash
composer require --dev voku/phpstan-agent-format
```

Add the extension to your `phpstan.neon`:

```neon
includes:
    - vendor/voku/phpstan-agent-format/extension.neon

parameters:
    level: max
    paths:
        - src
```

Run PHPStan with the `agent` formatter:

```bash
vendor/bin/phpstan analyse --error-format=agent
```

That is enough to get agent-ready [TOON](https://github.com/helgesverre/toon) output. JSON, NDJSON, Markdown and compact text are one option away ([output modes](docs/output.md)).

### What your agent sees instead

A `UserMailer::notify(?string $email, ?string $backup)` that passes both values to `send(string $email)`. Plain `--error-format=raw` gives the agent two unrelated-looking lines:

```text
src/UserMailer.php:11:Parameter #1 $email of method UserMailer::send() expects string, string|null given. [identifier=argument.type]
src/UserMailer.php:12:Parameter #1 $email of method UserMailer::send() expects string, string|null given. [identifier=argument.type]
```

`--error-format=agent` gives it one cluster with a cause and a repair direction (first 19 lines of the real report):

```text
tool: phpstan-agent-format
phpstanVersion: 2.3.7
summary:
  totalIssues: 2
  clusters: 1
  suppressedDuplicates: 0
  tokenStats:
    estimatedTokens: 1175
    tokenBudget: 12000
    wasReduced: false
clusters[1]:
  - clusterId: 7d5a257c3c63
    kind: nullable-propagation
    ruleIdentifier: argument.type
    rootCauseSummary: Nullable value reaches a non-null expectation.
    repairStrategySummary: Constrain nullability earlier or widen the target type to accept null.
    confidence: 0.65
    affectedFiles[2]: "src/UserMailer.php:11","src/UserMailer.php:12"
    representativeIssues[2]:
```

Captured with PHPStan 2.3.7 at `level: max`; PHPStan printed absolute paths, shortened here to `src/`. The remaining lines are the two representative issues, each with `symbolContext` (expected `string`, inferred `string|null`), a source snippet, a three-hop `contextTrace` and the `relatedDefinition` of `UserMailer::send` (lines 5-7). Two runs on the same input produced byte-identical reports, and both exited `1`. More complete envelopes: [docs/output.md](docs/output.md) and [`examples/`](examples/).

### Give your agent this prompt

> You are fixing PHPStan issues in this repository.
> Run `vendor/bin/phpstan analyse --error-format=agent`.
> Read the TOON envelope.
> Pick **one cluster** at a time.
> Use `rootCauseSummary`, `repairStrategySummary`, `symbolContext`, snippets, and `contextTrace` to understand the root cause.
> Make the **smallest safe code change** that removes the reported issue without changing unrelated behavior.
> Re-run PHPStan after each change and confirm the cluster disappears before moving on.

The full loop, PHPStan 2.3.5+ `fixable` metadata and why not to run `--fix` in a read-only workflow: [docs/agent-workflow.md](docs/agent-workflow.md).

## How it works

```text
PHPStan errors ─► normalize (snippet, symbolContext, contextTrace, related definition, redaction)
               ─► cluster by rule family, symbol, nearby lines, type origin
               ─► reduce to tokenBudget in a fixed order
               ─► serialize: toon (default) | json | ndjson | markdown | compact
```

`repairStrategySummary` is a hint, not a verified fix. The agent repairs one cluster; PHPStan confirms it is gone. Details: [docs/how-it-works.md](docs/how-it-works.md).

## Documentation

| I want to… | Read |
|---|---|
| Hand the report to an agent and run a safe repair loop | [docs/agent-workflow.md](docs/agent-workflow.md) |
| Tune clusters, snippets, token budget or redaction | [docs/configuration.md](docs/configuration.md) |
| Pick an output mode and see the full TOON/JSON envelope | [docs/output.md](docs/output.md) |
| Understand clustering and token-budget reduction | [docs/how-it-works.md](docs/how-it-works.md) |
| Add architecture rules from `voku/itp-context` to the report | [docs/architecture-context.md](docs/architecture-context.md) |
| Reformat an existing `--error-format=json` export | [docs/agent-workflow.md#reformat-existing-json-exports](docs/agent-workflow.md#reformat-existing-json-exports) |
| Read why raw output turns agents into slot machines | [docs/why.md](docs/why.md) and the [long-form article](docs/suckup.de-phpstan-agent-format.md) |
| See all docs | [docs/README.md](docs/README.md) |
| See what changed between versions | [CHANGELOG.md](CHANGELOG.md) |

## Related

- [voku/agent-loop](https://github.com/voku/agent-loop) — governed coding-agent workflow (approved Contracts, explicit next actions, evidence before "done"); it uses this formatter as a dev dependency for agent-facing PHPStan reports.
- [voku/itp-context](https://github.com/voku/itp-context) — attaches architecture rules to PHP code via `#[Rule(...)]` attributes and typed enums; with `agentFormat.itpContext: true` the rules of the files with PHPStan issues appear as advisory notices ([docs](docs/architecture-context.md)).

## Development

```bash
composer install
composer test && composer lint && composer phpstan
```

CI dogfoods both modes: PHPStan runs once with the default formatter, once with `--error-format=agent`, and again against committed fixture configs that exercise the agent envelope on real output (`composer phpstan-compare`, `composer phpstan-compare-reduced`).

## License

[MIT](LICENSE)
