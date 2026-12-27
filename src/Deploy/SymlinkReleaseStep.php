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
 * Atomic symlink release switcher with instant rollback to the prior healthy target.
 *
 * Creates a sibling temporary symlink and replaces `$linkPath` atomically via `rename()`, recording
 * the previous link destination so {@see rollback()} restores the previous release in one rename.
 */
final class SymlinkReleaseStep implements RollbackableStepInterface
{
    private ?string $previousTarget = null;
    private bool $hadPreviousLink = false;

    public function __construct(
        private readonly string $linkPath,
        private readonly string $releaseTarget,
        private readonly string $stepName = 'switch_current_symlink',
    ) {
        if (trim($linkPath) === '' || trim($releaseTarget) === '') {
            throw new \InvalidArgumentException('SymlinkReleaseStep paths cannot be empty.');
        }
    }

    public function name(): string
    {
        return $this->stepName;
    }

    /**
     * Switches the release symlink atomically to `$releaseTarget` while recording the previous link.
     */
    public function run(): void
    {
        if (!is_dir($this->releaseTarget)) {
            throw new \RuntimeException('Release target directory does not exist: ' . $this->releaseTarget);
        }

        if (is_link($this->linkPath)) {
            $target = readlink($this->linkPath);
            if (\is_string($target)) {
                $this->previousTarget = $target;
                $this->hadPreviousLink = true;
            }
        } elseif (file_exists($this->linkPath)) {
            throw new \RuntimeException('Refusing to overwrite non-symlink path: ' . $this->linkPath);
        }

        self::atomicSwitch($this->linkPath, $this->releaseTarget);
    }

    /**
     * Restores the previous release symlink target or removes the newly created symlink.
     */
    public function rollback(): void
    {
        if ($this->hadPreviousLink && $this->previousTarget !== null) {
            self::atomicSwitch($this->linkPath, $this->previousTarget);

            return;
        }

        if (is_link($this->linkPath)) {
            @unlink($this->linkPath);
        }
    }

    private static function atomicSwitch(string $linkPath, string $target): void
    {
        $dir = \dirname($linkPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create parent directory for release symlink: ' . $dir);
        }

        $tmpLink = $dir . '/.release-link-' . bin2hex(random_bytes(8));
        if (!@symlink($target, $tmpLink)) {
            throw new \RuntimeException('Cannot create temporary release symlink.');
        }

        if (!@rename($tmpLink, $linkPath)) {
            @unlink($tmpLink);
            throw new \RuntimeException('Cannot atomically switch release symlink to ' . $target);
        }
    }
}
