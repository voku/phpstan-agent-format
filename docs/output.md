# Output modes and envelope shape

## Output modes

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

## Envelope shape (TOON)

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

## Envelope shape (JSON)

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

## Context-rich representative issue example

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

`relatedDefinition.line` is the parser start line (including attributes when present), and `relatedDefinition.endLine` is the inclusive parser end line so agents can run commands like `sed -n '16,20p' src/UserMailer.php`. If a docblock or related declaration cannot be resolved conservatively, the corresponding enabled field is emitted as `null`. Both fields respect `redactPatterns` and the token-budget reducer may remove them before shrinking root-cause and repair-strategy summaries.

## Example outputs

See [`examples/`](../examples/):

- [`agent-toon-example.toon`](../examples/agent-toon-example.toon)
- [`agent-json-example.json`](../examples/agent-json-example.json)
- [`agent-ndjson-example.ndjson`](../examples/agent-ndjson-example.ndjson)
- [`agent-markdown-example.md`](../examples/agent-markdown-example.md)
- [`agent-compact-example.txt`](../examples/agent-compact-example.txt)
