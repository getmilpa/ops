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
 * Privacy-preserving aggregated institutional export payload (RFC 9458 §6 style):
 * contains strictly closed-list friction counts, profile counts, and UTC day bounds — zero IPs,
 * zero hostnames, zero user identifiers, zero paths, and zero individual event records.
 */
final readonly class AggregatedFrictionExport
{
    public const string SCHEMA = 'milpa.friction.aggregate.v1';

    /**
     * @param int                $totalEvents total friction records folded into this aggregate
     * @param string|null        $fromDate    earliest UTC `YYYY-MM-DD` date bucket, or `null` if empty
     * @param string|null        $toDate      latest UTC `YYYY-MM-DD` date bucket, or `null` if empty
     * @param array<string, int> $codeCounts  sorted map of {@see FrictionCode} value => occurrence count
     * @param array<string, int> $profiles    sorted map of {@see \Milpa\Ops\Deploy\DeployProfile} value => occurrence count
     */
    public function __construct(
        public int $totalEvents,
        public ?string $fromDate,
        public ?string $toDate,
        public array $codeCounts,
        public array $profiles,
    ) {
    }

    /**
     * Returns the exact transparent JSON-ready structure shown during preview and sent after consent.
     *
     * @return array{schema: string, totalEvents: int, fromDate: ?string, toDate: ?string, codeCounts: array<string, int>, profiles: array<string, int>}
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'totalEvents' => $this->totalEvents,
            'fromDate' => $this->fromDate,
            'toDate' => $this->toDate,
            'codeCounts' => $this->codeCounts,
            'profiles' => $this->profiles,
        ];
    }
}
