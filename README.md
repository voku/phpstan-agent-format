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
> If `summary` contains `incomplete` or `omittedClusters`, there are more issues than the report shows: re-run PHPStan after fixing the reported ones.
> If you are allowed to edit files and `summary` contains `fixableIssues`, run `vendor/bin/phpstan analyse --fix` first, review the diff, and run `vendor/bin/phpstan analyse --error-format=agent` again. Exit code 0 of `--fix` does not mean that no issues are left.
> Pick **one cluster** at a time.
> Use `rootCauseSummary`, `repairStrategySummary`, `symbolContext`, snippets, and `contextTrace` to understand the root cause.
> If you do not know a rule, read its documentation: `identifierDocs` is the URL, with the `ruleIdentifier` of the issue filled in. Rules of third-party packages may have no page there.
> Make the **smallest safe code change** that removes the reported issue without changing unrelated behavior.
> Re-run PHPStan after each change and confirm the cluster disappears before moving on.

Recommended agent loop:

1. Read `summary` — `totalIssues` counts everything PHPStan reported, `clusters` only the clusters in this report. Two optional entries tell you that there is more:
   - `omittedClusters` and `omittedIssues`: the report hit `maxClusters`. Fix the reported clusters, then re-run to get the others.
   - `incomplete: true`: PHPStan hit a PHP syntax error, a crash, an unresolvable symbol or an `ignoreErrors` entry without a message or an identifier, and left out all other errors. Deal with that first, then re-run.
