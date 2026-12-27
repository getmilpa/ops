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
 * Target deployment profile covering the three canonical Milpa hosting tiers:
 * free student OCI + automatic HTTPS, single VPS with Caddy + PHP-FPM/FrankenPHP, and dedicated
 * canary + connection drain.
 */
enum DeployProfile: string
{
    case StudentFreeOci = 'student-free-oci';
    case VpsCaddy = 'vps-caddy';
    case DedicatedCanary = 'dedicated-canary';

    /**
     * Human-readable summary of this hosting profile.
     */
    public function description(): string
    {
        return match ($this) {
            self::StudentFreeOci => 'Free/student OCI VM with Caddy automatic HTTPS and SQLite/file persistence',
            self::VpsCaddy => 'Single VPS with Caddy HTTPS, PHP-FPM or FrankenPHP worker, and scheduled backups',
            self::DedicatedCanary => 'Dedicated host with canary release slot, connection drain, and instant rollback',
        };
    }

    /**
     * Ordered post-restart verification checks required before marking a deploy healthy.
     *
     * @return list<string>
     */
    public function requiredProbes(): array
    {
        return match ($this) {
            self::StudentFreeOci, self::VpsCaddy => ['boot_witness', 'doctor_ci', 'http_get', 'http_head', 'synthetic_read'],
            self::DedicatedCanary => ['boot_witness', 'doctor_ci', 'canary_drain', 'http_get', 'http_head', 'synthetic_read'],
        };
    }

    /**
     * Renders an offline starter reverse-proxy / runtime configuration snippet for `$domain` and `$appRoot`.
     *
     * @throws \InvalidArgumentException when `$domain` or `$appRoot` contains unsafe characters
     */
    public function renderTemplate(string $domain, string $appRoot): string
    {
        $cleanDomain = trim($domain);
        if (preg_match('/^[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/', $cleanDomain) !== 1) {
            throw new \InvalidArgumentException('Deploy template domain must be a valid hostname: ' . $domain);
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $appRoot) === 1 || !str_starts_with($appRoot, '/')) {
            throw new \InvalidArgumentException('Deploy template appRoot must be an absolute printable path.');
        }

        $root = rtrim($appRoot, '/');

        return match ($this) {
            self::StudentFreeOci => <<<CADDY
# Profile: student-free-oci (Oracle Cloud Always Free + automatic HTTPS)
{$cleanDomain} {
    root * {$root}/public
    encode zstd gzip
    php_fastcgi unix//run/php/php8.3-fpm.sock
    file_server
}
CADDY,
            self::VpsCaddy => <<<CADDY
# Profile: vps-caddy (Single VPS with Caddy + FrankenPHP/FPM worker)
{$cleanDomain} {
    root * {$root}/public
    encode zstd gzip
    php_fastcgi 127.0.0.1:9000
    file_server
    header Strict-Transport-Security "max-age=31536000; includeSubDomains"
}
CADDY,
            self::DedicatedCanary => <<<CADDY
# Profile: dedicated-canary (Canary slot + connection drain + instant symlink switch)
{$cleanDomain} {
    root * {$root}/current/public
    encode zstd gzip
    reverse_proxy 127.0.0.1:8080 {
        health_uri /
        lb_try_duration 5s
    }
    header Strict-Transport-Security "max-age=31536000; includeSubDomains"
}
CADDY,
        };
    }
}
