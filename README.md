# voku/phpstan-agent-format

> 🚮 Stop feeding AI agents console garbage. Give them structured repair envelopes instead.

`voku/phpstan-agent-format` adds a custom PHPStan formatter named `agent` that emits compact, deterministic repair envelopes for coding agents.
The default output uses [TOON](https://github.com/helgesverre/toon) for token-efficient LLM repair loops.

---

## ⚡ Quick start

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

That is enough to get agent-ready TOON output.

---

## 🤖 Use as an agent skill

Paste this into your coding agent's system prompt or context:

> You are fixing PHPStan issues in this repository.
> Run `vendor/bin/phpstan analyse --error-format=agent`.
> Read the TOON envelope.
> Pick **one cluster** at a time.
> Use `rootCauseSummary`, `repairStrategySummary`, `symbolContext`, snippets, and `contextTrace` to understand the root cause.
> Make the **smallest safe code change** that removes the reported issue without changing unrelated behavior.
> Re-run PHPStan after each change and confirm the cluster disappears before moving on.

Recommended agent loop:

1. Read `summary` — understand total issue count and how many clusters were found. `suppressedClusters` says that `maxClusters` cut more of them.
2. Pick one cluster — use `kind`, `ruleIdentifier`, and `affectedFiles` to locate it.
3. Read the representative issue — `symbolContext` and the code snippet show where to act.
4. Make the smallest safe change, then re-run PHPStan.
5. Confirm the cluster is gone before picking the next one.

When an agent needs JSON instead of TOON (e.g. for structured tool output), set `agentFormat.outputMode: json`.

### PHPStan 2.3 auto-fix metadata

Starting with PHPStan **2.3.5**, a representative issue can include `fixable: true` when PHPStan explicitly provides an automatic AST fix. This also survives conversion from PHPStan's `--error-format=json` exports. The field is **omitted** for older PHPStan versions, non-fixable issues, and unknown fixability. `repairStrategySummary` is an advisory hint, **not** a verified automatic fix.

`phpstan analyse --fix` and `--fix-ignored` belong to **PHPStan itself**, not this formatter. Do not run them as part of a read-only reporting or approval workflow; they can modify source files or ignored-error configuration. Verify diffs and rerun analysis/tests before accepting any fix. The extension stays registered through `extension.neon` for compatibility with PHPStan 2.1+, even though PHPStan 2.3.5 adds optional attribute-based registration.

---

## 🚮 Why this exists

### The slot machine

We take PHPStan output, dump it into CI, copy it into an AI prompt, and then act surprised when the agent starts fixing symptoms instead of the problem.

❌ **bad:**

```bash
vendor/bin/phpstan analyse
```

Then copy 500 lines of terminal output into an AI tool and ask:

```text
please fix
```

Congratulations. You built a slot machine.

✅ **better:**

```bash
vendor/bin/phpstan analyse --error-format=agent
```

Then give the agent structured repair information:

```text
Read the summary.
Pick one cluster.
Understand the root cause.
Make the smallest safe change.
Run PHPStan again.
```

This is not magic. This is basic tooling hygiene.

### The problem with unstructured output

Static analysis output for humans is not automatically good input for agents.

Humans can read noisy CI logs and guess the hidden connection between ten errors. We can say: *"Ah, this is probably one nullable value leaking through the service layer."* Then we fix the source.

Agents are not there yet unless we give them better input.

Without structure, the agent sees this:

```
error
error
error
error
error
```

And then it does this:

```
change
change
change
change
break
```

That is not refactoring. That is automated panic.

### What structured output looks like

❌ **bad** (three separate errors, same root cause, no context):

```
src/UserMailer.php:42  — Parameter #1 $email expects string, string|null given.
src/UserMailer.php:84  — Parameter #1 $email expects string, string|null given.
src/UserRepository.php:129 — Parameter #1 $id expects int, int|null given.
```

Agent reaction: *Make everything nullable?*

No. Bad agent. Sit.

✅ **better** (one cluster, two files, clear repair path):

```
kind: nullable-propagation
rootCauseSummary: Nullable value reaches a non-null expectation.
repairStrategySummary: Constrain nullability earlier or widen the target type if the domain allows it.
affectedFiles:
  - src/UserMailer.php:42
  - src/UserMailer.php:84
  - src/UserRepository.php:129
```

Now we can work.

`voku/phpstan-agent-format` groups related findings, deduplicates repeated symptoms, and includes compact context traces — giving the agent something closer to a repair plan instead of a wall of terminal sadness.

And yes, this is still your job as a developer. The agent should not *decide architecture*. The agent should repair one cluster, with one small change, and then PHPStan should confirm that the problem disappeared.

Same rule as with legacy code: **first think, then change, then check**.

---

## ⚙️ Configure

```neon
includes:
    - vendor/voku/phpstan-agent-format/extension.neon

parameters:
    level: max
    paths:
        - src

    agentFormat:
        outputMode: toon
        maxClusters: 30
        maxIssuesPerCluster: 3
        snippetLinesBefore: 2
        snippetLinesAfter: 3
        includeDocblock: false
        includeRelatedDefinition: true
        tokenBudget: 12000
        redactPatterns:
            - '(?i)password\s*=\s*.+'
            - '(?i)api[_-]?key\s*=\s*.+'
            - '(?i)secret\s*=\s*.+'
```

Run:

```bash
vendor/bin/phpstan analyse --error-format=agent
```

### Configuration options

| Option | Default | Description |
|---|---|---|
| `outputMode` | `toon` | Serializer: `toon`, `json`, `ndjson`, `markdown`, `compact` |
| `maxClusters` | `30` | Maximum number of issue clusters in the report; the others are only counted, in `suppressedClusters` |
| `maxIssuesPerCluster` | `3` | Representative issues shown per cluster |
| `snippetLinesBefore` | `2` | Source context lines before the reported line |
| `snippetLinesAfter` | `3` | Source context lines after the reported line |
| `includeDocblock` | `false` | Includes the nearest relevant PHPDoc block for the reported symbol when available. |
| `includeRelatedDefinition` | `true` | Includes a compact declaration snippet plus parser-derived `line`/`endLine` range for the related class, method, function, property, or constant when it can be resolved safely. |
| `tokenBudget` | `12000` | Target size of the report; reduction is deterministic when exceeded (see [Token budget reduction strategy](#-token-budget-reduction-strategy)) |
| `redactPatterns` | `[]` | Regex patterns to redact secrets from messages, types, snippets, notices and the other texts (see [Security and privacy](#-security-and-privacy)) |
| `itpContext` | `false` | Append the architecture rules of the files that carry PHPStan issues as advisory notices (requires `voku/itp-context`, see below) |

### Architecture context from voku/itp-context

```neon
includes:
    - vendor/voku/phpstan-agent-format/extension.neon

parameters:
    errorFormat: agent

    agentFormat:
        itpContext: true
```

Then a plain `vendor/bin/phpstan analyse` is enough. The report gets an advisory `notices` section with the architecture rules of **the files in which PHPStan reports issues** (rules come from the `#[Rule(...)]` attributes of [`voku/itp-context`](https://github.com/voku/itp-context)). The formatter is a repair report, not an architecture index:

```text
file-specific PHPStan issues ─► their files (deduplicated) ─► ApplicableRuleResolver (itp-context) ─► one notice per rule id
```

- A green run gets no notices. An issue in a file without `#[Rule]` gets none either, and neither does a file-independent PHPStan error (for example an unmatched `ignoreErrors` pattern). A full `phpstan analyse` with one issue in `TokenParser.php` reports only the rules of `TokenParser.php`, not every rule of the project.
- Each rule is reported **once**, however many files with issues carry it. A notice has the id `architecture[<rule id>]`, the rule statement as title, the first three annotated symbols of the affected files (`+N more`) and the rule's `changeGuidance` in the message, and the rule's `refs`. It has no separate `subject`; the rule id is in the id.
- Notices are advisory: they never count as issues, never change error identifiers and never change the exit code. Real PHPStan errors still exit `1`.
- The notices are computed from the errors of the report itself, so warm-cache runs produce identical notices. There is no Git diff, no state file, no collector and no hook.
- Notices are redacted with `redactPatterns`, count toward `tokenBudget` (they are the last to be shortened and dropped) and are rendered in every output mode. Their text is untrusted data. A rule id that matches `redactPatterns` is rejected instead of rewritten, so use non-sensitive rule names.
- Without `itpContext` (or with `false`) the output is byte-identical to a run without the option.
- `itpContext: true` without `voku/itp-context` is a configuration error and fails loudly (also on green runs) with `agentFormat.itpContext requires voku/itp-context.`.
- Architecture context never hides real PHPStan issues. If a rule cannot be resolved (for example its enum is not autoloadable), the report still contains all issues and gets one `architecture[unavailable]` notice with the reason. A rule id that matches `redactPatterns` is never rewritten: that notice is dropped and counted in one `architecture[omitted]` notice. The exit code is unaffected in both cases.
- The integration only applies when PHPStan renders the report (`errorFormat: agent` or `--error-format=agent`). `formatPhpstanJsonExport()` has no `AnalysisResult` and emits no architecture notices.

### Context-rich representative issue example

When `includeDocblock` and `includeRelatedDefinition` are enabled, representative issues can include compact symbol context without expanding entire source files:

```json
{
  "message": "Parameter #1 $email expects string, string|null given.",
  "location": {
    "file": "src/UserMailer.php",
    "line": 42
  },
  "symbolContext": {
    "className": "UserMailer",
    "methodName": "send",
    "parameterName": "email",
    "expectedType": "string",
    "inferredType": "string|null"
  },
  "docblock": "/** Sends an email to a verified recipient. */",
  "relatedDefinition": {
    "file": "src/UserMailer.php",
    "line": 16,
    "endLine": 20,
    "symbol": "UserMailer::send",
    "kind": "method",
    "snippet": [
      "#[Route(path: '/send')] public function send(string $email): void"
    ],
    "attributes": [
      "Route({\"path\":\"/send\"})"
    ]
  }
}
```

`relatedDefinition.line` is the parser start line (including attributes when present), and `relatedDefinition.endLine` is the inclusive parser end line so agents can run commands like `sed -n '16,20p' src/UserMailer.php`. If a docblock or related declaration cannot be resolved conservatively, the corresponding enabled field is emitted as `null`. Both fields respect `redactPatterns`, and the token-budget reducer removes them first.

---

## 📋 Output modes

| Mode | Alias | Best for |
|---|---|---|
| `agentToon` | `toon` | Default — token-efficient agent repair loops |
| `agentJson` | `json` | Structured tool output, JSON-consuming agents |
| `agentNdjson` | `ndjson` | Streaming / line-delimited pipelines |
| `agentMarkdown` | `markdown` | Chat-based flows, paste into Copilot/Claude/ChatGPT |
| `agentCompact` | `compact` | Ultra-compact text for tight token budgets |

Switch the mode per workflow:

```neon
parameters:
    agentFormat:
        outputMode: markdown
```

```bash
vendor/bin/phpstan analyse --error-format=agent > phpstan-agent.md
```

Then hand the markdown report to your agent:

```text
Read the phpstan-agent-format report.
Treat each cluster as one underlying problem.
Fix root causes instead of patching duplicates.
Keep changes minimal and preserve behavior.
Rerun PHPStan after each fix.
```

Texts from outside, such as messages, rule identifiers, file names and notices, cannot add lines to a report. JSON, NDJSON and TOON encode line breaks. (TOON leaves U+0085, U+2028 and U+2029 as they are; they do not end a TOON line.) Markdown puts a space in place of line breaks and control characters. Compact does the same in values without quotes, and writes quoted values with the escapes of a JSON string (`\"`, `\\`, `\n`).

---

## 📐 Envelope shape (TOON)

```text
tool: phpstan-agent-format
phpstanVersion: 2.1.50
summary:
  totalIssues: 3
  clusters: 1
  suppressedDuplicates: 2
  tokenStats:
    estimatedTokens: 420
    tokenBudget: 12000
    wasReduced: false
clusters[1]{clusterId,kind,ruleIdentifier,rootCauseSummary,repairStrategySummary,confidence,affectedFiles,representativeIssues,suppressedDuplicateCount}:
  6fdafecf6214,nullable-propagation,argument.type,Nullable value reaches a non-null expectation.,Constrain nullability earlier or widen the target type to accept null.,0.7,[3]: src/UserMailer.php:42 src/UserMailer.php:84 src/UserRepository.php:129,[0]:,2
```

## 📐 Envelope shape (JSON)

Representative issues include structured repair hints inside `symbolContext`, including the targeted parameter/property plus expected and inferred types when PHPStan exposes them.

```json
{
  "tool": "phpstan-agent-format",
  "phpstanVersion": "2.1.50",
  "summary": {
    "totalIssues": 3,
    "clusters": 1,
    "suppressedDuplicates": 2,
    "tokenStats": {
      "estimatedTokens": 420,
      "tokenBudget": 12000,
      "wasReduced": false
    }
  },
  "clusters": [
    {
      "clusterId": "6fdafecf6214",
      "kind": "nullable-propagation",
      "ruleIdentifier": "argument.type",
      "rootCauseSummary": "Nullable value reaches a non-null expectation.",
      "repairStrategySummary": "Constrain nullability earlier or widen the target type to accept null.",
      "confidence": 0.7,
      "affectedFiles": ["src/UserMailer.php:42", "src/UserMailer.php:84", "src/UserRepository.php:129"],
      "representativeIssues": [
        {
          "id": "a1b2c3d4",
          "message": "Parameter #1 $email expects string, string|null given.",
          "ruleIdentifier": "argument.type",
          "location": { "file": "src/UserMailer.php", "line": 42 },
          "symbolContext": {
            "className": "UserMailer",
            "methodName": "send",
            "parameterName": "$email",
            "expectedType": "string",
            "inferredType": "string|null"
          }
        }
      ],
      "suppressedDuplicateCount": 2
    }
  ]
}
```

When a report has more than `maxClusters` clusters, `summary` also contains `suppressedClusters` (how many were cut) and `suppressedClusterIssues` (how many issues they contain). `totalIssues` is the sum of all `representativeIssues`, `suppressedDuplicates` and `suppressedClusterIssues`. The markdown and compact modes show both numbers next to the other totals.

---

## 🧩 Clustering strategy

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

---

## 💰 Token budget reduction strategy

When estimated tokens exceed `tokenBudget`, degradation is deterministic and ordered. Each step only runs while the report is still over the budget:

1. Remove the extracted context (`docblock` and `relatedDefinition` become `null`)
2. Remove secondary locations
3. Shrink snippets to the reported line
4. Keep one representative issue per cluster; the others are added to `suppressedDuplicates`
5. Remove the message text of notices
6. Remove notices, starting with the last one; they are counted in `suppressedNotices`

Clusters, their root cause and repair strategy summaries, affected files, and the message, types and context trace of the remaining issues are never removed. So a report can still be over the budget after the last step: `wasReduced` is `true` and `estimatedTokens` is higher than `tokenBudget`. Lower `maxClusters` in that case. The estimate counts the clusters and notices as compact JSON, with four bytes per token, whatever the output mode is.

---

## 🔒 Security and privacy

Texts are redacted using configurable regex patterns before serialization.

```neon
parameters:
    agentFormat:
        redactPatterns:
            - '(?i)password\s*=\s*.+'
            - '(?i)api[_-]?key\s*=\s*.+'
```

What is redacted:

- issue messages, PHPStan tips and context trace summaries
- expected and inferred types, type origins, and the names in `symbolContext` and in the context trace; they are read from the redacted message, or from metadata that is redacted too
- snippets, docblocks, and the symbol, snippet and attributes of related definitions
- title, message, subject and refs of notices

What is not redacted: file paths, line numbers, rule identifiers and ids. The id of an issue is a hash of its redacted message and its location. A notice whose id matches is left out.

Each text is matched on its own: messages as a whole, snippets line by line, attribute arguments in their JSON form. So write patterns that recognize a secret without the text around it.

Write patterns without delimiters, and flags as `(?i)`. A pattern that is also a complete PHP regex with delimiters, such as `/api_key=\S+/i` or `#token=\S+#`, is applied in both readings, because hiding too much is better than hiding nothing. If you mean the first character literally, escape it: `\#[0-9]+#` hides `#123#`, but not `123`.

Check that a pattern hides what you expect. Without flags, a pattern in `( )`, `[ ]`, `< >`, quotes or dots counts as one without delimiters. So does a pattern that only looks like a PHP regex, such as `/a/b=\S+/i` with its unescaped slash or `/key=\S+/gi` with a flag that PHP does not know. It then hides only the text as it is written.

Redaction fails closed. An invalid pattern is a configuration error and no report is written, also on green runs. If a pattern fails on one text, for example because of PCRE's backtrack limit, or cuts a UTF-8 character, as `key=.{3}` can, the whole text is replaced by `[REDACTED: redactPatterns failed on this text]`.

---

## 📁 Example outputs

See `/examples/`:

- `agent-toon-example.toon`
- `agent-json-example.json`
- `agent-ndjson-example.ndjson`
- `agent-markdown-example.md`
- `agent-compact-example.txt`

---

## 🔄 Reformat existing JSON exports

If you already produce `phpstan --error-format=json`, reformat that payload without rebuilding your pipeline:

```php
$result = AgentErrorFormatter::formatPhpstanJsonExport($jsonString, $config);
```

The repository CI dogfoods both modes: PHPStan runs once with the default formatter, once with `--error-format=agent`, and again against committed fixture configs that exercise the agent envelope on real output.
