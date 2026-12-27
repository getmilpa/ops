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

use Milpa\Ops\Deploy\DeployProfile;

/**
 * Local-first, append-only friction recorder with explicit opt-in aggregated institutional export.
 *
 * Guarantees:
 * - Writes ONLY locally by default (never opens any network connection on {@see self::record()}).
 * - Stores strictly `{code, profile, date}` where `code` is a closed {@see FrictionCode}, `profile`
 *   is a closed {@see DeployProfile}, and `date` is a coarse UTC `YYYY-MM-DD` bucket.
 * - {@see self::exportAggregate()} refuses transmission unless `$explicitConsent === true`, exposes
 *   the exact aggregate via {@see self::previewAggregate()}, and catches transport failures so an
 *   offline network can never block or abort a deployment.
 */
final class LocalFrictionLog
{
    public function __construct(
        private readonly string $logPath,
    ) {
    }

    /**
     * Appends one closed-list friction event locally. Returns false instead of throwing if local
     * storage is unwritable so telemetry never disrupts a deployment.
     */
    public function record(FrictionCode $code, DeployProfile $profile, ?int $timestamp = null): bool
    {
        $dir = \dirname($this->logPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }

        $line = json_encode([
            'code' => $code->value,
            'profile' => $profile->value,
            'date' => gmdate('Y-m-d', $timestamp ?? time()),
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES) . "\n";

        return @file_put_contents($this->logPath, $line, \FILE_APPEND | \LOCK_EX) !== false;
    }

    /**
     * Builds the exact aggregated payload that would be shared upon opt-in consent, ignoring any
     * corrupted or non-closed-list lines.
     */
    public function previewAggregate(): AggregatedFrictionExport
    {
        if (!is_file($this->logPath)) {
            return new AggregatedFrictionExport(0, null, null, [], []);
        }

        $lines = @file($this->logPath, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        if (!\is_array($lines)) {
            return new AggregatedFrictionExport(0, null, null, [], []);
        }

        $total = 0;
        $fromDate = null;
        $toDate = null;
        /** @var array<string, int> $codeCounts */
        $codeCounts = [];
        /** @var array<string, int> $profiles */
        $profiles = [];

        foreach ($lines as $line) {
            $row = json_decode($line, true);
            if (!\is_array($row)) {
                continue;
            }

            $codeRaw = $row['code'] ?? null;
            $profileRaw = $row['profile'] ?? null;
            $date = $row['date'] ?? null;

            if (
                !\is_string($codeRaw)
                || !\is_string($profileRaw)
                || !\is_string($date)
                || FrictionCode::tryFrom($codeRaw) === null
                || DeployProfile::tryFrom($profileRaw) === null
                || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1
            ) {
                continue;
            }

            $total++;
            $codeCounts[$codeRaw] = ($codeCounts[$codeRaw] ?? 0) + 1;
            $profiles[$profileRaw] = ($profiles[$profileRaw] ?? 0) + 1;

            if ($fromDate === null || $date < $fromDate) {
                $fromDate = $date;
            }
            if ($toDate === null || $date > $toDate) {
                $toDate = $date;
            }
        }

        ksort($codeCounts, \SORT_STRING);
        ksort($profiles, \SORT_STRING);

        return new AggregatedFrictionExport($total, $fromDate, $toDate, $codeCounts, $profiles);
    }

    /**
     * Transmits the aggregated counts strictly when `$explicitConsent === true` and at least one
     * record exists. Transport errors are caught and returned in {@see ExportOutcome} so network
     * failures never throw or block a deployment.
     *
     * @param callable(AggregatedFrictionExport): void $transport caller-supplied sender (e.g. HTTP POST)
     */
    public function exportAggregate(bool $explicitConsent, callable $transport): ExportOutcome
    {
        $payload = $this->previewAggregate();

        if (!$explicitConsent) {
            return new ExportOutcome(false, $payload, 'consent_required');
        }

        if ($payload->totalEvents === 0) {
            return new ExportOutcome(false, $payload, 'no_events');
        }

        try {
            $transport($payload);

            return new ExportOutcome(true, $payload, null);
        } catch (\Throwable $error) {
            return new ExportOutcome(false, $payload, 'transport_failed: ' . $error->getMessage());
        }
    }
}
