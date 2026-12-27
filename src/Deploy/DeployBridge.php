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

use Milpa\Ops\Telemetry\AggregatedFrictionExport;
use Milpa\Ops\Telemetry\ExportOutcome;
use Milpa\Ops\Telemetry\LocalFrictionLog;
use Psr\Log\LoggerInterface;

/**
 * High-level deployment bridge (`deploy:plan --dry-run`, `deploy:apply --plan=...`, friction log)
 * connecting {@see DeployProfile}, {@see DeployPlan}, {@see VerifiedDeployOrchestrator}, and
 * {@see LocalFrictionLog} (greenhouse decisions/0675 Decision #9).
 */
final class DeployBridge
{
    public function __construct(
        private readonly LocalFrictionLog $frictionLog,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Produces a deterministic offline deployment plan and starter proxy/runtime template.
     *
     * Never opens network connections or mutates remote targets (`--dry-run` safe).
     *
     * @param list<string> $plannedSteps
     *
     * @return array{plan: DeployPlan, template: string, requiredProbes: list<string>}
     */
    public function plan(
        DeployProfile $profile,
        string $target,
        string $appRoot,
        string $domain,
        string $artifactSha256,
        ?string $lockPath = null,
        int $ttlSeconds = 3600,
        array $plannedSteps = ['switch_current_symlink'],
        ?int $now = null,
    ): array {
        if ($ttlSeconds < 60 || $ttlSeconds > 86400) {
            throw new \InvalidArgumentException('Deploy plan TTL must be between 60 and 86400 seconds.');
        }

        $resolvedLock = $lockPath ?? rtrim($appRoot, '/') . '/composer.lock';
        if (!is_file($resolvedLock)) {
            throw new \InvalidArgumentException('Cannot compute lockSha256: composer.lock not found at ' . $resolvedLock);
        }

        $lockSha256 = hash_file('sha256', $resolvedLock);
        if (!\is_string($lockSha256)) {
            throw new \RuntimeException('Failed to hash composer.lock at ' . $resolvedLock);
        }

        $issuedAt = $now ?? time();
        $plan = new DeployPlan(
            profile: $profile,
            target: $target,
            artifactSha256: $artifactSha256,
            lockSha256: $lockSha256,
            issuedAt: $issuedAt,
            expiresAt: $issuedAt + $ttlSeconds,
            plannedSteps: $plannedSteps,
        );

        return [
            'plan' => $plan,
            'template' => $profile->renderTemplate($domain, $appRoot),
            'requiredProbes' => $profile->requiredProbes(),
        ];
    }

    /**
     * Writes `$plan` deterministically to `$path` as pretty JSON for `--plan=<path>` handoff.
     */
    public function savePlan(DeployPlan $plan, string $path): void
    {
        $dir = \dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create plan directory: ' . $dir);
        }

        $json = json_encode($plan->toArray(), \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n";
        if (@file_put_contents($path, $json, \LOCK_EX) !== \strlen($json)) {
            throw new \RuntimeException('Cannot write deploy plan to ' . $path);
        }
    }

    /**
     * Loads and verifies an on-disk deploy plan JSON file, rejecting tampered `planId` values.
     */
    public function loadPlan(string $path): DeployPlan
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException('Deploy plan file not found: ' . $path);
        }

        $raw = @file_get_contents($path);
        if (!\is_string($raw)) {
            throw new \RuntimeException('Cannot read deploy plan file: ' . $path);
        }

        try {
            $decoded = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \InvalidArgumentException('Deploy plan JSON is malformed.', previous: $error);
        }

        if (!\is_array($decoded)) {
            throw new \InvalidArgumentException('Deploy plan JSON must decode to an object.');
        }

        /** @var array<string, mixed> $decoded */
        return DeployPlan::fromArray($decoded);
    }

    /**
     * Applies a saved `--plan=<path>` file against live target context, rolling back automatically on failure.
     *
     * @param list<DeployStepInterface>       $steps
     * @param list<PostRestartProbeInterface> $probes
     */
    public function applyFromFile(
        string $planPath,
        string $target,
        string $artifactSha256,
        string $lockSha256,
        array $steps,
        array $probes,
        ?int $now = null,
    ): VerifiedDeployResult {
        $plan = $this->loadPlan($planPath);
        $orchestrator = new VerifiedDeployOrchestrator($this->frictionLog, $this->logger);

        return $orchestrator->apply($plan, $target, $artifactSha256, $lockSha256, $steps, $probes, $now);
    }

    /**
     * Previews the local-only aggregated friction counts without sending anything over the network.
     */
    public function previewFriction(): AggregatedFrictionExport
    {
        return $this->frictionLog->previewAggregate();
    }

    /**
     * Exports aggregated friction counts strictly upon explicit consent; offline failures never throw.
     *
     * @param callable(AggregatedFrictionExport): void $transport
     */
    public function exportFriction(bool $explicitConsent, callable $transport): ExportOutcome
    {
        return $this->frictionLog->exportAggregate($explicitConsent, $transport);
    }
}
