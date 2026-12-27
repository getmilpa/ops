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

use Milpa\Ops\Support\ReportInterface;

/**
 * Complete audit outcome of a verified deployment attempt, including step results, post-restart
 * probe outcomes, reverse-order rollback trace, and any pre-flight refusal reason.
 */
final readonly class VerifiedDeployResult implements ReportInterface
{
    /**
     * @param bool                  $ok              true only when pre-flight, all steps, and all post-restart probes passed
     * @param string                $planId          identifier of the evaluated {@see DeployPlan}
     * @param list<StepResult>      $steps           executed deploy step results
     * @param list<StepResult>      $probes          executed post-restart probe results
     * @param list<string>          $rolledBackSteps names of steps successfully rolled back in reverse order
     * @param array<string, string> $rollbackErrors  step name => error message if any rollback threw
     * @param string|null           $refusalReason   pre-flight refusal code when execution did not start
     */
    public function __construct(
        public bool $ok,
        public string $planId,
        public array $steps = [],
        public array $probes = [],
        public array $rolledBackSteps = [],
        public array $rollbackErrors = [],
        public ?string $refusalReason = null,
    ) {
    }

    /**
     * True whenever the deployment did not complete cleanly.
     */
    public function hasFindings(): bool
    {
        return !$this->ok;
    }

    /**
     * Structured JSON-serializable report of the deployment outcome.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'planId' => $this->planId,
            'refusalReason' => $this->refusalReason,
            'steps' => array_map(static fn (StepResult $r): array => $r->toArray(), $this->steps),
            'probes' => array_map(static fn (StepResult $r): array => $r->toArray(), $this->probes),
            'rolledBackSteps' => $this->rolledBackSteps,
            'rollbackErrors' => $this->rollbackErrors,
        ];
    }
}
