<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Str;

/**
 * Runs `tools/check-gate-integrity.php` against throwaway repositories, so the check that stops a
 * change from weakening the gates cannot itself be weakened without a failing test.
 *
 * The script is a gate, not package code, so these tests cover nothing.
 */
#[CoversNothing]
final class CheckGateIntegrityTest extends TestCase
{
    private const string COMPOSER = <<<'JSON'
        {
            "name": "acme/billing",
            "require": {"php": "^8.4"},
            "scripts": {"test:mutation": "vendor/bin/infection --min-msi=100"}
        }
        JSON;

    private ThrowawayRepository $repository;

    protected function setUp(): void
    {
        $this->repository = ThrowawayRepository::create();
        $this->repository->write('composer.json', self::COMPOSER);
        $this->repository->write('src/Core/OrderPolicy.php', "<?php\n\nfinal class OrderPolicy {}\n");
        $this->repository->write(
            'tests/Unit/OrderPolicyTest.php',
            "<?php\n\nfinal class OrderPolicyTest\n{\n    #[Test]\n    public function itRefuses(): void {}\n\n    #[Test]\n    public function itAllows(): void {}\n}\n",
        );
        $this->repository->write('tests/Unit/LegacyTest.php', "<?php\n");
        $this->repository->write('features/ordering.feature', "Feature: Ordering\n\n  Scenario: An order is placed\n");
        $this->repository->write('infection.json5', '{"minMsi": 100}');
        $this->repository->commit('base');
        $this->repository->git('switch', '--quiet', '-c', 'head');
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    #[Test]
    public function aChangeThatLeavesTheGatesAlonePasses(): void
    {
        $this->repository->write('src/Core/OrderPolicy.php', "<?php\n\nfinal class OrderPolicy\n{\n}\n");
        $this->repository->write('composer.json', Str\replace(
            self::COMPOSER,
            '"php": "^8.4"',
            '"php": "^8.4", "psr/clock": "^1.0"',
        ));
        $this->repository->commit('code only');

        [$exit, $output] = $this->check();

        self::assertSame(0, $exit, $output);
        self::assertSame("gate-integrity: no gate weakened.\n", $output);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function suppressionsInCode(): iterable
    {
        yield 'a phpstan ignore' => ['// @phpstan-ignore argument.type', '@phpstan-ignore argument.type'];
        yield 'a phpstan next-line ignore' => ['// @phpstan-ignore-next-line', '@phpstan-ignore-next-line'];
        yield 'a coverage ignore' => ['/** @codeCoverageIgnore */', '@codeCoverageIgnore'];
        yield 'a coverage ignore block' => ['// @codeCoverageIgnoreStart', '@codeCoverageIgnoreStart'];
        yield 'an infection ignore' => ['/** @infection-ignore-all */', '@infection-ignore-all'];
        yield 'a mago expectation' => ['// @mago-expect lint:no-empty', '@mago-expect'];
        yield 'a mago ignore' => ['// @mago-ignore analysis:possibly-null', '@mago-ignore'];
    }

    #[Test]
    #[DataProvider('suppressionsInCode')]
    public function aSuppressionAddedToSourceFails(string $suppression, string $expected): void
    {
        $this->repository->write('src/Core/OrderPolicy.php', "<?php\n\n{$suppression}\nfinal class OrderPolicy {}\n");
        $this->repository->commit('suppressed');

        [$exit, $output] = $this->check();

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('suppression added in src/Core/OrderPolicy.php', $output);
        self::assertStringContainsString($expected, $output);
        self::assertStringContainsString('gate-change-approved', $output);
    }

    #[Test]
    public function theOneSuppressionTestsUseOnPurposePasses(): void
    {
        $this->repository->write(
            'tests/Unit/OrderPolicyTest.php',
            "<?php\n\nfinal class OrderPolicyTest\n{\n    #[Test]\n    public function itRefuses(): void { new Code(''); // @phpstan-ignore argument.type\n    }\n\n    #[Test]\n    public function itAllows(): void {}\n}\n",
        );
        $this->repository->commit('an invalid argument on purpose');

        [$exit, $output] = $this->check();

        self::assertSame(0, $exit, $output);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function suppressionsInTests(): iterable
    {
        yield 'another phpstan identifier' => ['tests/Unit/OrderPolicyTest.php', '// @phpstan-ignore method.notFound'];
        yield 'a second identifier' => [
            'tests/Unit/OrderPolicyTest.php',
            '// @phpstan-ignore argument.type, method.notFound',
        ];
        yield 'a bare phpstan ignore' => ['tests/Unit/OrderPolicyTest.php', '// @phpstan-ignore-line'];
        yield 'a coverage ignore' => ['tests/Unit/OrderPolicyTest.php', '/** @codeCoverageIgnore */'];
        yield 'an example' => ['examples/place-order.php', '// @phpstan-ignore-next-line'];
        yield 'a Behat context' => ['features/bootstrap/OrderingContext.php', '// @mago-expect lint:no-empty'];
    }

    #[Test]
    #[DataProvider('suppressionsInTests')]
    public function anyOtherSuppressionAddedToTestsFails(string $file, string $suppression): void
    {
        $this->repository->write($file, "<?php\n\n{$suppression}\n");
        $this->repository->commit('suppressed');

        [$exit, $output] = $this->check();

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString("suppression added in {$file}", $output);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function gateConfiguration(): iterable
    {
        yield 'phpstan config' => ['phpstan.neon.dist'];
        yield 'the core phpstan config' => ['phpstan.core.neon'];
        yield 'phpunit config' => ['phpunit.xml.dist'];
        yield 'the core phpunit config' => ['phpunit.core.xml.dist'];
        yield 'infection config' => ['infection.json5'];
        yield 'mago config' => ['mago.toml'];
        yield 'behat config' => ['behat.yml.dist'];
        yield 'a gate script' => ['tools/check-mutation-escapes.php'];
        yield 'a gate script test' => ['tests/Tooling/CheckMutationEscapesTest.php'];
        yield 'a workflow' => ['.github/workflows/code-quality.yml'];
        yield 'code owners' => ['.github/CODEOWNERS'];
    }

    #[Test]
    #[DataProvider('gateConfiguration')]
    public function touchingGateConfigurationFails(string $file): void
    {
        $this->repository->write($file, 'changed');
        $this->repository->commit('gate config');

        [$exit, $output] = $this->check();

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString("gate configuration changed: {$file}", $output);
    }

    #[Test]
    public function loweringTheMutationThresholdInComposerScriptsFails(): void
    {
        $this->repository->write('composer.json', Str\replace(self::COMPOSER, '--min-msi=100', '--min-msi=90'));
        $this->repository->commit('looser');

        [$exit, $output] = $this->check();

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('gate configuration changed: the scripts of composer.json', $output);
    }

    #[Test]
    public function theApprovalLabelLetsTheSameChangesPass(): void
    {
        $this->repository->write(
            'src/Core/OrderPolicy.php',
            "<?php\n\n// @phpstan-ignore-next-line\nfinal class OrderPolicy {}\n",
        );
        $this->repository->write('infection.json5', '{"minMsi": 90}');
        $this->repository->commit('approved gate change');

        [$exit, $output] = $this->check('--approved');

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('a maintainer approved these gate changes:', $output);
        self::assertStringContainsString('gate configuration changed: infection.json5', $output);
        self::assertStringContainsString('suppression added in src/Core/OrderPolicy.php', $output);
    }

    #[Test]
    public function deletingTestsWarnsWithoutFailing(): void
    {
        $this->repository->write(
            'tests/Unit/OrderPolicyTest.php',
            "<?php\n\nfinal class OrderPolicyTest\n{\n    #[Test]\n    public function itAllows(): void {}\n}\n",
        );
        $this->repository->delete('tests/Unit/LegacyTest.php');
        $this->repository->write('features/ordering.feature', "Feature: Ordering\n");
        $this->repository->commit('fewer tests');

        [$exit, $output] = $this->check();

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('warning: test file deleted: tests/Unit/LegacyTest.php', $output);
        self::assertStringContainsString(
            'warning: 1 test(s) or scenario(s) removed from tests/Unit/OrderPolicyTest.php',
            $output,
        );
        self::assertStringContainsString(
            'warning: 1 test(s) or scenario(s) removed from features/ordering.feature',
            $output,
        );
        self::assertStringContainsString('no gate weakened.', $output);
    }

    #[Test]
    public function onlyTheChangesSinceTheMergeBaseCount(): void
    {
        $this->repository->git('switch', '--quiet', 'main');
        $this->repository->write('infection.json5', '{"minMsi": 100, "timeout": 30}');
        $this->repository->commit('changed on the base after the branch point');
        $this->repository->git('switch', '--quiet', 'head');

        [$exit, $output] = $this->check();

        self::assertSame(0, $exit, $output);
    }

    #[Test]
    public function aMissingBaseIsAUsageError(): void
    {
        [$exit, $output] = $this->repository->tool('check-gate-integrity.php', '--approved');

        self::assertSame(2, $exit);
        self::assertStringContainsString('usage:', $output);
    }

    #[Test]
    public function aBaseGitCannotResolveFails(): void
    {
        [$exit, $output] = $this->repository->tool('check-gate-integrity.php', 'no-such-branch');

        self::assertSame(2, $exit);
        self::assertStringContainsString('git merge-base no-such-branch HEAD failed', $output);
    }

    /**
     * @return array{int, string}
     */
    private function check(string ...$flags): array
    {
        return $this->repository->tool('check-gate-integrity.php', ...[...$flags, 'main', 'head']);
    }
}
