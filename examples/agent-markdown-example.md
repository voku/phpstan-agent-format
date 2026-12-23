# PHPStan Agent Repair Envelope

- Total issues: 17
- Files: 6
- Rule documentation: `https://phpstan.org/error-identifiers/{ruleIdentifier}`
- Every issue is listed, sorted by file. Runs for single files show nothing more. Fix what the list shows, then re-run for the whole project.

## Repair guide
- method.notFound: The inferred type does not define the accessed member. Check the member name and the receiver type. Correct the type at its source or narrow the receiver before access.
- return.type foreach.nonIterable binaryOp.invalid offsetAccess.nonOffsetAccessible: A value of type mixed has no usable type at its source. Type the source once (parameter, property, return type or PHPDoc) or validate the value where it enters the code. Do not cast or add @var at each use.
- class.notFound: PHPStan cannot find this class, so code that uses it is effectively unchecked. Fix the name or import. If the class exists, make it discoverable (dependency, autoload, scanFiles/scanDirectories). Re-run before fixing dependent errors.
- argument.type method.nonObject: Nullable value reaches a non-null expectation. Handle null where the value is produced, or guard before use. Accept null in the target type only if null is valid there.

## `tests/Fixture/Shop/Order.php`
- 13 `method.notFound` Call to an undefined method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Customer::shippingAddress().
- 13 `return.type` Method Order::ship() should return string but returns mixed.
- 18 `method.notFound` Call to an undefined method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Customer::billingAddress().
- 18 `return.type` Method Order::bill() should return string but returns mixed.
- 21 `class.notFound` Parameter $writer of method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Order::export() has invalid type Voku\PhpstanAgentFormat\Tests\Fixture\Shop\CsvWriter.
- 23 `class.notFound` Call to method write() on an unknown class Voku\PhpstanAgentFormat\Tests\Fixture\Shop\CsvWriter.

## `tests/Fixture/Shop/Cart.php`
- 17 `foreach.nonIterable` Argument of an invalid type mixed supplied for foreach, only iterables are supported.
- 18 `binaryOp.invalid` `Binary operation "*" between mixed and mixed results in an error.`
- 18 `offsetAccess.nonOffsetAccessible` Cannot access offset 'price' on mixed.
- 18 `offsetAccess.nonOffsetAccessible` Cannot access offset 'quantity' on mixed.

## `tests/Fixture/Shop/FormatsPrice.php`
- 11 `return.type` Method Cart::formatPrice() should return string but returns (float|int).
- 11 `return.type` Method Order::formatPrice() should return string but returns (float|int).

## `tests/Fixture/Shop/InvoiceService.php`
- 17 `argument.type` Parameter #1 $recipient of method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Mailer::send() expects non-empty-string, non-empty-string|null given.
- 17 `method.nonObject` Cannot call method email() on Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Customer|null.

## `tests/Fixture/Shop/Queue/Mailer.php`
- 18 `argument.type` Parameter #1 $cents of method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Cart::formatPrice() expects int, string given.
- 18 `argument.type` Parameter #1 $recipient of method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Mailer::send() expects non-empty-string, string given.

## `tests/Fixture/Shop/ReminderService.php`
- 15 `argument.type` Parameter #1 $recipient of method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Mailer::send() expects non-empty-string, non-empty-string|null given.

## Declarations
- `tests/Fixture/Shop/Customer.php:7-20` final class Customer
- `tests/Fixture/Shop/FormatsPrice.php:9-12` public function formatPrice(int $cents): string
- `tests/Fixture/Shop/Mailer.php:12-15` public function send(string $recipient, string $body): void

