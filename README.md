# voku/phpstan-agent-format

> 🚮 Stop feeding AI agents console garbage. Give them structured repair envelopes instead.

`voku/phpstan-agent-format` adds a custom PHPStan formatter named `agent` that emits compact, deterministic repair envelopes for coding agents.
The default output uses [TOON](https://github.com/helgesverre/toon), a text format that prints lists as tables instead of repeating every key. See [what it costs](#what-it-costs) compared to PHPStan's own formats.

What an agent gets on top of the plain error list:

- errors **grouped by cause**, also across files, with follow-up errors next to the error that triggers them
- the **declaration of the called method**, also when it lives in another file, and in short reports the **code** around each finding
- **one repair hint per kind of problem**, derived from the rule identifier and the types, and no hint when the cause is not clear
- a **complete list by file** with every message once, as soon as the code would make the report too long to read at once
- a report that **stays within a token budget** and says exactly what it left out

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
> Run `vendor/bin/phpstan analyse --error-format=agent` and read the whole output. Do not cut it, for example with `tail`.
> Work through `clusters` from the top: the first ones block or cause the most other errors.
> For one cluster at a time, read `repairGuide` for its `kind`, then the messages, `snippet` and `definition`.
> Fix the cause, not each line: `affectedFiles` and `additionalIssues` list everything the same fix should cover.
> Make the **smallest safe code change**. Do not add ignores, casts or `@var` to silence an error.
> Re-run PHPStan and confirm that the cluster disappears before moving on.
> If the report has `files` instead of `clusters`, it lists the issues by file: work through it file by file and re-run for the whole project after several files. `declarations` has the methods, functions and classes that the messages are about. A run for a single file shows nothing more.
> If the report has a `nextStep`, it is incomplete: fix what is shown and what is clear from `omittedFiles`, then re-run for the whole project. Do not run PHPStan once per file only to read the rest.
> The code is clean only if there is a report with `totalIssues: 0` and the exit code is `0`. No report is never a success: PHPStan stopped before it could write one, for example because of an invalid config, a missing path, the memory limit or a timeout. Read the exit code and stderr, solve that and re-run.
> If `summary` has `fixableIssues` and you are allowed to edit files, repeat the PHPStan command of this report with `--fix`, same config and same paths. Then review the diff and run the report again.

Recommended agent loop:

1. Read `summary`: `totalIssues`, and `omittedIssues` if the report could not show all of them.
2. Take the first cluster. `scope` names the function to edit, `ruleIdentifier` the PHPStan rule.
3. Read its issues. `location` is `path:line` relative to the working directory, `definition` is the declaration that the code has to match.
4. Make the smallest safe change, then re-run PHPStan.
5. Confirm that the `clusterId` is gone. Ids do not depend on line numbers, so they survive unrelated edits.

To give agents this report without having to remember the option, make it the default in the config they use:

```neon
parameters:
    errorFormat: agent
```

When an agent needs JSON instead of TOON (e.g. for structured tool output), set `agentFormat.outputMode: json`.

### PHPStan 2.3 auto-fix metadata

Starting with PHPStan **2.3.5**, a representative issue can include `fixable: true` when PHPStan explicitly provides an automatic AST fix. This also survives conversion from PHPStan's `--error-format=json` exports. The field is **omitted** for older PHPStan versions, non-fixable issues, and unknown fixability. `repairStrategySummary` is an advisory hint, **not** a verified automatic fix.

The summary counts them: `fixableIssues` are all fixable issues of the run, shown or not. `fixableIgnoredIssues` are errors that are ignored, for example by the baseline, but could be fixed. PHPStan's JSON export does not contain ignored errors, so a reformatted export never has the second count.

`phpstan analyse --fix` and `--fix-ignored` belong to **PHPStan itself**, not this formatter:

- They can modify source files, the PHPStan config and the baseline. Do not run them as part of a read-only reporting or approval workflow. Verify diffs and rerun analysis/tests before accepting any fix.
- Their exit code does not tell whether the project is clean: `0` means that every fixable error was fixed, others can remain. Only the next `analyse --error-format=agent` run shows what is left.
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

❌ **bad** (four errors in four places, no hint that they are two problems):

```
src/InvoiceService.php:17   Parameter #1 $recipient of method Mailer::send() expects non-empty-string, non-empty-string|null given.
src/Order.php:13            Call to an undefined method Customer::shippingAddress().
src/Order.php:13            Method Order::ship() should return string but returns mixed.
src/ReminderService.php:15  Parameter #1 $recipient of method Mailer::send() expects non-empty-string, non-empty-string|null given.
```

Agent reaction: *Make everything nullable? Cast the mixed to string?*

No. Bad agent. Sit.

✅ **better** (two clusters, the called method, the follow-up error next to its cause; shortened from [a real report](examples/agent-compact-example.txt)):

```
repairGuide:
  nullable-propagation: Handle null where the value is produced, or guard before use. Accept null in the target type only if null is valid there.

- kind: nullable-propagation
  affectedFiles: src/InvoiceService.php:17, src/ReminderService.php:15
  message: Parameter #1 $recipient of method Mailer::send() expects non-empty-string, non-empty-string|null given.
  definition: src/Mailer.php:12-15 public function send(string $recipient, string $body): void

- kind: undefined-member-from-inferred-type
  scope: Order::ship (lines 11-14)
  message: Call to an undefined method Customer::shippingAddress().
  definition: src/Customer.php:7-20 final class Customer
  message: Method Order::ship() should return string but returns mixed.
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
| `maxClusters` | `30` | Maximum number of issue clusters in the report. With more clusters, or if the report has more than 60 lines, TOON, markdown and compact text [list every issue by file](#longer-reports-a-list-by-file) instead; JSON and NDJSON omit the rest and count it |
| `maxIssuesPerCluster` | `3` | Issues with full context per cluster. Up to 20 further messages are listed without context. With even more, JSON and NDJSON have only their line numbers, and the other formats list every issue by file |
| `snippetLinesBefore` | `2` | Source context lines before the reported line |
| `snippetLinesAfter` | `3` | Source context lines after the reported line |
| `includeDocblock` | `false` | Includes the nearest relevant PHPDoc block for the reported symbol when available. |
| `includeRelatedDefinition` | `true` | Includes the declaration (file, line range, signature) of the class, method, function, property, or constant that the message is about, also from other files, when it can be resolved safely. |
| `tokenBudget` | `12000` | Limit for the size of the report in estimated tokens; reduction is deterministic when exceeded |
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
- Notices are redacted with `redactPatterns`, count toward `tokenBudget` (they are shortened and dropped before whole clusters are) and are rendered in every output mode. Their text is untrusted data. A rule id that matches `redactPatterns` is rejected instead of rewritten, so use non-sensitive rule names.
- Without `itpContext` (or with `false`) the output is byte-identical to a run without the option.
- `itpContext: true` without `voku/itp-context` is a configuration error and fails loudly (also on green runs) with `agentFormat.itpContext requires voku/itp-context.`.
- Architecture context never hides real PHPStan issues. If a rule cannot be resolved (for example its enum is not autoloadable), the report still contains all issues and gets one `architecture[unavailable]` notice with the reason. A rule id that matches `redactPatterns` is never rewritten: that notice is dropped and counted in one `architecture[omitted]` notice. The exit code is unaffected in both cases.
- The integration only applies when PHPStan renders the report (`errorFormat: agent` or `--error-format=agent`). `formatPhpstanJsonExport()` has no `AnalysisResult` and emits no architecture notices.

### Context-rich representative issue example (JSON)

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
    "relation": "target",
    "snippet": [
      "#[Route(path: '/send')] public function send(string $email): void"
    ],
    "attributes": [
      "Route({\"path\":\"/send\"})"
    ]
  }
}
```

`relatedDefinition.line` is the parser start line (including attributes when present), and `relatedDefinition.endLine` is the inclusive parser end line so agents can run commands like `sed -n '16,20p' src/UserMailer.php`. `relatedDefinition.relation` is `target` for the symbol the message is about and `enclosing` for the declaration around the reported line. If a docblock or related declaration cannot be resolved conservatively, the corresponding enabled field is emitted as `null`. Both fields respect `redactPatterns` and the token-budget reducer may remove them before shrinking root-cause and repair-strategy summaries.

---

## 📋 Output modes

| Mode | Alias | Best for |
|---|---|---|
| `agentToon` | `toon` | Default — agents that fix the code |
| `agentMarkdown` | `markdown` | Chat-based flows, paste into Copilot/Claude/ChatGPT |
| `agentCompact` | `compact` | Groups by cause without the code: agents that open the files anyway |
| `agentJson` | `json` | Programs, structured tool output |
| `agentNdjson` | `ndjson` | Streaming / line-delimited pipelines |

There are two kinds of output:

- **TOON, markdown and compact are for a model to read.** Paths are relative to the working directory, empty fields are left out, and a hint, path, tip or code line is printed once.
- **JSON and NDJSON are the contract for programs.** They keep absolute paths and all fields.

### What it costs

Tokens (`o200k_base`) for four Composer packages at level `max`, and for the small fixture project behind `/examples/`:

| Analysed code | Errors | `raw` | `table` | `agent` (toon) | `agent` (compact) | Form |
|---|---:|---:|---:|---:|---:|---|
| `tests/Fixture/Shop` | 17 | 757 | 936 | 1,066 | 1,111 | list by file (toon), clusters (compact) |
| `helgesverre/toon` | 17 | 1,144 | 1,398 | 1,292 | 1,672 | list by file (toon), clusters (compact) |
| `voku/simple-cache` | 86 | 4,118 | 4,518 | 2,814 | 2,288 | list by file |
| `voku/simple-php-code-parser` | 121 | 7,912 | 7,043 | 4,534 | 3,971 | list by file |
| `webmozart/assert` | 408 | 24,731 | 21,717 | 11,177 | 10,747 | list by file, 29 errors (toon) or 6 (compact) over the budget |

So for a few errors this is **not** the smallest output: the hints and the declarations cost more than the list saves. With more errors it is smaller than `raw`, because it has every path and every repeated message only once.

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
If it is empty, PHPStan stopped before it could write it. That is not a success: run PHPStan again and read its exit code and stderr.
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
phpstanVersion: 2.3.7
summary:
  totalIssues: 2
  clusters: 1
  suppressedDuplicates: 1
  tokenStats:
    estimatedTokens: 420
    tokenBudget: 12000
    wasReduced: false
repairGuide[1]{kind,rootCauseSummary,repairStrategySummary}:
  nullable-propagation,Nullable value reaches a non-null expectation.,"Handle null where the value is produced, or guard before use. Accept null in the target type only if null is valid there."
clusters[1]:
  - clusterId: 5d3f0b8543fb
    kind: nullable-propagation
    ruleIdentifier: argument.type
    issueCount: 2
    affectedFiles[2]: "src/InvoiceService.php:17","src/ReminderService.php:15"
    representativeIssues[1]:
      - location: "src/InvoiceService.php:17"
        message: "Parameter #1 $recipient of method Mailer::send() expects non-empty-string, non-empty-string|null given."
        definition: "src/Mailer.php:12-15 public function send(string $recipient, string $body): void"
        snippet:
          startLine: 15
          lines[4]: "    $customer = $this->customers->find($customerId);","","    $this->mailer->send($customer->email(), 'Your invoice is ready.');","}"
    suppressedDuplicateCount: 1
```

The sample uses short class names to stay readable. Optional fields appear only when they carry information:

| Field | Meaning |
|---|---|
| `scope` | The one function or class that contains all issues of the cluster |
| `affectedFiles` | All locations (`path:line,line`), if the cluster has more issues than it prints |
| `additionalIssues`, `additionalIssuesOmitted` | Further messages without context, and how many more there are |
| `suppressedDuplicateCount` | Issues that only repeat a printed message |
| `line`, `rule`, `tip`, `fixable` | Per issue: the line in the same file as the issue above, a rule that differs from the cluster, the PHPStan tip, the auto-fix evidence |
| `summary.omittedIssues`, `omittedFiles`, `nextStep` | The report is incomplete: how many issues are missing, where they are and what to do. `omittedFiles` has up to 20 files with their rules and lines, for example `src/Mailer.php,5,"argument.type:12,40 return.type(3):7,9"`. A number in parentheses is the number of issues of the rule, if not each of them has a line of its own in the list. JSON and NDJSON have only the number of issues per file |
| `summary.incomplete` | PHPStan stopped early, for example because of a syntax error or a crash, and hides all other errors. `nextStep` is set, too |
| `summary.fixableIssues`, `summary.fixableIgnoredIssues` | How many issues PHPStan can fix itself, see [auto-fix metadata](#phpstan-23-auto-fix-metadata) |
| `identifierDocs` | Where PHPStan documents a rule identifier, if a cluster has no repair hint. Rules of other packages may have no page there |

Every issue is part of exactly one cluster, and every cluster is either shown or counted in `omittedClusters`, so the numbers always add up to `totalIssues`.

### Longer reports: a list by file

Clusters with code are useful as long as the report is short. Agents often read only the end of the output, for example with `tail -80`, and run PHPStan again if the start is missing. So TOON, markdown and compact text switch to a list of all issues if the report has more than 60 lines, if there are more than `maxClusters`, or if `tokenBudget` is too small for every message:

```text
summary:
  totalIssues: 17
  files: 6
note: "Every issue is listed, sorted by file. Runs for single files show nothing more. Fix what the list shows, then re-run for the whole project."
repairGuide[4]{kind,rules,rootCauseSummary,repairStrategySummary}:
  nullable-propagation,argument.type method.nonObject,Nullable value reaches a non-null expectation.,"Handle null where the value is produced, or guard before use. …"
files:
  "src/Order.php"[6]{lines,rule,message}:
    13,method.notFound,"Call to an undefined method Customer::shippingAddress()."
    13,return.type,"Method Order::ship() should return string but returns mixed."
  "src/InvoiceService.php"[2]{lines,rule,message}:
    17,argument.type,"Parameter #1 $recipient of method Mailer::send() expects non-empty-string, non-empty-string|null given."
declarations[3]{location,code}:
  "src/Customer.php:7-20",final class Customer
  "src/Mailer.php:12-15","public function send(string $recipient, string $body): void"
```

The sample is shortened, see [`examples/agent-toon-example.toon`](examples/agent-toon-example.toon) for all of it.

- Every message appears once per file, with all of its lines. A message about a member of the listed class has the class name without its namespace.
- Files with blocking issues come first, then the ones with the most issues.
- `declarations` has the location and the signature of the methods, functions and classes that the messages are about, each once. It is left out if the list would have more than 60 lines with it. Architecture notices do not count for this limit.
- What exceeds `tokenBudget` is cut from the end and stays visible as rules and lines in `omittedFiles`. Then there is a `nextStep` instead of the `note`.

## 📐 Envelope shape (JSON)

Representative issues include structured repair hints inside `symbolContext`, including the targeted parameter/property plus expected and inferred types when PHPStan exposes them.

```json
{
  "tool": "phpstan-agent-format",
  "phpstanVersion": "2.3.7",
  "summary": {
    "totalIssues": 2,
    "clusters": 1,
    "suppressedDuplicates": 1,
    "tokenStats": {
      "estimatedTokens": 420,
      "tokenBudget": 12000,
      "wasReduced": false
    }
  },
  "clusters": [
    {
      "clusterId": "5d3f0b8543fb",
      "kind": "nullable-propagation",
      "ruleIdentifier": "argument.type",
      "rootCauseSummary": "Nullable value reaches a non-null expectation.",
      "repairStrategySummary": "Handle null where the value is produced, or guard before use. Accept null in the target type only if null is valid there.",
      "confidence": 0.65,
      "affectedFiles": ["/project/src/InvoiceService.php:17", "/project/src/ReminderService.php:15"],
      "representativeIssues": [
        {
          "id": "a1b2c3d4",
          "message": "Parameter #1 $recipient of method Mailer::send() expects non-empty-string, non-empty-string|null given.",
          "ruleIdentifier": "argument.type",
          "location": { "file": "/project/src/InvoiceService.php", "line": 17 },
          "symbolContext": {
            "className": "Mailer",
            "methodName": "Mailer::send",
            "parameterName": "recipient",
            "expectedType": "non-empty-string",
            "inferredType": "non-empty-string|null"
          }
        }
      ],
      "suppressedDuplicateCount": 1,
      "issueCount": 2
    }
  ]
}
```

The sample is shortened. See [`examples/agent-json-example.json`](examples/agent-json-example.json) for all fields.

---

## 🧩 Clustering strategy

Issues share a cluster when one change is likely to fix them:

- the same message about the same class or method, in any file (for example every caller that passes `null`)
- all users of one unknown class
- all `mixed` errors in one function, because one untyped source usually causes several rules to fail
- a `mixed` error on the line of an undefined method or unknown class, because it is a consequence of that error
- the same rule, function and type otherwise
- the same rule at least five times in one file

Blocking clusters come first (syntax errors, crashes, unknown classes, configuration errors), then the ones that remove the most issues.

| `kind` | Typical message |
|---|---|
| `syntax-error` | Syntax error, unexpected … |
| `phpstan-internal-error` | Internal error: … or Child process error … |
| `unknown-class` | … on an unknown class … |
| `untyped-mixed-value` | Cannot call method … on mixed. |
| `nullable-propagation` | … expects string, string\|null given. |
| `missing-type-declaration` | … has no value type specified in iterable type array. |
| `value-range-mismatch` | … expects int<1, 5>, int<0, 9> given. |
| `generic-template-drift` | … should return array<int, string> but returns array<string, int>. |
| `array-shape-drift` | … should return array{foo: int} but returns array{foo: string}. |
| `undefined-member-from-inferred-type` | Call to an undefined method … |
| `invalid-offset-access` | Offset … does not exist on … |
| `redundant-condition` | … will always evaluate to true. |
| `incompatible-override` | Return type (void) of method … should be compatible with return type (true) of method … |
| `extra-arguments` | Method … invoked with 3 parameters, 1 required. |
| `stale-ignore-noise` | No error to ignore is reported on line … |
| `ignore-count-mismatch` | Ignored error pattern … is expected to occur 1 time, but occurred 2 times. |
| `same-rule-same-symbol` | Everything else. It has no entry in `repairGuide`: the PHPStan message and the documentation of the rule (`identifierDocs`) are the only reliable guidance. |

---

## 💰 Token budget reduction strategy

When the serialized report exceeds `tokenBudget`, detail is removed from the least important cluster upwards. All formats start with the same step:

1. Shrink snippets to the reported line, drop docblocks and secondary locations

TOON, markdown and compact text go on with:

2. Shorten, then drop, architecture notices
3. Switch to the [list by file](#longer-reports-a-list-by-file)
4. Cut the list from the end and name the rules and lines of the rest in `omittedFiles`

JSON and NDJSON go on with:

2. Keep one issue with its line of code per cluster and up to five further messages
3. Shorten, then drop, architecture notices
4. Omit whole clusters from the end and count their issues per file in `omittedFiles`

At least one cluster or issue always stays, even if it exceeds the budget on its own. Tokens are estimated from the size of the output with the lowest bytes-per-token ratio measured on real reports, so the real number is usually lower than `estimatedTokens`.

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
- expected and inferred types, type origins, and the names in `symbolContext`, `scope` and the context trace; they are read from the redacted message, or from metadata that is redacted too
- snippets, docblocks, and the symbol, snippet and attributes of related definitions
- title, message, subject and refs of notices

What is not redacted: file paths, line numbers, rule identifiers and ids. The id of an issue is a hash of its redacted message and its location. A notice whose id matches is left out.

Each text is matched on its own: messages as a whole, snippets line by line, attribute arguments in their JSON form. So write patterns that recognize a secret without the text around it.

Write patterns without delimiters, and flags as `(?i)`. A pattern that is also a complete PHP regex with delimiters, such as `/api_key=\S+/i` or `#token=\S+#`, is applied in both readings, because hiding too much is better than hiding nothing. If you mean the first character literally, escape it: `\#[0-9]+#` hides `#123#`, but not `123`.

Check that a pattern hides what you expect. Without flags, a pattern in `( )`, `[ ]`, `< >`, quotes or dots counts as one without delimiters. So does a pattern that only looks like a PHP regex, such as `/a/b=\S+/i` with its unescaped slash or `/key=\S+/gi` with a flag that PHP does not know. It then hides only the text as it is written.

Redaction fails closed. An invalid pattern is a configuration error and no report is written, also on green runs. If a pattern fails on one text, for example because of PCRE's backtrack limit, or cuts a UTF-8 character, as `key=.{3}` can, the whole text is replaced by `[REDACTED: redactPatterns failed on this text]`.

---

## 📁 Example outputs

See `/examples/`, generated from the small project in `tests/Fixture/Shop` (`tests/Config/phpstan-agent-shop.neon`):

- `agent-toon-example.toon`: all 17 errors, as a list by file
- `agent-toon-clusters-example.toon`: three files with 5 errors, as clusters with code
- `agent-json-example.json`
- `agent-ndjson-example.ndjson`
- `agent-markdown-example.md`
- `agent-compact-example.txt`

---

## 🔄 Reformat existing JSON exports

If you already produce `phpstan --error-format=json`, reformat that payload without rebuilding your pipeline:

```php
$formatter = new AgentErrorFormatter(['agentFormat' => ['outputMode' => 'toon']]);
$result = $formatter->formatPhpstanJsonExport($jsonString);
```

The text has to come from one PHPStan run. Notes and warnings around the JSON are skipped, so the message of a second run that failed would be skipped, too.

If PHPStan stopped before it wrote the export, there is nothing to reformat. The method then throws a `JsonException`, or an `InvalidArgumentException` for JSON that has no errors but is not the export of a clean run either, for example `{}` or `totals` that count errors which are not listed. An exception never means that the code is clean.

The repository CI dogfoods both modes: PHPStan runs once with the default formatter, once with `--error-format=agent`, and again against committed fixture configs that exercise the agent envelope on real output.
