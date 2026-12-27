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
 * A {@see DeployStepInterface} that knows how to revert its own side effects when a later step or
 * post-restart probe fails.
 */
interface RollbackableStepInterface extends DeployStepInterface
{
    /**
     * Reverts the change performed by {@see DeployStepInterface::run()}.
     */
    public function rollback(): void;
}
