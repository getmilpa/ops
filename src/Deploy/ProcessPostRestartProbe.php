<?php

/**
 * This file is part of Milpa Ops — the system's metabolism: security,
 * backup, scheduled maintenance and bootstrap for the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/ops
 */

declare(strict_types=1);

namespace Milpa\Ops\Deploy;

/**
 * Post-restart subprocess probe (e.g. `php bin/coa doctor --ci` or BootWitness command).
 *
 * Executes argv directly through `proc_open()` without shell interpolation and enforces exit code 0.
 */
final class ProcessPostRestartProbe implements PostRestartProbeInterface
{
    /**
     * @param string       $probeName unique probe identifier (e.g. `doctor_ci`, `boot_witness`)
     * @param list<string> $command   non-empty argv passed directly to `proc_open` (no shell)
     * @param string       $cwd       working directory where the command executes
     */
    public function __construct(
        private readonly string $probeName,
        private readonly array $command,
        private readonly string $cwd,
    ) {
        if (trim($probeName) === '') {
            throw new \InvalidArgumentException('ProcessPostRestartProbe name cannot be empty.');
        }
        if ($command === []) {
            throw new \InvalidArgumentException('ProcessPostRestartProbe command cannot be empty.');
        }
        if (!is_dir($cwd)) {
            throw new \InvalidArgumentException('ProcessPostRestartProbe cwd does not exist: ' . $cwd);
        }
    }

    public function name(): string
    {
        return $this->probeName;
    }

    /**
     * Executes the configured post-restart verification command and throws on non-zero exit.
     */
    public function verify(): void
    {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($this->command, $descriptors, $pipes, $this->cwd);
        if (!\is_resource($proc)) {
            throw new \RuntimeException(\sprintf('Post-restart probe "%s" could not launch process.', $this->probeName));
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        if ($exit !== 0) {
            $detail = trim($stderr !== '' ? $stderr : $stdout);
            throw new \RuntimeException(\sprintf(
                'Post-restart probe "%s" exited with code %d%s.',
                $this->probeName,
                $exit,
                $detail !== '' ? ': ' . substr($detail, 0, 240) : '',
            ));
        }
    }
}
