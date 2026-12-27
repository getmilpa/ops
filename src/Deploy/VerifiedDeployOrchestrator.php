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

use Milpa\Ops\Telemetry\FrictionCode;
use Milpa\Ops\Telemetry\LocalFrictionLog;
use Psr\Log\LoggerInterface;

/**
 * Verified deployment orchestrator enforcing plan expiry, context binding (target + artifact SHA-256
 * + `composer.lock` SHA-256), step-list parity, post-restart verification probes, automatic
 * reverse-order rollback on any step or probe failure, and non-blocking local friction recording.
 */
final class VerifiedDeployOrchestrator
{
    public function __construct(
        private readonly ?LocalFrictionLog $frictionLog = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Applies `$plan` against the live context (`$target`, `$artifactSha256`, `$lockSha256`) and
     * verifies the restarted release through `$probes`.
     *
     * @param list<DeployStepInterface>       $steps  concrete step implementations matching `$plan->plannedSteps`
     * @param list<PostRestartProbeInterface> $probes non-empty post-restart verification probes (e.g. `BootWitness`, `doctor --ci`, GET/HEAD)
     */
    public function apply(
        DeployPlan $plan,
        string $target,
        string $artifactSha256,
        string $lockSha256,
        array $steps,
        array $probes,
        ?int $now = null,
    ): VerifiedDeployResult {
        $moment = $now ?? time();

        if ($plan->isExpiredAt($moment)) {
            $this->recordFriction(FrictionCode::PlanExpired, $plan->profile, $moment);

            return new VerifiedDeployResult(
                ok: false,
                planId: $plan->planId,
                refusalReason: 'plan_expired',
            );
        }

        if (!$plan->matchesContext($target, $artifactSha256, $lockSha256)) {
            $this->recordFriction(FrictionCode::PlanContextMismatch, $plan->profile, $moment);

            return new VerifiedDeployResult(
                ok: false,
                planId: $plan->planId,
                refusalReason: 'plan_context_mismatch',
            );
        }

        $actualStepNames = array_map(static fn (DeployStepInterface $s): string => $s->name(), $steps);
        if ($actualStepNames !== $plan->plannedSteps) {
            return new VerifiedDeployResult(
                ok: false,
                planId: $plan->planId,
                refusalReason: 'plan_steps_mismatch',
            );
        }

        if ($probes === []) {
            return new VerifiedDeployResult(
                ok: false,
                planId: $plan->planId,
                refusalReason: 'missing_post_restart_probes',
            );
        }

        $stepResults = [];
        /** @var list<RollbackableStepInterface> $completedRollbackable */
        $completedRollbackable = [];

        foreach ($steps as $step) {
            try {
                $step->run();
                $stepResults[] = new StepResult($step->name(), true, null);
                if ($step instanceof RollbackableStepInterface) {
                    $completedRollbackable[] = $step;
                }
            } catch (\Throwable $error) {
                $this->logger?->error('verified deploy step failed', ['step' => $step->name(), 'exception' => $error]);
                $stepResults[] = new StepResult($step->name(), false, $error->getMessage());
                $this->recordFriction(FrictionCode::StepFailed, $plan->profile, $moment);

                [$rolledBack, $rollbackErrors] = $this->rollback($completedRollbackable, $plan->profile, $moment);

                return new VerifiedDeployResult(
                    ok: false,
                    planId: $plan->planId,
                    steps: $stepResults,
                    rolledBackSteps: $rolledBack,
                    rollbackErrors: $rollbackErrors,
                );
            }
        }

        $probeResults = [];
        foreach ($probes as $probe) {
            try {
                $probe->verify();
                $probeResults[] = new StepResult($probe->name(), true, null);
            } catch (\Throwable $error) {
                $this->logger?->error('post-restart probe failed', ['probe' => $probe->name(), 'exception' => $error]);
                $probeResults[] = new StepResult($probe->name(), false, $error->getMessage());
                $this->recordFriction(FrictionCode::PostRestartProbeFailed, $plan->profile, $moment);

                [$rolledBack, $rollbackErrors] = $this->rollback($completedRollbackable, $plan->profile, $moment);

                return new VerifiedDeployResult(
                    ok: false,
                    planId: $plan->planId,
                    steps: $stepResults,
                    probes: $probeResults,
                    rolledBackSteps: $rolledBack,
                    rollbackErrors: $rollbackErrors,
                );
            }
        }

        return new VerifiedDeployResult(
            ok: true,
            planId: $plan->planId,
            steps: $stepResults,
            probes: $probeResults,
        );
    }

    /**
     * Reverts completed rollbackable steps in strict reverse execution order.
     *
     * @param list<RollbackableStepInterface> $completed
     *
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private function rollback(array $completed, DeployProfile $profile, int $moment): array
    {
        if ($completed === []) {
            return [[], []];
        }

        $this->recordFriction(FrictionCode::RollbackTriggered, $profile, $moment);
        $rolledBack = [];
        $errors = [];

        foreach (array_reverse($completed) as $step) {
            try {
                $step->rollback();
                $rolledBack[] = $step->name();
            } catch (\Throwable $error) {
                $errors[$step->name()] = $error->getMessage();
                $this->recordFriction(FrictionCode::RollbackFailed, $profile, $moment);
            }
        }

        return [$rolledBack, $errors];
    }

    private function recordFriction(FrictionCode $code, DeployProfile $profile, int $moment): void
    {
        $this->frictionLog?->record($code, $profile, $moment);
    }
}
