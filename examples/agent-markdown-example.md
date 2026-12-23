# PHPStan Agent Repair Envelope

- Total issues: 17
- Clusters: 8
- Suppressed duplicates: 1
- Rule documentation: `https://phpstan.org/error-identifiers/{ruleIdentifier}`

## Repair guide
- unknown-class: PHPStan cannot find this class, so code that uses it is effectively unchecked. Fix the name or import. If the class exists, make it discoverable (dependency, autoload, scanFiles/scanDirectories). Re-run before fixing dependent errors.
- untyped-mixed-value: A value of type mixed has no usable type at its source. Type the source once (parameter, property, return type or PHPDoc) or validate the value where it enters the code. Do not cast or add @var at each use.
- nullable-propagation: Nullable value reaches a non-null expectation. Handle null where the value is produced, or guard before use. Accept null in the target type only if null is valid there.
- undefined-member-from-inferred-type: The inferred type does not define the accessed member. Check the member name and the receiver type. Correct the type at its source or narrow the receiver before access.

## [unknown-class] dd17f67d2dd7
- Rule: `class.notFound`
- Issues: 2
- Scope: Order::export (lines 21-24)
  - `tests/Fixture/Shop/Order.php:21` Parameter $writer of method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Order::export() has invalid type Voku\PhpstanAgentFormat\Tests\Fixture\Shop\CsvWriter.
    ```php
    19: }
    20:
    21: public function export(CsvWriter $writer): void
    22: {
    23:     $writer->write($this);
    24: }
    ```
  - `line 23` Call to method write() on an unknown class Voku\PhpstanAgentFormat\Tests\Fixture\Shop\CsvWriter.

## [untyped-mixed-value] 9983455420b4
- Rule: `foreach.nonIterable`
- Issues: 4
- Scope: Cart::total (lines 11-22)
  - `tests/Fixture/Shop/Cart.php:17` Argument of an invalid type mixed supplied for foreach, only iterables are supported.
    ```php
    15: {
    16:     $total = 0;
    17:     foreach ($payload['items'] as $item) {
    18:         $total += $item['price'] * $item['quantity'];
    19:     }
    20:
    ```
  - `line 18` (`binaryOp.invalid`) `Binary operation "*" between mixed and mixed results in an error.`
  - `line 18` (`offsetAccess.nonOffsetAccessible`) Cannot access offset 'price' on mixed.
  - `line 18` (`offsetAccess.nonOffsetAccessible`) Cannot access offset 'quantity' on mixed.

## [same-rule-same-symbol] d36e1b960d95
- Rule: `return.type`
- Issues: 2
- Scope: FormatsPrice::formatPrice (lines 9-12)
  - `tests/Fixture/Shop/FormatsPrice.php:11` Method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Cart::formatPrice() should return string but returns (float|int).
    ```php
    9:     public function formatPrice(int $cents): string
    10:     {
    11:         return $cents / 100;
    12:     }
    13: }
    ```
  - `line 11` Method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Order::formatPrice() should return string but returns (float|int).

## [nullable-propagation] 5d3f0b8543fb
- Rule: `argument.type`
- Issues: 2
- All locations: tests/Fixture/Shop/InvoiceService.php:17 tests/Fixture/Shop/ReminderService.php:15
  - `tests/Fixture/Shop/InvoiceService.php:17` Parameter #1 $recipient of method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Mailer::send() expects non-empty-string, non-empty-string|null given.
    - Definition: tests/Fixture/Shop/Mailer.php:12-15 public function send(string $recipient, string $body): void
    ```php
    15:         $customer = $this->customers->find($customerId);
    16:
    17:         $this->mailer->send($customer->email(), 'Your invoice is ready.');
    18:     }
    19: }
    ```

## [undefined-member-from-inferred-type] b9ac790026df
- Rule: `method.notFound`
- Issues: 2
- Scope: Order::ship (lines 11-14)
  - `tests/Fixture/Shop/Order.php:13` Call to an undefined method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Customer::shippingAddress().
    - Definition: tests/Fixture/Shop/Customer.php:7-20 final class Customer
    ```php
    11: public function ship(Customer $customer): string
    12: {
    13:     return $customer->shippingAddress();
    14: }
    15:
    16: public function bill(Customer $customer): string
    ```
  - `line 13` (`return.type`) Method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Order::ship() should return string but returns mixed.

## [undefined-member-from-inferred-type] 775037e54849
- Rule: `method.notFound`
- Issues: 2
- Scope: Order::bill (lines 16-19)
  - `tests/Fixture/Shop/Order.php:18` Call to an undefined method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Customer::billingAddress().
    - Definition: tests/Fixture/Shop/Customer.php:7-20 final class Customer
    ```php
    16: public function bill(Customer $customer): string
    17: {
    18:     return $customer->billingAddress();
    19: }
    20:
    21: public function export(CsvWriter $writer): void
    ```
  - `line 18` (`return.type`) Method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Order::bill() should return string but returns mixed.

## [same-rule-same-symbol] 7304b4cc1306
- Rule: `argument.type`
- Issues: 2
- Scope: Mailer::send (lines 16-19)
  - `tests/Fixture/Shop/Queue/Mailer.php:18` Parameter #1 $cents of method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Cart::formatPrice() expects int, string given.
    - Definition: tests/Fixture/Shop/FormatsPrice.php:9-12 public function formatPrice(int $cents): string
    ```php
    16:     public function send(string $recipient, Cart $cart): void
    17:     {
    18:         $this->mailer->send($recipient, $cart->formatPrice('100'));
    19:     }
    20: }
    ```
  - `line 18` Parameter #1 $recipient of method Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Mailer::send() expects non-empty-string, string given.
    - Definition: tests/Fixture/Shop/Mailer.php:12-15 public function send(string $recipient, string $body): void

## [nullable-propagation] dc5b6e1cb07a
- Rule: `method.nonObject`
- Scope: InvoiceService::notify (lines 13-18)
  - `tests/Fixture/Shop/InvoiceService.php:17` Cannot call method email() on Voku\PhpstanAgentFormat\Tests\Fixture\Shop\Customer|null.
    ```php
    15:         $customer = $this->customers->find($customerId);
    16:
    17:         $this->mailer->send($customer->email(), 'Your invoice is ready.');
    18:     }
    19: }
    ```

