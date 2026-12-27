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

use Milpa\Ops\Deploy\DeployBridge;
use Milpa\Ops\Deploy\DeployProfile;
use Milpa\Ops\Deploy\HttpPostRestartProbe;
use Milpa\Ops\Deploy\ProcessPostRestartProbe;
use Milpa\Ops\Deploy\SymlinkReleaseStep;
use Milpa\Ops\Telemetry\AggregatedFrictionExport;
use Milpa\Ops\Telemetry\LocalFrictionLog;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end tests for DeployBridge, HttpPostRestartProbe, ProcessPostRestartProbe, and SymlinkReleaseStep
 * covering ADR 0675 Decision #9 (`deploy-bridge-local-optin`) and Control #5.
 */
final class DeployBridgeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-deploy-bridge-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/releases/r1', 0o775, true);
        mkdir($this->root . '/releases/r2', 0o775, true);
        file_put_contents($this->root . '/composer.lock', '{"content-hash":"abc123"}');
        symlink($this->root . '/releases/r1', $this->root . '/current');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testOfflinePlanSaveLoadAndSuccessfulVerifiedApplySwitchesSymlink(): void
    {
        $log = new LocalFrictionLog($this->root . '/var/friction.jsonl');
        $bridge = new DeployBridge($log);
        $artifactSha = str_repeat('a', 64);

        $planned = $bridge->plan(
            profile: DeployProfile::StudentFreeOci,
            target: 'oci-free-1',
            appRoot: $this->root,
            domain: 'student.milpa.test',
            artifactSha256: $artifactSha,
            ttlSeconds: 600,
            now: 1_700_000_000,
        );

        self::assertStringContainsString('student.milpa.test', $planned['template']);
        self::assertContains('http_head', $planned['requiredProbes']);

        $planFile = $this->root . '/var/plan.json';
        $bridge->savePlan($planned['plan'], $planFile);
        $reloaded = $bridge->loadPlan($planFile);
        self::assertSame($planned['plan']->planId, $reloaded->planId);

        $httpProbe = new HttpPostRestartProbe(
            baseUrl: 'http://127.0.0.1:8080',
            path: '/',
            syntheticPath: '/health',
            expectedContains: 'ok',
            request: static fn (string $method, string $url): array => match (true) {
                $method === 'HEAD' => ['status' => 200, 'body' => ''],
                str_ends_with($url, '/health') => ['status' => 200, 'body' => '{"status":"ok"}'],
                default => ['status' => 200, 'body' => '<h1>Milpa</h1>'],
            },
        );
        $procProbe = new ProcessPostRestartProbe('doctor_ci', [\PHP_BINARY, '-r', 'exit(0);'], $this->root);

        $result = $bridge->applyFromFile(
            planPath: $planFile,
            target: 'oci-free-1',
            artifactSha256: $artifactSha,
            lockSha256: $planned['plan']->lockSha256,
            steps: [new SymlinkReleaseStep($this->root . '/current', $this->root . '/releases/r2')],
            probes: [$procProbe, $httpProbe],
            now: 1_700_000_100,
        );

        self::assertTrue($result->ok);
        self::assertSame($this->root . '/releases/r2', readlink($this->root . '/current'));
        self::assertSame(0, $bridge->previewFriction()->totalEvents);
    }

    public function testFailedPostRestartProbeRollsBackSymlinkAndOfflineTelemetryNeverBlocks(): void
    {
        $log = new LocalFrictionLog($this->root . '/var/friction.jsonl');
        $bridge = new DeployBridge($log);
        $artifactSha = str_repeat('b', 64);

        $planned = $bridge->plan(
            profile: DeployProfile::VpsCaddy,
            target: 'vps-prod',
            appRoot: $this->root,
            domain: 'app.milpa.test',
            artifactSha256: $artifactSha,
            now: 1_700_000_000,
        );
        $planFile = $this->root . '/var/plan.json';
        $bridge->savePlan($planned['plan'], $planFile);

        // Negative control: HEAD returns 405 -> probe fails -> symlink MUST roll back to r1!
        $failingHead = new HttpPostRestartProbe(
            baseUrl: 'http://127.0.0.1:8080',
            request: static fn (string $method): array => $method === 'HEAD'
                ? ['status' => 405, 'body' => '']
                : ['status' => 200, 'body' => 'ok'],
        );

        $result = $bridge->applyFromFile(
            planPath: $planFile,
            target: 'vps-prod',
            artifactSha256: $artifactSha,
            lockSha256: $planned['plan']->lockSha256,
            steps: [new SymlinkReleaseStep($this->root . '/current', $this->root . '/releases/r2')],
            probes: [$failingHead],
            now: 1_700_000_050,
        );

        self::assertFalse($result->ok);
        self::assertSame(['switch_current_symlink'], $result->rolledBackSteps);
        self::assertSame($this->root . '/releases/r1', readlink($this->root . '/current'));

        // Local friction captured closed-list counts; export without consent is refused,
        // and offline network failure returns non-throwing ExportOutcome.
        $preview = $bridge->previewFriction();
        self::assertSame(2, $preview->totalEvents);
        self::assertSame(1, $preview->codeCounts['post_restart_probe_failed'] ?? 0);
        self::assertSame(1, $preview->codeCounts['rollback_triggered'] ?? 0);

        $denied = $bridge->exportFriction(false, static function (AggregatedFrictionExport $e): void {
            throw new \LogicException('Must not invoke transport without consent');
        });
        self::assertFalse($denied->sent);
        self::assertSame('consent_required', $denied->reason);

        $offline = $bridge->exportFriction(true, static function (AggregatedFrictionExport $e): void {
            throw new \RuntimeException('Network unreachable');
        });
        self::assertFalse($offline->sent);
        self::assertStringContainsString('transport_failed', (string) $offline->reason);
    }

    public function testTamperedPlanAndFailingProcessAndHeadBodyRefuseCleanly(): void
    {
        $log = new LocalFrictionLog($this->root . '/var/friction.jsonl');
        $bridge = new DeployBridge($log);
        $planned = $bridge->plan(
            profile: DeployProfile::DedicatedCanary,
            target: 'canary-1',
            appRoot: $this->root,
            domain: 'canary.milpa.test',
            artifactSha256: str_repeat('c', 64),
            now: 1_700_000_000,
        );
        $planFile = $this->root . '/var/plan.json';
        mkdir(\dirname($planFile), 0o775, true);
        $data = $planned['plan']->toArray();
        $data['target'] = 'tampered-host';
        file_put_contents($planFile, json_encode($data, \JSON_THROW_ON_ERROR));

        $planError = null;
        try {
            $bridge->loadPlan($planFile);
        } catch (\InvalidArgumentException $e) {
            $planError = $e;
        }
        self::assertInstanceOf(\InvalidArgumentException::class, $planError);
        self::assertStringContainsString('planId', $planError->getMessage());

        // Non-empty HEAD body refused.
        $badHeadBody = new HttpPostRestartProbe(
            baseUrl: 'http://127.0.0.1:8080',
            request: static fn (string $method): array => ['status' => 200, 'body' => 'non-empty'],
        );
        $headError = null;
        try {
            $badHeadBody->verify();
        } catch (\RuntimeException $e) {
            $headError = $e;
        }
        self::assertInstanceOf(\RuntimeException::class, $headError);
        self::assertStringContainsString('non-empty body', $headError->getMessage());

        // Failing process probe (exit 1) refused.
        $badProc = new ProcessPostRestartProbe('doctor_ci', [\PHP_BINARY, '-r', 'fwrite(STDERR, "broken boot"); exit(1);'], $this->root);
        $procError = null;
        try {
            $badProc->verify();
        } catch (\RuntimeException $e) {
            $procError = $e;
        }
        self::assertInstanceOf(\RuntimeException::class, $procError);
        self::assertStringContainsString('broken boot', $procError->getMessage());
    }

    public function testValidationAndEdgeBranchesAcrossProbesSymlinkAndBridge(): void
    {
        // HttpPostRestartProbe constructor and GET/synthetic error branches.
        foreach ([
            static fn () => new HttpPostRestartProbe('ftp://invalid'),
            static fn () => new HttpPostRestartProbe('http://127.0.0.1:8080', timeoutSeconds: 0),
            fn () => new ProcessPostRestartProbe('', ['php'], $this->root),
            fn () => new ProcessPostRestartProbe('p', [], $this->root),
            fn () => new ProcessPostRestartProbe('p', ['php'], $this->root . '/missing-dir'),
            fn () => new SymlinkReleaseStep('', $this->root . '/releases/r1'),
        ] as $invalid) {
            $caught = null;
            try {
                $invalid();
            } catch (\InvalidArgumentException $e) {
                $caught = $e;
            }
            self::assertInstanceOf(\InvalidArgumentException::class, $caught);
        }

        // GET failure, synthetic status failure, synthetic marker failure, and GET marker failure.
        foreach ([
            new HttpPostRestartProbe('http://127.0.0.1:8080', request: static fn (): array => ['status' => 500, 'body' => '']),
            new HttpPostRestartProbe('http://127.0.0.1:8080', syntheticPath: '/check', request: static fn (string $m, string $u): array => str_ends_with($u, '/check') ? ['status' => 503, 'body' => ''] : ['status' => 200, 'body' => '']),
            new HttpPostRestartProbe('http://127.0.0.1:8080', syntheticPath: '/check', expectedContains: 'EXPECTED', request: static fn (string $m, string $u): array => str_ends_with($u, '/check') ? ['status' => 200, 'body' => 'nope'] : ['status' => 200, 'body' => '']),
            new HttpPostRestartProbe('http://127.0.0.1:8080', expectedContains: 'EXPECTED', request: static fn (string $m): array => $m === 'HEAD' ? ['status' => 200, 'body' => ''] : ['status' => 200, 'body' => 'wrong']),
        ] as $failingProbe) {
            $caught = null;
            try {
                $failingProbe->verify();
            } catch (\RuntimeException $e) {
                $caught = $e;
            }
            self::assertInstanceOf(\RuntimeException::class, $caught);
        }

        // SymlinkReleaseStep: fresh link creation + rollback removes link; non-symlink path and missing target fail.
        $freshLink = $this->root . '/fresh-current';
        $step = new SymlinkReleaseStep($freshLink, $this->root . '/releases/r2');
        $step->run();
        self::assertSame($this->root . '/releases/r2', readlink($freshLink));
        $step->rollback();
        self::assertFalse(is_link($freshLink));

        $regularFile = $this->root . '/regular-file';
        file_put_contents($regularFile, 'not a symlink');
        foreach ([
            new SymlinkReleaseStep($this->root . '/x', $this->root . '/missing-release'),
            new SymlinkReleaseStep($regularFile, $this->root . '/releases/r1'),
        ] as $badStep) {
            $caught = null;
            try {
                $badStep->run();
            } catch (\RuntimeException $e) {
                $caught = $e;
            }
            self::assertInstanceOf(\RuntimeException::class, $caught);
        }

        // DeployBridge validation branches: TTL bounds, missing lockfile, missing/malformed/non-array plan JSON.
        $bridge = new DeployBridge(new LocalFrictionLog($this->root . '/var/friction.jsonl'));
        $malformed = $this->root . '/bad.json';
        $scalar = $this->root . '/scalar.json';
        file_put_contents($malformed, '{invalid');
        file_put_contents($scalar, '"just-a-string"');
        foreach ([
            fn () => $bridge->plan(DeployProfile::VpsCaddy, 't', $this->root, 'a.example', str_repeat('a', 64), ttlSeconds: 10),
            fn () => $bridge->plan(DeployProfile::VpsCaddy, 't', $this->root, 'a.example', str_repeat('a', 64), lockPath: $this->root . '/no.lock'),
            fn () => $bridge->loadPlan($this->root . '/missing-plan.json'),
            static fn () => $bridge->loadPlan($malformed),
            static fn () => $bridge->loadPlan($scalar),
        ] as $badCall) {
            $caught = null;
            try {
                $badCall();
            } catch (\InvalidArgumentException $e) {
                $caught = $e;
            }
            self::assertInstanceOf(\InvalidArgumentException::class, $caught);
        }
    }
}
