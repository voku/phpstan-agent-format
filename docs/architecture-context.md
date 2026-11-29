# Architecture context from voku/itp-context

Optional. Requires [`voku/itp-context`](https://github.com/voku/itp-context) next to this package.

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
- Notices are redacted with `redactPatterns`, count toward `tokenBudget` (message text is dropped last) and are rendered in every output mode. Their text is untrusted data. A rule id that matches `redactPatterns` is rejected instead of rewritten, so use non-sensitive rule names.
- Without `itpContext` (or with `false`) the output is byte-identical to a run without the option.
- `itpContext: true` without `voku/itp-context` is a configuration error and fails loudly (also on green runs) with `agentFormat.itpContext requires voku/itp-context.`.
- Architecture context never hides real PHPStan issues. If a rule cannot be resolved (for example its enum is not autoloadable), the report still contains all issues and gets one `architecture[unavailable]` notice with the reason. A rule id that matches `redactPatterns` is never rewritten: that notice is dropped and counted in one `architecture[omitted]` notice. The exit code is unaffected in both cases.
- The integration only applies when PHPStan renders the report (`errorFormat: agent` or `--error-format=agent`). `formatPhpstanJsonExport()` has no `AnalysisResult` and emits no architecture notices.
