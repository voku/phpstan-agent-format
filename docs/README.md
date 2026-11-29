# Documentation

Reference for `voku/phpstan-agent-format`. Start with the [README](../README.md) for install and the first run.

| Document | Covers |
|---|---|
| [agent-workflow.md](agent-workflow.md) | Agent prompt, recommended repair loop, PHPStan 2.3.5+ `fixable` metadata, `--fix` caveats, reformatting `--error-format=json` exports |
| [configuration.md](configuration.md) | Full `agentFormat` example, all options with defaults, redaction (security and privacy) |
| [output.md](output.md) | Output modes, TOON and JSON envelope shape, context-rich representative issues, example outputs |
| [how-it-works.md](how-it-works.md) | Clustering strategy, cluster kinds, token-budget reduction order |
| [architecture-context.md](architecture-context.md) | Optional `agentFormat.itpContext` notices from `voku/itp-context` |
| [why.md](why.md) | Why raw PHPStan output is poor agent input, with before/after examples |
| [suckup.de-phpstan-agent-format.md](suckup.de-phpstan-agent-format.md) | Long-form article: "Stop Feeding AI Agents Console Garbage" |
