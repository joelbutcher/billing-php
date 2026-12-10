<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs `tools/check-stored-payload-fixtures.php` against throwaway repositories, so the rule that
 * stored payload fixtures are only ever added cannot be weakened without a failing test.
 *
 * The script is a gate, not package code, so these tests cover nothing.
 */
#[CoversNothing]
final class CheckStoredPayloadFixturesTest extends TestCase
{
    private const string FIXTURES = 'tests/Contract/StoredPayloads/Fixtures/';

    private ThrowawayRepository $repository;

    protected function setUp(): void
    {
        $this->repository = ThrowawayRepository::create();
        $this->repository->write(self::FIXTURES . 'billing.order.placed.json', '{"payload":{"order":"order-1"}}');
        $this->repository->write(self::FIXTURES . 'billing.order.drafted.json', '{"payload":{}}');
        $this->repository->write('src/Order.php', '<?php');
        $this->repository->commit('base');
        $this->repository->git('switch', '--quiet', '-c', 'head');
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    #[Test]
    public function aHeadThatLeavesTheFixturesAlonePasses(): void
    {
        $this->repository->write('src/Order.php', '<?php // changed');
        $this->repository->commit('code only');

        [$exit, $output] = $this->repository->tool('check-stored-payload-fixtures.php', 'main');

        self::assertSame(0, $exit, $output);
        self::assertSame("stored-payload-fixtures: no existing fixture changed.\n", $output);
    }

    #[Test]
    public function addingAFixturePasses(): void
    {
        $this->repository->write(self::FIXTURES . 'billing.order.cancelled.json', '{"payload":{}}');
        $this->repository->write(self::FIXTURES . 'billing.order.placed@older.json', '{"payload":{}}');
        $this->repository->commit('new fixtures');

        [$exit, $output] = $this->repository->tool('check-stored-payload-fixtures.php', 'main', 'head');

        self::assertSame(0, $exit, $output);
    }

    #[Test]
    public function editingAFixtureFails(): void
    {
        $this->repository->write(self::FIXTURES . 'billing.order.placed.json', '{"payload":{"order_ref":"order-1"}}');
        $this->repository->commit('renamed a key');

        [$exit, $output] = $this->repository->tool('check-stored-payload-fixtures.php', 'main');

        self::assertSame(1, $exit);
        self::assertStringContainsString('may only be added', $output);
        self::assertStringContainsString('modified: ' . self::FIXTURES . 'billing.order.placed.json', $output);
    }

    #[Test]
    public function deletingAFixtureFails(): void
    {
        $this->repository->delete(self::FIXTURES . 'billing.order.drafted.json');
        $this->repository->commit('dropped a fixture');

        [$exit, $output] = $this->repository->tool('check-stored-payload-fixtures.php', 'main');

        self::assertSame(1, $exit);
        self::assertStringContainsString('deleted: ' . self::FIXTURES . 'billing.order.drafted.json', $output);
    }

    #[Test]
    public function renamingAFixtureFails(): void
    {
        $this->repository->git(
            'mv',
            self::FIXTURES . 'billing.order.placed.json',
            self::FIXTURES . 'billing.order.submitted.json',
        );
        $this->repository->commit('renamed an event');

        [$exit, $output] = $this->repository->tool('check-stored-payload-fixtures.php', 'main');

        self::assertSame(1, $exit);
        self::assertStringContainsString(
            'renamed: '
            . self::FIXTURES
            . 'billing.order.placed.json -> '
            . self::FIXTURES
            . 'billing.order.submitted.json',
            $output,
        );
    }

    #[Test]
    public function onlyTheChangesSinceTheMergeBaseCount(): void
    {
        $this->repository->git('switch', '--quiet', 'main');
        $this->repository->write(self::FIXTURES . 'billing.order.placed.json', '{"payload":{"order":"order-2"}}');
        $this->repository->commit('changed on the base after the branch point');
        $this->repository->git('switch', '--quiet', 'head');

        [$exit, $output] = $this->repository->tool('check-stored-payload-fixtures.php', 'main');

        self::assertSame(0, $exit, $output);
    }

    #[Test]
    public function aMissingBaseIsAUsageError(): void
    {
        [$exit, $output] = $this->repository->tool('check-stored-payload-fixtures.php');

        self::assertSame(2, $exit);
        self::assertStringContainsString('usage:', $output);
    }

    #[Test]
    public function aBaseGitCannotResolveFails(): void
    {
        [$exit, $output] = $this->repository->tool('check-stored-payload-fixtures.php', 'no-such-branch');

        self::assertSame(2, $exit);
        self::assertStringContainsString('git diff no-such-branch...HEAD failed', $output);
    }
}
