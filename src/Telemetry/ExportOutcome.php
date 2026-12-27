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
 * Non-blocking result of attempting an opt-in institutional telemetry export.
 */
final readonly class ExportOutcome
{
    public function __construct(
        public bool $sent,
        public AggregatedFrictionExport $payload,
        public ?string $reason = null,
    ) {
    }
}
