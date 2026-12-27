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

namespace Milpa\Ops\Telemetry;

/**
 * Closed-list taxonomy of deployment and onboarding friction codes.
 *
 * Only values in this enum may enter {@see LocalFrictionLog} or {@see AggregatedFrictionExport}:
 * free-form text, file paths, IP addresses, usernames, hostnames, and secrets are structurally
 * unrepresentable.
 */
enum FrictionCode: string
{
    case MissingPhpExtension = 'missing_php_extension';
    case SandboxUnavailable = 'sandbox_unavailable';
    case PlanExpired = 'plan_expired';
    case PlanContextMismatch = 'plan_context_mismatch';
    case StepFailed = 'step_failed';
    case PostRestartProbeFailed = 'post_restart_probe_failed';
    case RollbackTriggered = 'rollback_triggered';
    case RollbackFailed = 'rollback_failed';
    case SigningKeyMissing = 'signing_key_missing';
    case DoctorCheckFailed = 'doctor_check_failed';
}
