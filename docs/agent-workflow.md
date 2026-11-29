# Agent workflow

How to hand the `agent` report to a coding agent and what the agent may and may not do with it.

Paste this into your coding agent's system prompt or context:

> You are fixing PHPStan issues in this repository.
> Run `vendor/bin/phpstan analyse --error-format=agent`.
> Read the TOON envelope.
> Pick **one cluster** at a time.
> Use `rootCauseSummary`, `repairStrategySummary`, `symbolContext`, snippets, and `contextTrace` to understand the root cause.
> Make the **smallest safe code change** that removes the reported issue without changing unrelated behavior.
> Re-run PHPStan after each change and confirm the cluster disappears before moving on.

Recommended agent loop:

1. Read `summary` — understand total issue count and how many clusters were found.
2. Pick one cluster — use `kind`, `ruleIdentifier`, and `affectedFiles` to locate it.
3. Read the representative issue — `symbolContext` and the code snippet show where to act.
4. Make the smallest safe change, then re-run PHPStan.
5. Confirm the cluster is gone before picking the next one.

When an agent needs JSON instead of TOON (e.g. for structured tool output), set `agentFormat.outputMode: json`.

## PHPStan 2.3 auto-fix metadata

Starting with PHPStan **2.3.5**, a representative issue can include `fixable: true` when PHPStan explicitly provides an automatic AST fix. This also survives conversion from PHPStan's `--error-format=json` exports. The field is **omitted** for older PHPStan versions, non-fixable issues, and unknown fixability. `repairStrategySummary` is an advisory hint, **not** a verified automatic fix.

`phpstan analyse --fix` and `--fix-ignored` belong to **PHPStan itself**, not this formatter. Do not run them as part of a read-only reporting or approval workflow; they can modify source files or ignored-error configuration. Verify diffs and rerun analysis/tests before accepting any fix. The extension stays registered through `extension.neon` for compatibility with PHPStan 2.1+, even though PHPStan 2.3.5 adds optional attribute-based registration.

## Reformat existing JSON exports

If you already produce `phpstan --error-format=json`, reformat that payload without rebuilding your pipeline:

```php
$result = AgentErrorFormatter::formatPhpstanJsonExport($jsonString, $config);
```

`formatPhpstanJsonExport()` has no PHPStan `AnalysisResult`, so it emits no [architecture notices](architecture-context.md).
