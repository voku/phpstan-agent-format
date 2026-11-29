# How it works

PHPStan errors are normalized (snippet, `symbolContext`, `contextTrace`, optional docblock and related definition, redaction), clustered, reduced to the `tokenBudget`, and serialized in the configured [output mode](output.md).

## Clustering strategy

First-pass clustering groups by:

- same PHPStan error-identifier family when available, otherwise same rule identifier
- same symbol context when detected
- same file + nearby line bucket
- same type-origin hint

Cluster kinds include:

- 🔴 nullable propagation
- 🟡 missing type declaration
- 🟠 generic/template drift
- 🟣 array shape drift
- 🔵 undefined member from inferred type
- ⚪ invalid offset access
- 🟤 stale ignore/baseline noise
- ⚫ fallback: repeated same-rule same-symbol

## Token budget reduction strategy

When estimated tokens exceed `tokenBudget`, degradation is deterministic and ordered:

1. Remove verbose/secondary details (secondary locations)
2. Shrink snippets to focused lines
3. Reduce representative issues per cluster
4. Keep root cause + repair strategy summaries last