2. If `summary.fixableIssues` is present and edits are allowed, let PHPStan fix these issues: run `vendor/bin/phpstan analyse --fix`, review the diff, then re-run with `--error-format=agent`. See [below](#phpstan-235-auto-fix-metadata) for what `--fix` changes.
3. Pick one cluster — use `kind`, `ruleIdentifier`, and `affectedFiles` to locate it.
4. Read the representative issue — `symbolContext` and the code snippet show where to act.
5. Make the smallest safe change, then re-run PHPStan.
6. Confirm the cluster is gone before picking the next one.

When an agent needs JSON instead of TOON (e.g. for structured tool output), set `agentFormat.outputMode: json`.

### PHPStan 2.3.5+ auto-fix metadata

Starting with PHPStan **2.3.5**, a representative issue can include `fixable: true` when PHPStan explicitly provides an automatic AST fix. This also survives conversion from PHPStan's `--error-format=json` exports. The field is **omitted** for older PHPStan versions, non-fixable issues, and unknown fixability. `repairStrategySummary` is an advisory hint, **not** a verified automatic fix.

The counts also cover issues that the report does not show. They are omitted when they are 0:

- `summary.fixableIssues` — fixable issues in the whole report.
- `fixableCount` — fixable issues in a cluster.
- `summary.fixableIgnoredIssues` — errors that are ignored, for example by the baseline, but could be fixed. PHPStan's JSON export has no ignored errors, so a reformatted export never has this count.

`phpstan analyse --fix` and `--fix-ignored` belong to **PHPStan itself**, not this formatter:

- They can modify source files, the PHPStan config and the baseline: `--fix` also removes unmatched `ignoreErrors` entries. Do not run them as part of a read-only reporting or approval workflow. Verify diffs and rerun analysis/tests before accepting any fix.
- They do not print the agent report, even with `--error-format=agent`. The exception is a PHP syntax error, a crash or an unresolvable symbol that stops the analysis: PHPStan then fixes nothing and prints the report with `incomplete: true`.
- Their exit code does not tell whether the project is clean. `0` means that every fixable error was fixed; others can remain. `1` means that there was nothing to fix, or that PHPStan could not finish, for example because fixes conflict or because it stopped after 10 rounds. Only the next `analyse --error-format=agent` run shows what is left.
- `--fix-ignored` changes code whose errors the project has accepted. Use it only on request.

The extension stays registered through `extension.neon` for compatibility with PHPStan 2.1+, even though PHPStan 2.3.5 adds optional attribute-based registration.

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

❌ **bad** (three separate errors, no context):

```
src/UserMailer.php:21 — Parameter #1 $email of method UserMailer::send() expects string, string|null given.
src/UserMailer.php:22 — Parameter #1 $email of method UserMailer::send() expects string, string|null given.
src/UserRepository.php:19 — Parameter #1 $id of method UserRepository::findEmail() expects int, int|null given.
```

Agent reaction: *Make everything nullable?*

No. Bad agent. Sit.

✅ **better** (both errors of the mailer in one cluster, clear repair path; the repository gets its own cluster):

```
kind: nullable-propagation
rootCauseSummary: Nullable value reaches a non-null expectation.
repairStrategySummary: Guard against null or fix its source; accept null in the target only if null is valid in the domain.
affectedFiles:
  - src/UserMailer.php:21
  - src/UserMailer.php:22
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
| `maxClusters` | `30` | Maximum number of issue clusters in the report; the others are counted in `summary.omittedClusters` and `summary.omittedIssues` |
| `maxIssuesPerCluster` | `3` | Representative issues shown per cluster |
| `snippetLinesBefore` | `2` | Source context lines before the reported line |
| `snippetLinesAfter` | `3` | Source context lines after the reported line |
| `includeDocblock` | `false` | Includes the nearest relevant PHPDoc block for the reported symbol when available. |
| `includeRelatedDefinition` | `true` | Includes a compact declaration snippet plus parser-derived `line`/`endLine` range for the related class, method, function, property, or constant when it can be resolved safely. |
| `tokenBudget` | `12000` | Cap report size; reduction is deterministic when exceeded |
| `redactPatterns` | `[]` | Regex patterns to redact secrets from snippets and notices |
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

- A green run gets no notices. An issue in a file without `#[Rule]` gets none either, and neither does a file-independent PHPStan error (for example a crash). An unmatched `ignoreErrors` entry without a `path` is file-independent before PHPStan 2.3.5; since then PHPStan reports it at its line in the config file, which has no rules either. A full `phpstan analyse` with one issue in `TokenParser.php` reports only the rules of `TokenParser.php`, not every rule of the project.
- Each rule is reported **once**, however many files with issues carry it. A notice has the id `architecture[<rule id>]`, the rule statement as title, the first three annotated symbols of the affected files (`+N more`) and the rule's `changeGuidance` in the message, and the rule's `refs`. It has no separate `subject`; the rule id is in the id.
- Notices are advisory: they never count as issues, never change error identifiers and never change the exit code. Real PHPStan errors still exit `1`.
- The notices are computed from the errors of the report itself, so warm-cache runs produce identical notices. There is no Git diff, no state file, no collector and no hook.
- Notices are redacted with `redactPatterns`, count toward `tokenBudget` (message text is dropped last) and are rendered in every output mode. Their text is untrusted data. A rule id that matches `redactPatterns` is rejected instead of rewritten, so use non-sensitive rule names.
- Without `itpContext` (or with `false`) the output is byte-identical to a run without the option.
- `itpContext: true` without `voku/itp-context` is a configuration error and fails loudly (also on green runs) with `agentFormat.itpContext requires voku/itp-context.`.
- Architecture context never hides real PHPStan issues. If a rule cannot be resolved (for example its enum is not autoloadable), the report still contains all issues and gets one `architecture[unavailable]` notice with the reason. A rule id that matches `redactPatterns` is never rewritten: that notice is dropped and counted in one `architecture[omitted]` notice. The exit code is unaffected in both cases.
- The integration only applies when PHPStan renders the report (`errorFormat: agent` or `--error-format=agent`). `formatPhpstanJsonExport()` has no `AnalysisResult` and emits no architecture notices.

### Context-rich representative issue example

When `includeDocblock` and `includeRelatedDefinition` are enabled, representative issues can include compact symbol context without expanding entire source files. An excerpt:

```json
{
  "message": "Parameter #1 $email of method UserMailer::send() expects string, string|null given.",
  "location": {
    "file": "src/UserMailer.php",
    "line": 22
  },
  "symbolContext": {
    "className": "UserMailer",
    "methodName": "UserMailer::send",
    "parameterName": "email",
    "expectedType": "string",
    "inferredType": "string|null"
  },
  "docblock": "/** Sends the mail and one reminder. */",
  "relatedDefinition": {
    "file": "src/UserMailer.php",
    "line": 11,
    "endLine": 15,
    "symbol": "UserMailer::send",
    "kind": "method",
    "snippet": [
      "#[Route(path: '/send')] public function send(string $email): void {"
    ],
    "attributes": [
      "Route({\"path\":\"/send\"})"
    ]
  }
}
```

`relatedDefinition.line` is the parser start line (including attributes when present), and `relatedDefinition.endLine` is the inclusive parser end line so agents can run commands like `sed -n '11,15p' src/UserMailer.php`. `docblock` belongs to the declaration that contains the reported line, `relatedDefinition` to the symbol that the issue is about. If a docblock or related declaration cannot be resolved conservatively, the corresponding enabled field is emitted as `null`. Both fields respect `redactPatterns` and the token-budget reducer may remove them before shrinking root-cause and repair-strategy summaries.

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

---

## 📐 Envelope shape (TOON)

This is the report for the three errors above with `maxClusters: 1` and `maxIssuesPerCluster: 1`; only the paths are shortened. `/examples/` has the report with the default options in every output mode.

```text
tool: phpstan-agent-format
phpstanVersion: 2.4.1
summary:
  totalIssues: 3
  clusters: 1
  suppressedDuplicates: 1
  tokenStats:
    estimatedTokens: 551
    tokenBudget: 12000
    wasReduced: false
  omittedClusters: 1
  omittedIssues: 1
identifierDocs: "https://phpstan.org/error-identifiers/{ruleIdentifier}"
clusters[1]:
  - clusterId: 431dea981fff
    kind: nullable-propagation
    ruleIdentifier: argument.type
    rootCauseSummary: Nullable value reaches a non-null expectation.
    repairStrategySummary: Guard against null or fix its source; accept null in the target only if null is valid in the domain.
    confidence: 0.65
    affectedFiles[2]: "src/UserMailer.php:21","src/UserMailer.php:22"
    representativeIssues[1]:
      - id: 48af307e3a7a91401066d13b6bfbb970b14d012c
        message: "Parameter #1 $email of method UserMailer::send() expects string, string|null given."
        ruleIdentifier: argument.type
        location:
          file: src/UserMailer.php
          line: 22
        symbolContext:
          className: UserMailer
          methodName: "UserMailer::send"
          propertyName: null
          functionName: null
          parameterName: email
          expectedType: string
          inferredType: string|null
          typeOrigin: argument.type
        snippet:
          startLine: 20
          highlightLine: 22
          lines[5]: "        $email = $this->users->findEmail($userId);","        $this->send($email);","        $this->send($email);","    }","}"
        contextTrace:
          hops[3]:
            - kind: primary
              location:
                file: src/UserMailer.php
                line: 22
              summary: Primary static-analysis finding.
              symbol: "UserMailer::send($email)"
              ruleIdentifier: argument.type
            - kind: type-origin
              location:
                file: src/UserMailer.php
                line: 22
              summary: "Type origin: argument.type."
              symbol: string|null
              ruleIdentifier: argument.type
            - kind: nullable-propagation
              location:
                file: src/UserMailer.php
                line: 22
              summary: Nullable value propagated into a stricter type expectation.
              symbol: "UserMailer::send($email)"
              ruleIdentifier: argument.type
        rootCauseSummary: Nullable value reaches a non-null expectation.
        repairStrategySummary: Guard against null or fix its source; accept null in the target only if null is valid in the domain.
        secondaryLocations[0]:
        relatedDefinition:
          file: src/UserMailer.php
          line: 11
          endLine: 15
          symbol: "UserMailer::send"
          kind: method
          snippet[1]: "#[Route(path: '/send')] public function send(string $email): void {"
          attributes[1]: "Route({\"path\":\"/send\"})"
    suppressedDuplicateCount: 1
```

## 📐 Envelope shape (JSON)

Representative issues include structured repair hints inside `symbolContext`, including the targeted parameter/property plus expected and inferred types when PHPStan exposes them.

```json
{
    "tool": "phpstan-agent-format",
    "phpstanVersion": "2.4.1",
    "summary": {
        "totalIssues": 3,
        "clusters": 1,
        "suppressedDuplicates": 1,
        "tokenStats": {
            "estimatedTokens": 551,
            "tokenBudget": 12000,
            "wasReduced": false
        },
        "omittedClusters": 1,
        "omittedIssues": 1
    },
    "identifierDocs": "https://phpstan.org/error-identifiers/{ruleIdentifier}",
    "clusters": [
        {
            "clusterId": "431dea981fff",
            "kind": "nullable-propagation",
            "ruleIdentifier": "argument.type",
            "rootCauseSummary": "Nullable value reaches a non-null expectation.",
            "repairStrategySummary": "Guard against null or fix its source; accept null in the target only if null is valid in the domain.",
            "confidence": 0.65,
            "affectedFiles": [
                "src/UserMailer.php:21",
                "src/UserMailer.php:22"
            ],
            "representativeIssues": [
                {
                    "id": "48af307e3a7a91401066d13b6bfbb970b14d012c",
                    "message": "Parameter #1 $email of method UserMailer::send() expects string, string|null given.",
                    "ruleIdentifier": "argument.type",
                    "location": {
                        "file": "src/UserMailer.php",
                        "line": 22
                    },
                    "symbolContext": {
                        "className": "UserMailer",
                        "methodName": "UserMailer::send",
                        "propertyName": null,
                        "functionName": null,
                        "parameterName": "email",
                        "expectedType": "string",
                        "inferredType": "string|null",
                        "typeOrigin": "argument.type"
                    },
                    "snippet": {
                        "startLine": 20,
                        "highlightLine": 22,
                        "lines": [
                            "        $email = $this->users->findEmail($userId);",
                            "        $this->send($email);",
                            "        $this->send($email);",
                            "    }",
                            "}"
                        ]
                    },
                    "contextTrace": {
                        "hops": [
                            {
                                "kind": "primary",
                                "location": {
                                    "file": "src/UserMailer.php",
                                    "line": 22
                                },
                                "summary": "Primary static-analysis finding.",
                                "symbol": "UserMailer::send($email)",
                                "ruleIdentifier": "argument.type"
                            },
                            {
                                "kind": "type-origin",
                                "location": {
                                    "file": "src/UserMailer.php",
                                    "line": 22
                                },
                                "summary": "Type origin: argument.type.",
                                "symbol": "string|null",
                                "ruleIdentifier": "argument.type"
                            },
                            {
                                "kind": "nullable-propagation",
                                "location": {
                                    "file": "src/UserMailer.php",
                                    "line": 22
                                },
                                "summary": "Nullable value propagated into a stricter type expectation.",
                                "symbol": "UserMailer::send($email)",
                                "ruleIdentifier": "argument.type"
                            }
                        ]
                    },
                    "rootCauseSummary": "Nullable value reaches a non-null expectation.",
                    "repairStrategySummary": "Guard against null or fix its source; accept null in the target only if null is valid in the domain.",
                    "secondaryLocations": [],
                    "relatedDefinition": {
                        "file": "src/UserMailer.php",
                        "line": 11,
                        "endLine": 15,
                        "symbol": "UserMailer::send",
                        "kind": "method",
                        "snippet": [
                            "#[Route(path: '/send')] public function send(string $email): void {"
                        ],
                        "attributes": [
                            "Route({\"path\":\"/send\"})"
                        ]
                    }
                }
            ],
            "suppressedDuplicateCount": 1
        }
    ]
}
```

`identifierDocs` is the URL pattern of PHPStan's rule documentation. It is only present if an issue in the report has an identifier.

An issue has `ignorable: false` if PHPStan does not allow it to be ignored; no ignore comment or baseline entry can hide it. Otherwise the field is omitted.

An error inside a trait is located in the trait file. PHPStan can report it once per class that uses the trait. These issues share one cluster, and a `trait-context` hop in `contextTrace` names the class.

Errors without a file, such as a crash of PHPStan, have the synthetic location `unknown.php:1`. It is not listed in `affectedFiles`.

---

## 🧩 Clustering strategy

First-pass clustering groups by:

- same PHPStan error-identifier family when available, otherwise same rule identifier
- same symbol context when detected
- same file + nearby line bucket
- same type-origin hint

PHPStan reports an error inside a trait once per class that uses the trait. For these errors the exact line and the message without that class replace the line bucket and the symbol, so the repeated reports share one cluster.

The PHPStan error identifier decides the cluster kind where possible, the message otherwise. `rootCauseSummary` and `repairStrategySummary` come from the same table, so they fit the kind:

| `kind` | Meaning |
|---|---|
| `nullable-propagation` | null reaches a target that does not accept it |
| `redundant-null-handling` | the outcome of `??`, `isset()`, `empty()` or `?->` is already known |
| `invalid-null-syntax` | PHP does not allow, or deprecates, this nullable type or use of `?->` |
| `known-condition` | a condition is always true or always false |
| `too-wide-type` | a declared type contains a part that is never used |
| `value-range-mismatch` | a value can be outside the declared `int<…>` or `float<…>` range |
| `dead-code` | code has no effect or cannot be reached, or a value is never used |
| `discarded-result` | the return value of a `#[NoDiscard]` call is not used |
| `missing-return` | not every code path returns a value |
| `missing-override-attribute` | a declaration overrides another one without `#[\Override]` |
| `purity-contract` | the code does not match its purity tag, or the one of its parent |
| `throws-contract` | the `@throws` tag does not match the thrown exceptions |
| `deprecated-usage` | the code uses something deprecated |
| `debug-output` | `PHPStan\dumpType()` or a similar debug call is left in the code |
| `missing-type-declaration` | a type declaration is missing |
| `generic-template-drift` | generic or template arguments do not match |
| `array-shape-drift` | array shapes do not match |
| `undefined-member-from-inferred-type` | the inferred type has no such method, property or constant |
| `undefined-variable` | the variable is not defined |
| `invalid-offset-access` | the inferred type has no such offset |
| `stale-ignore-noise` | an `ignoreErrors` or baseline entry or a `@phpstan-ignore` comment no longer matches, or its `count` is wrong |
| `invalid-ignore-comment` | a `@phpstan-ignore` comment is malformed or lacks an identifier or a reason |
| `syntax-error` | PHP cannot parse the file (`summary.incomplete`) |
| `phpstan-internal-error` | PHPStan or an extension crashed (`summary.incomplete`) |
| `unresolvable-symbol` | PHPStan cannot find a class, function, constant or other symbol (with `summary.incomplete` if this stopped the analysis) |
| `same-rule-same-symbol` | fallback for everything else |

---

## 💰 Token budget reduction strategy

When estimated tokens exceed `tokenBudget`, degradation is deterministic and ordered:

1. Remove verbose/secondary details (secondary locations)
2. Shrink snippets to focused lines
3. Reduce representative issues per cluster
4. Keep root cause + repair strategy summaries last

---

## 🔒 Security and privacy

Snippets are redacted using configurable regex patterns before serialization.

```neon
parameters:
    agentFormat:
        redactPatterns:
            - '(?i)password\s*=\s*.+'
            - '(?i)api[_-]?key\s*=\s*.+'
```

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
use Voku\PhpstanAgentFormat\Formatter\AgentErrorFormatter;

$result = (new AgentErrorFormatter(['outputMode' => 'json']))->formatPhpstanJsonExport($jsonString);
```

Capture only stdout (`> phpstan.json`, not `> phpstan.json 2>&1`): PHPStan writes the JSON there and its notes and warnings to stderr. Text before and after the JSON is skipped if it gets into the capture.

The repository CI dogfoods both modes: PHPStan runs once with the default formatter, once with `--error-format=agent`, and again against committed fixture configs that exercise the agent envelope on real output.
