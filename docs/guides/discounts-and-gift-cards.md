# Discounts and gift cards

Discounts, promotion codes, gift cards and store credit all make a customer pay less at the till, so
they are easy to treat as one thing. They are not, and the core treats them differently:

- **A discount reduces the price.** The customer buys the same goods for less, so the taxable value
  falls with it.
- **A gift card or store credit is a payment instrument.** The price is unchanged, so the tax on the sale is
  unchanged, and the card simply pays some or all of it.

The core owns neither concept. It takes the prices you have already worked out, checks that their
arithmetic agrees, and keeps the money facts: lines, tax, stored credit, applications, refunds. Your
application decides which codes are valid, which items they cover, how a discount is spread, and what a
gift card may be used for. This guide shows one way to compose all of that from the core's primitives,
keeping each policy of yours apart from the money movement it allows.

**The interfaces and functions in this guide are illustrative.** They are not part of the package and
no test runs them. Copy them into your own code and adapt them; nothing in `src/` depends on them.

- [The pricing pipeline](#the-pricing-pipeline)
- [A worked mixed-rate example](#a-worked-mixed-rate-example)
- [A code worth more than the basket](#a-code-worth-more-than-the-basket)
- [Handing discounted lines to the core](#handing-discounted-lines-to-the-core)
- [Composing a gift card from primitives](#composing-a-gift-card-from-primitives)
- [Mapping a gift card onto the core](#mapping-a-gift-card-onto-the-core)
- [Refunds and cash-out](#refunds-and-cash-out)
- [Who owns what](#who-owns-what)

---

## The pricing pipeline

Price a basket in five steps, in this order:

1. **Price each item.** Net amount, tax rate and gross amount per item.
2. **Pick the eligible items.** Apply the code's restrictions: product, category, minimum spend,
   first order only, and so on.
3. **Allocate the discount by gross.** Spread the code's value across the eligible items in proportion
   to their gross amounts, never taking more from an item than its gross.
4. **Recompute the tax.** Derive each item's net and tax from its discounted gross.
5. **Work out what is payable.** The gross total after discounts, less any payment instruments (gift
   cards, store credit) the customer uses.

Five rules hold throughout:

- **No item's gross goes below zero**, so no taxable value goes below zero either.
- **A fixed-value discount is allocated across the eligible items.** It never simply comes off the
  order's net subtotal, because that would leave each item's tax computed on a price nobody paid.
- **Tax is recomputed after the discount**, from the discounted gross.
- **Rounding is deterministic.** The same basket and the same code always produce the same pennies on
  the same items, however often you price it. This matters most when the pennies fall across
  different tax rates.
- **Payment instruments come last.** A gift card is applied in step 5, after tax is settled, so it
  never changes the taxable value.

### Gross or net?

The pipeline allocates against the **gross** price. That suits consumer retail where the
shelf price includes tax and the customer expects "£10 off" to mean £10 off
what they pay. It is a convention, not a universal rule. Business-to-business and net-priced markets
often apply a discount to the net and add tax afterwards. Pick one convention per price list and
apply it consistently; the core accepts either, because it never derives tax from a rate.

### Rounding

Allocating a sum in proportion leaves fractions of a penny. One deterministic rule is the
largest-remainder method:

1. Work out each item's exact share.
2. Round each share down to the penny.
3. Hand the pennies left over, one at a time, to the items with the largest fractional parts.
4. Break a tie by the item's position in the basket.

```php
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Brick\Money\Money;

/**
 * Illustrative. Splits $discount across $grosses in proportion, never above each gross.
 *
 * @param list<Money> $grosses the eligible items' gross amounts, in basket order
 * @return list<Money> the discount each item takes
 */
function allocateDiscount(Money $discount, array $grosses): array
{
    $currency = $discount->getCurrency();
    $total = array_reduce($grosses, fn (Money $sum, Money $g) => $sum->plus($g), Money::zero($currency));

    if ($total->isZero()) {
        return array_map(fn (Money $g) => Money::zero($currency), $grosses);   // nothing eligible to discount
    }

    $applied = $discount->isGreaterThan($total) ? $total : $discount;   // capped at the eligible gross

    $pennies = $applied->getMinorAmount()->toInt();
    $shares = [];
    $remainders = [];

    foreach ($grosses as $i => $gross) {
        $exact = BigRational::of($pennies)
            ->multipliedBy($gross->getMinorAmount())
            ->dividedBy($total->getMinorAmount());
        $shares[$i] = $exact->toScale(0, RoundingMode::Down)->toInt();
        $remainders[$i] = $exact->minus($shares[$i]);
    }

    // Hand out the pennies left over: largest remainder first, basket order breaks ties.
    // Each share lost less than one penny to rounding down, so fewer pennies are left over
    // than there are items, and $k never runs past the end of $order.
    $order = array_keys($grosses);
    usort($order, fn (int $a, int $b) => $remainders[$b]->compareTo($remainders[$a]) ?: $a <=> $b);

    for ($left = $pennies - array_sum($shares), $k = 0; $left > 0; $left--, $k++) {
        $shares[$order[$k]]++;
    }

    return array_map(fn (int $p) => Money::ofMinor($p, $currency), $shares);
}
```

Another fixed rule is fine too. Brick's `Money::allocate()`, for one, gives the leftover pennies to the
first parts. What matters is that you choose one rule, keep it, and use the same rule when you later
credit or refund a discounted line.

Rounding tax inside a discounted gross follows the same principle: pick one rule and keep it. Some
regimes round tax per line and others allow it to be rounded once on the invoice total. The core
checks each line's own tax against that line's total, so rounding per line (to the nearest penny,
half up, say) and adding the lines up is the convention that fits it.

## A worked mixed-rate example

A basket of two items, and a £10.00 code that covers both:

| Item | Rate | Net | Tax | Gross |
|---|---|---|---|---|
| Desk lamp | 20% | £10.00 | £2.00 | £12.00 |
| Printed guide | 0% | £5.00 | £0.00 | £5.00 |
| **Total** | | £15.00 | £2.00 | **£17.00** |

**Allocate £10.00 across £17.00 of gross.**

| Item | Exact share | Rounded down | Remainder | Final |
|---|---|---|---|---|
| Desk lamp | 10.00 × 12/17 = 7.0588… | £7.05 | 0.88p | **£7.06** |
| Printed guide | 10.00 × 5/17 = 2.9411… | £2.94 | 0.11p | **£2.94** |

The rounded-down shares come to £9.99. The leftover penny goes to the desk lamp, which has the larger
remainder.

**Recompute tax from each discounted gross.**

| Item | Discounted gross | Tax inside it | Net |
|---|---|---|---|
| Desk lamp | 12.00 − 7.06 = £4.94 | 4.94 × 20/120 = 0.8233… → £0.82 | £4.12 |
| Printed guide | 5.00 − 2.94 = £2.06 | £0.00 | £2.06 |
| **Total** | **£7.00** | **£0.82** | **£6.18** |

The customer pays £7.00, of which £0.82 is tax. Had the £10.00 come off the net subtotal instead, the
order would still carry the original £2.00 of tax on goods that sold for much less.

The penny's destination is not cosmetic. If it had gone to the printed guide, the desk lamp would
have sold for £4.95 with £0.83 of tax. The rounding rule decides how much tax is due.

## A code worth more than the basket

A code's value can be larger than the goods it covers. The discount applied is capped, and the rest
is forfeited:

```
discountApplied = min(codeValue, eligibleGross)
forfeited       = codeValue − discountApplied
```

An £8.50 order with a £10.00 code applies £8.50, leaves £0.00 to pay, and forfeits £1.50. When every
item is eligible, `eligibleGross` is the order total.

A discount is a price reduction, not money. **The forfeited £1.50 must never become customer credit.**
Surfacing it is your job: show it at checkout, keep it on your own discount record, and report on it.
The core never sees the code's face value, only the discounted lines.

Eligibility changes the cap. Take a basket with a £6.00 eligible item, a £4.00 item the code excludes,
and a £10.00 code:

- The eligible item takes £6.00 and goes to £0.00.
- The excluded item is still paid in full: £4.00.
- £4.00 of the code is forfeited.

The excluded item never absorbs the excess.

## Handing discounted lines to the core

Send the core the result of the pipeline: one `OrderLine` per item, with its allocated discount as a
line discount and its recomputed tax as an inclusive `TaxLine`. The line total is the discounted gross.

```php
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;

use function Superscript\Monads\Option\None;

$order->addLine(new OrderLine(
    lineId: LineId::fromString('line-lamp'),
    externalProductRef: None(),
    description: 'Desk lamp',
    quantity: 1,
    unitAmount: Money::of('12.00', 'GBP'),     // the gross shelf price
    lineDiscounts: [new DiscountSnapshot(None(), 'SPRING10', DiscountKind::Fixed, Money::of('7.06', 'GBP'))],
    taxLines: [new TaxLine('vat_standard', 'VAT', TaxTreatment::Inclusive, Money::of('0.82', 'GBP'))],
    lineTotal: Money::of('4.94', 'GBP'),       // 1 × 12.00 − 7.06; inclusive tax adds nothing
));

$order->addLine(new OrderLine(
    lineId: LineId::fromString('line-guide'),
    externalProductRef: None(),
    description: 'Printed guide',
    quantity: 1,
    unitAmount: Money::of('5.00', 'GBP'),
    lineDiscounts: [new DiscountSnapshot(None(), 'SPRING10', DiscountKind::Fixed, Money::of('2.94', 'GBP'))],
    taxLines: [new TaxLine('vat_zero', 'VAT', TaxTreatment::Inclusive, Money::of('0.00', 'GBP'))],
    lineTotal: Money::of('2.06', 'GBP'),
));
```

The core checks that `lineTotal = quantity × unitAmount − line discounts + exclusive tax`, and that the
tax is no larger than the line. It does not check your allocation or your rate: those are yours.

Three points to keep in mind:

- **Use line discounts, not `applyDiscount()`, when tax should fall.** An order-level discount comes
  off revenue and never off tax (see [Ordering](ordering.md#discounts)). That is right for a discount
  the tax authority does not recognise, and wrong for a promotion that lowers the selling price.
- **Cap before you send.** Send the capped discount. Placement refuses an order-level discount larger
  than the order's charge lines allow (each the lesser of its net of tax and its total), on every
  kind of order. A recurring invoice may still net
  to credit (see [Ordering](ordering.md#corrective-documents-and-credit)), but never for more than
  its credit lines return, so a promotion never turns into money owed to the customer. Deciding the
  cap and what is forfeited is yours.
- **Keep the allocation.** Store each line's discount and the rounding rule used. A later partial
  refund of one discounted item has to credit what that item actually sold for.

## Composing a gift card from primitives

The core has no gift-card type, and it does not need one. A gift card is a prepaid way to buy things,
not a bank account, and you build it from three separate pieces:

1. **Stored value.** The card's balance, held by the core as a customer balance.
2. **Redemption.** Your code decides that the card may pay for this order. The core then applies the
   balance to the order, and enforces the currency, the arithmetic and that the card is never
   overdrawn.
3. **Payout.** Turning value back into money is a separate financial operation, which your code only
   starts once a policy of yours has allowed it.

Keep the policy and the money movement apart. A policy object answers yes or no and moves nothing; an
operation in the core moves money and decides nothing about entitlement. Here the policy is
consumer-side and kept as small as it can be:

```php
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/** Illustrative, consumer-side. Decides; never moves money. PayoutDestination is your own type. */
interface GiftCardPolicy
{
    public function mayRedeem(CustomerBalanceId $card, OrderId $order): bool;

    public function mayPayOut(CustomerBalanceId $card, Money $amount, PayoutDestination $destination): bool;
}
```

Your redemption and payout handlers ask the policy first, then call the core. The defaults that suit
most retailers:

- **Partial redemption is normal.** An £8.50 purchase on a £10.00 card leaves £1.50 on the card.
- **The balance stays on the card** indefinitely, or until it expires under the terms the customer
  agreed to.
- **Payout is refused by default.** `mayPayOut()` answers `false` unless the card's terms say
  otherwise. By default, a remaining balance is not paid out.
- **A payout, where offered, is its own operation** with its own audit trail and payment processing,
  never a side effect of spending.

## Mapping a gift card onto the core

| Piece | In the core |
|---|---|
| Stored value | One `CustomerBalance` per card. Use the card's internal id as the `CustomerBalanceId`, so the balance belongs to the card rather than to whoever bought it. |
| Selling a card | A payment with no order. When it captures, credit the card's balance with `CreditOrigin::prepaymentFor($payment, $charge, $captureEventId)`. Naming the charge lets a chargeback on the purchase be recovered from the card, and a redelivered capture credits nothing. See [Customer balance](customer-balance.md#crediting). |
| Redemption | `applyToOrder($orderId, $amount)`, or point the `AvailableBalance` fact at the card's balance so `OrderSettlementProcess` draws on it. It refuses rather than caps: ask for `min(card balance, amount due)`. |
| Partial redemption and the remaining balance | Built in. The balance keeps whatever is not applied, and records every application. |
| Expiry | Your policy. Stored credit never expires on its own. When the card's terms say it has expired, `debit()` what is left. That records `billing.balance.debited` on the balance but posts nothing to the ledger, and no shipped transaction type covers it, so recognise the expired value with a hand-built entry through `recordEntry()` (see [below](#posting-an-expired-card)). |
| Payout | Partly supported. `requestWithdrawal()` pays credit back only to **the card that funded it**, the purchaser's charge. That suits a refund to the purchaser. **A payout to any other destination, such as the holder's own bank account, is not supported by the core today.** The core never pays out on its own. |

The tax on a gift card follows the instrument rule. Selling the card is not a sale of goods, and
spending it does not reduce the taxable value of what it buys. A £10.00 card spent on an £8.50 item
records an £8.50 sale with its full tax, an £8.50 application from the card's balance, and £1.50 left
on the card. When tax falls due on the card itself depends on the jurisdiction and the type of
voucher; settle it with your adviser.

### Posting an expired card

No shipped transaction type moves expired value into income. Either register a type of your own, such
as `x_gift_card_expiry` (see [Extending](../extending.md#adding-your-own-transaction-types)), or post a
journal entry backed by your expiry event, in the same way as
[releasing deferred revenue](ledger.md#placement-policies). The entry below moves the expired value out
of the customer-balance liability and into an income account of your choosing:

```php
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use Psl\Collection\Vector;

$source = JournalSource::fromEvent('gift_card.expired:card-1');

$ledger->recordEntry($source, JournalEntry::of($source, $expiredAt, new Vector([
    JournalLine::debit($chart->customerBalance('internal'), Money::of('1.50', 'GBP')),
    JournalLine::credit($chart->revenueForCategory('breakage'), Money::of('1.50', 'GBP')),
])))->expect('the period is open');
```

Name the source after something that happens once, such as the card's expiry, so a redelivered
message cannot post it twice: the ledger refuses a second entry for the same source. Whether expired
value is income, and when, is an accounting question for your own policy.

### Prepaid products that are not gift cards

Some prepaid products are electronic money, regulated differently from a retailer's closed-loop gift
card. They usually carry a right to redeem the balance for money, so cash redemption is a duty rather
than an option. Decide which kind of product you are offering before you build any of this. The
balance mechanics in the core are the same, but your payout policy is not.

## Refunds and cash-out

Two things that both send money back to a customer are easy to confuse:

- **A refund** reverses a purchase: the goods came back, or the order was cancelled. As a general
  rule, a refund goes back to the means of payment the customer used, unless the customer agrees
  otherwise.
- **Cash-out** turns an unused gift-card balance into money. It is a payout: a separate operation
  your policy must allow under the card's terms, never something a refund triggers.

When an order was paid by more than one instrument, how you split the refund is **your merchant
policy**. You might split it in proportion to what each instrument paid, refund the card first, or use
another rule your terms set out. The core does not choose; it carries out the split you decide.

Take an order paid £5.00 by card and £5.00 from a gift card, refunded in full under a proportional
policy:

- **The card part goes through the gateway.** Request a `Refund` with `RefundRoute::toGateway()` for
  £5.00. `RefundProcess` reverses that payment's allocation once the refund succeeds (see
  [Refunds](refunds.md#what-happens-to-the-order)).
- **The gift-card part goes back onto the card.** No provider is involved. Call `reverseApplication($orderId,
  £5.00)` on the card's balance, and reverse the balance application's allocation with `reverse()`
  on the allocation, using `FundingSourceRef::balanceApplication(...)`. No saga does this for you.
- **Then update the order.** Once both have settled, call `markRefunded()` with the cumulative amount.

The two halves settle independently, so one can succeed while the other fails. The order you take
them in is your choice. A common one is to wait for the gateway refund to succeed, then reverse the
balance application. The balance reversal involves no provider and cannot be declined, so doing it
last avoids handing back gift-card value for a refund whose card half never went through.

A `Refund` with `RefundRoute::toCustomerBalance()` is something else. It sends money that came in by
card *onto* a balance, as store credit. Use it only when the customer has agreed to take credit instead
of a refund to their card.

This guide describes common practice and is not legal advice. Refund and voucher rules differ between
jurisdictions and product types; check the rules that apply to you.

## Who owns what

| Concern | Owner |
|---|---|
| Valid codes, eligibility, stacking rules | You |
| Allocating a discount, rounding, the cap and the forfeit | You |
| Recomputing tax after a discount | You |
| Checking that each line's arithmetic and tax agree | The core |
| Refusing a discount larger than the order's charges | The core |
| Stored value: the card's balance and every movement on it | The core, as a customer balance |
| Partial redemption and the remaining balance | The core |
| Refusing to spend more than the card holds | The core |
| Whether a card may be redeemed for an order | You |
| Expiry, and what happens to an expired balance | You |
| Whether a balance may be paid out, and to where | You |
| Carrying out a payout | The core, to the funding card only |
| Which instrument a refund goes back to, and the split | You |
| Carrying out each part of that split | You call each part by hand: a gateway refund, or `reverseApplication()`. The core executes each one, and no saga coordinates them |

## Next

- [Ordering](ordering.md): lines, line discounts, order-level discounts and corrective documents.
- [Customer balance](customer-balance.md): crediting, applying, withdrawing and reversing stored credit.
- [Refunds](refunds.md): the gateway route, the balance route and what happens to the order.
