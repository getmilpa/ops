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
 * Offline-producible, deterministic deployment plan bound to target environment, build artifact
 * SHA-256, `composer.lock` SHA-256, expiry timestamp, and non-empty ordered step list.
 */
final readonly class DeployPlan
{
    public string $target;
    public string $artifactSha256;
    public string $lockSha256;

    /** @var list<string> */
    public array $plannedSteps;

    public string $planId;

    /**
     * @param DeployProfile $profile        target hosting profile
     * @param string        $target         target environment or host identifier
     * @param string        $artifactSha256 lowercase 64-char SHA-256 of the deployment artifact
     * @param string        $lockSha256     lowercase 64-char SHA-256 of `composer.lock`
     * @param int           $issuedAt       Unix timestamp when the plan was generated
     * @param int           $expiresAt      Unix timestamp after which the plan cannot be applied
     * @param list<string>  $plannedSteps   non-empty ordered step names to execute
     *
     * @throws \InvalidArgumentException when any field or digest fails validation
     */
    public function __construct(
        public DeployProfile $profile,
        string $target,
        string $artifactSha256,
        string $lockSha256,
        public int $issuedAt,
        public int $expiresAt,
        array $plannedSteps,
    ) {
        if (preg_match('/[\x00-\x1f\x7f]/', $target) === 1 || trim($target) === '') {
            throw new \InvalidArgumentException('DeployPlan target must be a non-empty printable identifier.');
        }
        $this->target = trim($target);

        $this->artifactSha256 = self::validateSha256($artifactSha256, 'artifactSha256');
        $this->lockSha256 = self::validateSha256($lockSha256, 'lockSha256');

        if ($issuedAt < 0 || $expiresAt <= $issuedAt) {
            throw new \InvalidArgumentException('DeployPlan expiresAt must be strictly greater than non-negative issuedAt.');
        }

        if ($plannedSteps === []) {
            throw new \InvalidArgumentException('DeployPlan must declare at least one step.');
        }

        $cleanSteps = [];
        foreach ($plannedSteps as $step) {
            if (preg_match('/[\x00-\x1f\x7f]/', $step) === 1 || trim($step) === '') {
                throw new \InvalidArgumentException('DeployPlan step name must be a non-empty printable string.');
            }
            $cleanSteps[] = trim($step);
        }
        $this->plannedSteps = $cleanSteps;

        $canonical = json_encode([
            'profile' => $this->profile->value,
            'target' => $this->target,
            'artifactSha256' => $this->artifactSha256,
            'lockSha256' => $this->lockSha256,
            'issuedAt' => $this->issuedAt,
            'expiresAt' => $this->expiresAt,
            'plannedSteps' => $this->plannedSteps,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);

        $this->planId = hash('sha256', $canonical);
    }

    /**
     * True when `$now` is at or past `$this->expiresAt`.
     */
    public function isExpiredAt(int $now): bool
    {
        return $now >= $this->expiresAt;
    }

    /**
     * True when target, artifact digest, and lockfile digest all match this plan exactly.
     */
    public function matchesContext(string $target, string $artifactSha256, string $lockSha256): bool
    {
        return hash_equals($this->target, trim($target))
            && hash_equals($this->artifactSha256, strtolower(trim($artifactSha256)))
            && hash_equals($this->lockSha256, strtolower(trim($lockSha256)));
    }

    /**
     * Serializes the plan to a deterministic JSON-compatible array for `--plan=...` handoff.
     *
     * @return array{planId: string, profile: string, target: string, artifactSha256: string, lockSha256: string, issuedAt: int, expiresAt: int, plannedSteps: list<string>}
     */
    public function toArray(): array
    {
        return [
            'planId' => $this->planId,
            'profile' => $this->profile->value,
            'target' => $this->target,
            'artifactSha256' => $this->artifactSha256,
            'lockSha256' => $this->lockSha256,
            'issuedAt' => $this->issuedAt,
            'expiresAt' => $this->expiresAt,
            'plannedSteps' => $this->plannedSteps,
        ];
    }

    /**
     * Rehydrates a {@see self} from decoded JSON and verifies that `planId` was not tampered with.
     *
     * @param array<string, mixed> $data
     *
     * @throws \InvalidArgumentException when required fields are missing or `planId` mismatches
     */
    public static function fromArray(array $data): self
    {
        $profileRaw = $data['profile'] ?? null;
        if (!\is_string($profileRaw)) {
            throw new \InvalidArgumentException('DeployPlan JSON requires a string profile.');
        }

        $profile = DeployProfile::tryFrom($profileRaw);
        if ($profile === null) {
            throw new \InvalidArgumentException('Unknown DeployProfile: ' . $profileRaw);
        }

        $target = $data['target'] ?? null;
        $artifact = $data['artifactSha256'] ?? null;
        $lock = $data['lockSha256'] ?? null;
        $issuedAt = $data['issuedAt'] ?? null;
        $expiresAt = $data['expiresAt'] ?? null;
        $steps = $data['plannedSteps'] ?? null;

        if (
            !\is_string($target)
            || !\is_string($artifact)
            || !\is_string($lock)
            || !\is_int($issuedAt)
            || !\is_int($expiresAt)
            || !\is_array($steps)
        ) {
            throw new \InvalidArgumentException('DeployPlan JSON is missing required fields or carries wrong types.');
        }

        $stepNames = [];
        foreach ($steps as $step) {
            if (!\is_string($step)) {
                throw new \InvalidArgumentException('DeployPlan plannedSteps entries must be strings.');
            }
            $stepNames[] = $step;
        }

        $plan = new self($profile, $target, $artifact, $lock, $issuedAt, $expiresAt, $stepNames);

        if (isset($data['planId']) && (!\is_string($data['planId']) || !hash_equals($plan->planId, $data['planId']))) {
            throw new \InvalidArgumentException('DeployPlan planId does not match plan contents.');
        }

        return $plan;
    }

    private static function validateSha256(string $digest, string $label): string
    {
        $lower = strtolower(trim($digest));
        if (preg_match('/^[0-9a-f]{64}$/', $lower) !== 1) {
            throw new \InvalidArgumentException(\sprintf('DeployPlan %s must be a 64-character hex SHA-256 digest.', $label));
        }

        return $lower;
    }
}
