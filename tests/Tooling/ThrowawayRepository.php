<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Tooling;

use Psl\SecureRandom;
use Psl\Str;
use Psl\Vec;
use RuntimeException;

/**
 * A git repository in a temporary directory, for running the diff-based gate scripts against a
 * base branch and a head branch built by the test.
 */
final readonly class ThrowawayRepository
{
    private function __construct(
        public string $path,
    ) {}

    public static function create(): self
    {
        $path =
            \sys_get_temp_dir() . '/billing-gate-' . SecureRandom\string(12, 'abcdefghijklmnopqrstuvwxyz0123456789');

        if (!\mkdir($path) && !\is_dir($path)) {
            throw new RuntimeException("Could not create {$path}.");
        }

        $repository = new self($path);
        $repository->git('init', '--quiet', '--initial-branch=main');
        $repository->git('config', 'user.email', 'gate@example.test');
        $repository->git('config', 'user.name', 'Gate Test');
        $repository->git('config', 'commit.gpgsign', 'false');

        return $repository;
    }

    public function write(string $file, string $contents): void
    {
        $target = "{$this->path}/{$file}";
        $directory = \dirname($target);

        if (!\is_dir($directory) && !\mkdir($directory, 0o777, true)) {
            throw new RuntimeException("Could not create {$directory}.");
        }

        \file_put_contents($target, $contents);
    }

    public function delete(string $file): void
    {
        $this->git('rm', '--quiet', $file);
    }

    public function commit(string $message): void
    {
        $this->git('add', '--all');
        $this->git('commit', '--quiet', '--allow-empty', '-m', $message);
    }

    public function git(string ...$arguments): string
    {
        [$exit, $output] = $this->run(['git', ...Vec\values($arguments)]);

        if ($exit !== 0) {
            throw new RuntimeException('git ' . Str\join(Vec\values($arguments), ' ') . " failed: {$output}");
        }

        return $output;
    }

    /**
     * Runs a script from this checkout's `tools/` with the repository as its working directory.
     *
     * @return array{int, string} the exit code, and stdout and stderr together
     */
    public function tool(string $script, string ...$arguments): array
    {
        return $this->run([\PHP_BINARY, __DIR__ . "/../../tools/{$script}", ...Vec\values($arguments)]);
    }

    public function remove(): void
    {
        $this->run(['rm', '-rf', $this->path]);
    }

    /**
     * @param non-empty-list<string> $command
     *
     * @return array{int, string}
     */
    private function run(array $command): array
    {
        $process = \proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->path);

        if (!\is_resource($process)) {
            throw new RuntimeException('Could not run ' . $command[0] . '.');
        }

        $output = \stream_get_contents($pipes[1]) . \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        return [\proc_close($process), $output];
    }
}
