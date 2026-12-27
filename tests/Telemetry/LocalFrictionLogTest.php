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

namespace Milpa\Ops\Tests\Telemetry;

use Milpa\Ops\Deploy\DeployProfile;
use Milpa\Ops\Telemetry\AggregatedFrictionExport;
use Milpa\Ops\Telemetry\FrictionCode;
use Milpa\Ops\Telemetry\LocalFrictionLog;
use PHPUnit\Framework\TestCase;

final class LocalFrictionLogTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/milpa-friction-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    public function testLocalRecordingAggregatesClosedListCountsWithoutPiiAndRequiresConsentToExport(): void
    {
        $path = $this->tmpDir . '/nested/friction.jsonl';
        $log = new LocalFrictionLog($path);

        // Empty log preview + export
        self::assertSame(0, $log->previewAggregate()->totalEvents);
        $emptyExport = $log->exportAggregate(true, static function (): void {
            self::fail('Transport must not run when there are zero events.');
        });
        self::assertFalse($emptyExport->sent);
        self::assertSame('no_events', $emptyExport->reason);

        self::assertTrue($log->record(FrictionCode::MissingPhpExtension, DeployProfile::StudentFreeOci, strtotime('2026-12-26 10:00:00 UTC')));
        self::assertTrue($log->record(FrictionCode::MissingPhpExtension, DeployProfile::StudentFreeOci, strtotime('2026-12-27 12:00:00 UTC')));
        self::assertTrue($log->record(FrictionCode::PostRestartProbeFailed, DeployProfile::VpsCaddy, strtotime('2026-12-27 14:00:00 UTC')));

        // Inject corrupted and non-closed-list lines to ensure strict closed-list filtering
        file_put_contents(
            $path,
            "not-json\n{\"code\":\"free_form_secret\",\"profile\":\"vps-caddy\",\"date\":\"2026-12-27\"}\n",
            \FILE_APPEND,
        );

        $preview = $log->previewAggregate();
        self::assertSame(AggregatedFrictionExport::SCHEMA, $preview->toArray()['schema']);
        self::assertSame(3, $preview->totalEvents);
        self::assertSame('2026-12-26', $preview->fromDate);
        self::assertSame('2026-12-27', $preview->toDate);
        self::assertSame([
            'missing_php_extension' => 2,
            'post_restart_probe_failed' => 1,
        ], $preview->codeCounts);
        self::assertSame([
            'student-free-oci' => 2,
            'vps-caddy' => 1,
        ], $preview->profiles);

        // Consent false → NEVER calls transport
        $denied = $log->exportAggregate(false, static function (): void {
            self::fail('Transport must never be called without explicit consent.');
        });
        self::assertFalse($denied->sent);
        self::assertSame('consent_required', $denied->reason);

        // Consent true → transmits exact previewed aggregate
        $received = null;
        $sent = $log->exportAggregate(true, static function (AggregatedFrictionExport $payload) use (&$received): void {
            $received = $payload;
        });
        self::assertTrue($sent->sent);
        self::assertNull($sent->reason);
        self::assertSame($preview->toArray(), $received?->toArray());

        // Offline / failing transport → caught cleanly, NEVER throws or blocks deploy
        $offline = $log->exportAggregate(true, static function (): void {
            throw new \RuntimeException('network unreachable');
        });
        self::assertFalse($offline->sent);
        self::assertSame('transport_failed: network unreachable', $offline->reason);

        // Cleanup nested dir
        @unlink($path);
        @rmdir($this->tmpDir . '/nested');
    }

    public function testUnwritableLogLocationNeverThrows(): void
    {
        $blocker = $this->tmpDir . '/not-a-dir';
        file_put_contents($blocker, 'x');
        $log = new LocalFrictionLog($blocker . '/friction.jsonl');

        self::assertFalse($log->record(FrictionCode::DoctorCheckFailed, DeployProfile::VpsCaddy));
        self::assertSame(0, $log->previewAggregate()->totalEvents);
    }
}
