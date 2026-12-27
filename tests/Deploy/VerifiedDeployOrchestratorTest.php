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

namespace Milpa\Ops\Tests\Deploy;

use Milpa\Ops\Deploy\DeployPlan;
use Milpa\Ops\Deploy\DeployProfile;
use Milpa\Ops\Deploy\DeployReport;
use Milpa\Ops\Deploy\DeployStepInterface;
use Milpa\Ops\Deploy\PostRestartProbeInterface;
use Milpa\Ops\Deploy\RollbackableStepInterface;
use Milpa\Ops\Deploy\VerifiedDeployOrchestrator;
use Milpa\Ops\Telemetry\LocalFrictionLog;
use PHPUnit\Framework\TestCase;

final class VerifiedDeployOrchestratorTest extends TestCase
{
    private const string ARTIFACT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string LOCK = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/milpa-ops-deploy-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->tmpDir . '/friction.jsonl');
        @rmdir($this->tmpDir);
    }

    public function testEmptyDeployReportIsNeverHealthy(): void
    {
        self::assertTrue((new DeployReport([]))->hasFindings());
    }

    public function testDeployProfilesDescribeProbesAndRenderTemplatesSafely(): void
    {
        foreach (DeployProfile::cases() as $profile) {
            self::assertNotSame('', $profile->description());
            self::assertContains('boot_witness', $profile->requiredProbes());
            self::assertContains('http_head', $profile->requiredProbes());
            $rendered = $profile->renderTemplate('app.example.org', '/srv/milpa-app/');
            self::assertStringContainsString('app.example.org', $rendered);
            self::assertStringContainsString('/srv/milpa-app', $rendered);
        }

        self::assertContains('canary_drain', DeployProfile::DedicatedCanary->requiredProbes());

        try {
            DeployProfile::VpsCaddy->renderTemplate("bad host\n", '/srv/app');
            self::fail('Expected invalid domain to throw.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            DeployProfile::VpsCaddy->renderTemplate('app.example.org', 'relative/path');
            self::fail('Expected relative appRoot to throw.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testDeployPlanRoundTripExpiryContextBindingAndValidation(): void
    {
        $plan = new DeployPlan(
            profile: DeployProfile::StudentFreeOci,
            target: 'oci-free-1',
            artifactSha256: self::ARTIFACT,
            lockSha256: self::LOCK,
            issuedAt: 1700000000,
            expiresAt: 1700003600,
            plannedSteps: ['upload', 'switch', 'restart'],
        );

        self::assertFalse($plan->isExpiredAt(1700003599));
        self::assertTrue($plan->isExpiredAt(1700003600));
        self::assertTrue($plan->matchesContext('oci-free-1', self::ARTIFACT, self::LOCK));
        self::assertFalse($plan->matchesContext('other-host', self::ARTIFACT, self::LOCK));
        self::assertFalse($plan->matchesContext('oci-free-1', str_repeat('c', 64), self::LOCK));
        self::assertFalse($plan->matchesContext('oci-free-1', self::ARTIFACT, str_repeat('d', 64)));

        $serialized = $plan->toArray();
        $rehydrated = DeployPlan::fromArray($serialized);
        self::assertSame($plan->planId, $rehydrated->planId);

        $tampered = $serialized;
        $tampered['planId'] = str_repeat('0', 64);
        try {
            DeployPlan::fromArray($tampered);
            self::fail('Expected tampered planId to throw.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $invalidPlans = [
            static fn () => new DeployPlan(DeployProfile::VpsCaddy, '', self::ARTIFACT, self::LOCK, 1, 2, ['a']),
            static fn () => new DeployPlan(DeployProfile::VpsCaddy, 'h', 'short', self::LOCK, 1, 2, ['a']),
            static fn () => new DeployPlan(DeployProfile::VpsCaddy, 'h', self::ARTIFACT, 'bad', 1, 2, ['a']),
            static fn () => new DeployPlan(DeployProfile::VpsCaddy, 'h', self::ARTIFACT, self::LOCK, 10, 10, ['a']),
            static fn () => new DeployPlan(DeployProfile::VpsCaddy, 'h', self::ARTIFACT, self::LOCK, 1, 2, []),
            static fn () => new DeployPlan(DeployProfile::VpsCaddy, 'h', self::ARTIFACT, self::LOCK, 1, 2, ['']),
            static fn () => DeployPlan::fromArray(['profile' => 123]),
            static fn () => DeployPlan::fromArray(['profile' => 'unknown-tier']),
            static fn () => DeployPlan::fromArray(['profile' => 'vps-caddy']),
            static fn () => DeployPlan::fromArray([
                'profile' => 'vps-caddy',
                'target' => 'h',
                'artifactSha256' => self::ARTIFACT,
                'lockSha256' => self::LOCK,
                'issuedAt' => 1,
                'expiresAt' => 2,
                'plannedSteps' => [123],
            ]),
        ];

        foreach ($invalidPlans as $index => $call) {
            try {
                $call();
                self::fail('Expected InvalidArgumentException for invalid plan #' . $index);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOrchestratorAppliesAndVerifiesHealthyRelease(): void
    {
        $log = new LocalFrictionLog($this->tmpDir . '/friction.jsonl');
        $orchestrator = new VerifiedDeployOrchestrator($log);
        $plan = new DeployPlan(
            DeployProfile::VpsCaddy,
            'vps-1',
            self::ARTIFACT,
            self::LOCK,
            1700000000,
            1700003600,
            ['upload', 'switch', 'restart'],
        );

        $trace = [];
        $result = $orchestrator->apply(
            $plan,
            'vps-1',
            self::ARTIFACT,
            self::LOCK,
            [
                $this->rollbackable('upload', $trace),
                $this->rollbackable('switch', $trace),
                $this->plainStep('restart', $trace),
            ],
            [
                $this->probe('boot_witness', $trace),
                $this->probe('doctor_ci', $trace),
                $this->probe('http_get', $trace),
                $this->probe('http_head', $trace),
                $this->probe('synthetic_read', $trace),
            ],
            1700000100,
        );

        self::assertTrue($result->ok);
        self::assertFalse($result->hasFindings());
        self::assertSame([], $result->rolledBackSteps);
        self::assertSame(['run:upload', 'run:switch', 'run:restart', 'probe:boot_witness', 'probe:doctor_ci', 'probe:http_get', 'probe:http_head', 'probe:synthetic_read'], $trace);
        self::assertSame($plan->planId, $result->toArray()['planId']);
        self::assertSame(0, $log->previewAggregate()->totalEvents);
    }

    public function testOrchestratorRefusesExpiredMismatchedAndUnprobedPlansBeforeRunningSteps(): void
    {
        $log = new LocalFrictionLog($this->tmpDir . '/friction.jsonl');
        $orchestrator = new VerifiedDeployOrchestrator($log);
        $plan = new DeployPlan(DeployProfile::StudentFreeOci, 'oci-1', self::ARTIFACT, self::LOCK, 100, 200, ['upload']);

        $trace = [];
        $steps = [$this->rollbackable('upload', $trace)];
        $probes = [$this->probe('boot_witness', $trace)];

        $expired = $orchestrator->apply($plan, 'oci-1', self::ARTIFACT, self::LOCK, $steps, $probes, 200);
        self::assertFalse($expired->ok);
        self::assertSame('plan_expired', $expired->refusalReason);

        $mismatch = $orchestrator->apply($plan, 'oci-1', self::ARTIFACT, str_repeat('e', 64), $steps, $probes, 150);
        self::assertFalse($mismatch->ok);
        self::assertSame('plan_context_mismatch', $mismatch->refusalReason);

        $wrongSteps = $orchestrator->apply($plan, 'oci-1', self::ARTIFACT, self::LOCK, [$this->plainStep('other', $trace)], $probes, 150);
        self::assertFalse($wrongSteps->ok);
        self::assertSame('plan_steps_mismatch', $wrongSteps->refusalReason);

        $noProbes = $orchestrator->apply($plan, 'oci-1', self::ARTIFACT, self::LOCK, $steps, [], 150);
        self::assertFalse($noProbes->ok);
        self::assertSame('missing_post_restart_probes', $noProbes->refusalReason);

        self::assertSame([], $trace, 'Zero steps or probes may run when pre-flight fails.');
        self::assertSame(['plan_context_mismatch' => 1, 'plan_expired' => 1], $log->previewAggregate()->codeCounts);
    }

    public function testOrchestratorRollsBackInReverseOrderOnStepOrPostRestartProbeFailure(): void
    {
        $log = new LocalFrictionLog($this->tmpDir . '/friction.jsonl');
        $orchestrator = new VerifiedDeployOrchestrator($log);
        $plan = new DeployPlan(
            DeployProfile::DedicatedCanary,
            'ded-1',
            self::ARTIFACT,
            self::LOCK,
            1700000000,
            1700003600,
            ['prepare', 'switch', 'restart'],
        );

        // 1. Mid-deploy step failure rolls back completed steps in reverse order
        $trace1 = [];
        $res1 = $orchestrator->apply(
            $plan,
            'ded-1',
            self::ARTIFACT,
            self::LOCK,
            [
                $this->rollbackable('prepare', $trace1),
                $this->rollbackable('switch', $trace1),
                $this->plainStep('restart', $trace1, new \RuntimeException('worker crash')),
            ],
            [$this->probe('boot_witness', $trace1)],
            1700000100,
        );
        self::assertFalse($res1->ok);
        self::assertTrue($res1->hasFindings());
        self::assertSame(['switch', 'prepare'], $res1->rolledBackSteps);
        self::assertSame(['run:prepare', 'run:switch', 'run:restart', 'rollback:switch', 'rollback:prepare'], $trace1);

        // 2. Post-restart probe failure triggers reverse rollback and records rollback errors
        $trace2 = [];
        $res2 = $orchestrator->apply(
            $plan,
            'ded-1',
            self::ARTIFACT,
            self::LOCK,
            [
                $this->rollbackable('prepare', $trace2, rollbackThrows: new \RuntimeException('cleanup locked')),
                $this->rollbackable('switch', $trace2),
                $this->plainStep('restart', $trace2),
            ],
            [
                $this->probe('boot_witness', $trace2),
                $this->probe('http_get', $trace2, new \RuntimeException('GET / returned 500')),
            ],
            1700000200,
        );
        self::assertFalse($res2->ok);
        self::assertSame(['switch'], $res2->rolledBackSteps);
        self::assertSame(['prepare' => 'cleanup locked'], $res2->rollbackErrors);
        self::assertSame(
            ['run:prepare', 'run:switch', 'run:restart', 'probe:boot_witness', 'probe:http_get', 'rollback:switch', 'rollback:prepare'],
            $trace2,
        );

        // 3. Failure on first non-rollbackable step completes cleanly with empty rollback list
        $trace3 = [];
        $res3 = $orchestrator->apply(
            new DeployPlan(DeployProfile::VpsCaddy, 'vps-1', self::ARTIFACT, self::LOCK, 1, 100, ['only']),
            'vps-1',
            self::ARTIFACT,
            self::LOCK,
            [$this->plainStep('only', $trace3, new \RuntimeException('boom'))],
            [$this->probe('http_get', $trace3)],
            10,
        );
        self::assertFalse($res3->ok);
        self::assertSame([], $res3->rolledBackSteps);
    }

    /** @param list<string> $trace */
    private function plainStep(string $name, array &$trace, ?\Throwable $throws = null): DeployStepInterface
    {
        return new class ($name, $trace, $throws) implements DeployStepInterface {
            /** @param list<string> $trace */
            public function __construct(
                private string $name,
                private array &$trace,
                private ?\Throwable $throws,
            ) {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function run(): void
            {
                $this->trace[] = 'run:' . $this->name;
                if ($this->throws !== null) {
                    throw $this->throws;
                }
            }
        };
    }

    /** @param list<string> $trace */
    private function rollbackable(string $name, array &$trace, ?\Throwable $rollbackThrows = null): RollbackableStepInterface
    {
        return new class ($name, $trace, $rollbackThrows) implements RollbackableStepInterface {
            /** @param list<string> $trace */
            public function __construct(
                private string $name,
                private array &$trace,
                private ?\Throwable $rollbackThrows,
            ) {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function run(): void
            {
                $this->trace[] = 'run:' . $this->name;
            }

            public function rollback(): void
            {
                $this->trace[] = 'rollback:' . $this->name;
                if ($this->rollbackThrows !== null) {
                    throw $this->rollbackThrows;
                }
            }
        };
    }

    /** @param list<string> $trace */
    private function probe(string $name, array &$trace, ?\Throwable $throws = null): PostRestartProbeInterface
    {
        return new class ($name, $trace, $throws) implements PostRestartProbeInterface {
            /** @param list<string> $trace */
            public function __construct(
                private string $name,
                private array &$trace,
                private ?\Throwable $throws,
            ) {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function verify(): void
            {
                $this->trace[] = 'probe:' . $this->name;
                if ($this->throws !== null) {
                    throw $this->throws;
                }
            }
        };
    }
}
