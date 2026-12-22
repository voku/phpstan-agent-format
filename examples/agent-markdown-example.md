# PHPStan Agent Repair Envelope

- Total issues: 3
- Clusters: 2
- Suppressed duplicates: 0
- Rule documentation: `https://phpstan.org/error-identifiers/{ruleIdentifier}`

## [nullable-propagation] 431dea981fff
- Rule: `argument.type`
- Root cause: Nullable value reaches a non-null expectation.
- Repair strategy: Guard against null or fix its source; accept null in the target only if null is valid in the domain.
- Suppressed duplicates: 0
  - `src/UserMailer.php:22` Parameter #1 $email of method UserMailer::send() expects string, string|null given.
  - `src/UserMailer.php:21` Parameter #1 $email of method UserMailer::send() expects string, string|null given.

## [nullable-propagation] a0e52c3096cc
- Rule: `argument.type`
- Root cause: Nullable value reaches a non-null expectation.
- Repair strategy: Guard against null or fix its source; accept null in the target only if null is valid in the domain.
- Suppressed duplicates: 0
  - `src/UserRepository.php:19` Parameter #1 $id of method UserRepository::findEmail() expects int, int|null given.
