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
 * Post-restart verification check executed after deployment steps complete (e.g. `BootWitness`,
 * `doctor --ci`, `GET /`, `HEAD /`, synthetic read). Throwing marks the deployment unhealthy and
 * triggers automatic reverse-order rollback.
 */
interface PostRestartProbeInterface
{
    /**
     * Short stable identifier for this verification probe.
     */
    public function name(): string;

    /**
     * Verifies the restarted deployment; MUST throw on any failure.
     */
    public function verify(): void;
}
