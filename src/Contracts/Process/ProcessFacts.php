<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use Psl\Iter;
use Psl\Vec;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The read-side answer a runner resolved for one {@see FactRequest}, handed to a saga
 * before {@see ProcessManager::handle()} so the handler stays a pure function of
 * message, state and facts.
 *
 * That purity is not decoration. A handler that queried a projection itself would
 * decide differently on replay depending on when it ran, which makes replay unsound
 * and behaviour untestable without a live read model. Hoisting the query into the
 * runner puts the non-determinism in one place, at the edge, where it can be
 * snapshotted and logged.
 *
 * The answer carries the request it answers, so {@see self::answer()} can check that
 * the runner resolved the question that was asked — the right bound, for the right
 * funding source, over every order — and not merely something plausible. A saga that
 * cannot verify that must move no money: an incomplete answer under-distributes, and a
 * wrong-bound answer can reverse a customer's own deposit.
 *
 * ## Two answer slots, because two bounds have different shapes
 *
 * An obligation bound is an {@see ObligationTarget}; an available balance is an
 * {@see AvailableBalance}, which must also name the stream the credit lives on. They are
 * stored separately rather than behind one loosely-typed map, so facts resolved for one
 * bound can never surface as the other — the {@see FactRequest::matches()} check already
 * catches a runner that answered a different question, and separate storage means a
 * *mis-shaped* answer to the right question is caught too.
 */
final readonly class ProcessFacts
{
    /**
     * @param array<non-empty-string, ObligationTarget> $obligations keyed by order id
     * @param array<non-empty-string, AvailableBalance> $balances keyed by order id
     */
    private function __construct(
        private ?FactRequest $request,
        private array $obligations,
        private array $balances,
    ) {}

    /** Nothing was asked, or nothing could be answered. */
    public static function none(): self
    {
        return new self(null, [], []);
    }

    /**
     * Later answers win: a resolver answering twice for one order is a bug, but keeping
     * the staler of the two would be the worse failure.
     */
    public static function forRequest(FactRequest $request, ObligationTarget ...$obligations): self
    {
        /** @var array<non-empty-string, ObligationTarget> $keyed */
        $keyed = [];

        foreach ($obligations as $obligation) {
            $keyed[$obligation->order->value] = $obligation;
        }

        return new self($request, $keyed, []);
    }

    /**
     * The runner's answer to a {@see FactKind::AvailableBalance} question. Later answers
     * win, for the same reason they do for obligations.
     */
    public static function forBalances(FactRequest $request, AvailableBalance ...$balances): self
    {
        /** @var array<non-empty-string, AvailableBalance> $keyed */
        $keyed = [];

        foreach ($balances as $balance) {
            $keyed[$balance->order->value] = $balance;
        }

        return new self($request, [], $keyed);
    }

    /**
     * The obligations for this request, in the order it asked for them — the priority a
     * distribution fills them in — or `None` when these facts do not answer it.
     *
     * `None` is the only safe response to a mismatch: it means the runner resolved a
     * different question, or could not answer for every order, and either way a plan built
     * on the result would move the wrong money.
     *
     * @return Option<list<ObligationTarget>>
     */
    public function answer(FactRequest $request): Option
    {
        /** @var Option<list<ObligationTarget>> */
        return $this->resolved($request, $this->obligations);
    }

    /**
     * @return Option<list<AvailableBalance>>
     */
    public function balances(FactRequest $request): Option
    {
        /** @var Option<list<AvailableBalance>> */
        return $this->resolved($request, $this->balances);
    }

    /**
     * True when every named order has an obligation answer. Vacuously true when
     * nothing was asked.
     */
    public function cover(OrderId ...$orders): bool
    {
        foreach ($orders as $order) {
            if (!Iter\contains_key($this->obligations, $order->value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<ObligationTarget>
     */
    public function all(): array
    {
        return Vec\values($this->obligations);
    }

    /**
     * One bound's answers, checked against the question that was asked and returned in
     * the priority it was asked in. Shared by both slots so neither can drift into a
     * laxer check than the other.
     *
     * @template TAnswer of object
     *
     * @param array<non-empty-string, TAnswer> $answers
     *
     * @return Option<list<TAnswer>>
     */
    private function resolved(FactRequest $request, array $answers): Option
    {
        if ($this->request === null || !$this->request->matches($request) || $request->isEmpty()) {
            return None();
        }

        /** @var list<TAnswer> $found */
        $found = [];

        foreach ($request->orders as $order) {
            if (!Iter\contains_key($answers, $order->value)) {
                return None();
            }

            $found[] = $answers[$order->value];
        }

        return Some($found);
    }
}
