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
 * Post-restart HTTP verification probe executing GET, HEAD, and optional synthetic read checks.
 *
 * Accepts an injectable transport callable so unit tests and offline sandboxes verify probe logic
 * deterministically without real sockets, while production deployments probe the live HTTP endpoint.
 */
final class HttpPostRestartProbe implements PostRestartProbeInterface
{
    /** @var callable(string, string, int): array{status: int, body: string} */
    private $request;

    /**
     * @param string                                                                 $baseUrl          scheme + host[:port], e.g. `http://127.0.0.1:8080`
     * @param string                                                                 $path             path checked with both GET and HEAD (default `/`)
     * @param string|null                                                            $syntheticPath    optional secondary read path checked via GET
     * @param string|null                                                            $expectedContains optional substring required in the synthetic (or GET) body
     * @param int                                                                    $timeoutSeconds   per-request timeout in seconds
     * @param (callable(string, string, int): array{status: int, body: string})|null $request          optional transport override `(method, url, timeout) => {status, body}`
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $path = '/',
        private readonly ?string $syntheticPath = null,
        private readonly ?string $expectedContains = null,
        private readonly int $timeoutSeconds = 5,
        ?callable $request = null,
    ) {
        $trimmed = rtrim(trim($baseUrl), '/');
        if (preg_match('#^https?://[a-zA-Z0-9._:\[\]-]+$#', $trimmed) !== 1) {
            throw new \InvalidArgumentException('HttpPostRestartProbe baseUrl must be a valid http(s) origin: ' . $baseUrl);
        }
        if ($timeoutSeconds < 1 || $timeoutSeconds > 60) {
            throw new \InvalidArgumentException('HttpPostRestartProbe timeoutSeconds must be between 1 and 60.');
        }

        $this->request = $request ?? self::streamRequest(...);
    }

    /**
     * Returns the stable probe identifier for GET/HEAD/synthetic verification.
     */
    public function name(): string
    {
        return 'http_get_head_synthetic';
    }

    /**
     * Verifies GET, HEAD (empty body), and optional synthetic read responses against `$baseUrl`.
     */
    public function verify(): void
    {
        $origin = rtrim(trim($this->baseUrl), '/');
        $mainPath = '/' . ltrim($this->path, '/');

        $get = ($this->request)('GET', $origin . $mainPath, $this->timeoutSeconds);
        if ($get['status'] < 200 || $get['status'] >= 300) {
            throw new \RuntimeException(\sprintf('Post-restart GET %s returned HTTP %d.', $mainPath, $get['status']));
        }

        $head = ($this->request)('HEAD', $origin . $mainPath, $this->timeoutSeconds);
        if ($head['status'] < 200 || $head['status'] >= 300) {
            throw new \RuntimeException(\sprintf('Post-restart HEAD %s returned HTTP %d.', $mainPath, $head['status']));
        }
        if ($head['body'] !== '') {
            throw new \RuntimeException(\sprintf('Post-restart HEAD %s unexpectedly returned a non-empty body.', $mainPath));
        }

        if ($this->syntheticPath !== null && trim($this->syntheticPath) !== '') {
            $synPath = '/' . ltrim($this->syntheticPath, '/');
            $syn = ($this->request)('GET', $origin . $synPath, $this->timeoutSeconds);
            if ($syn['status'] < 200 || $syn['status'] >= 300) {
                throw new \RuntimeException(\sprintf('Post-restart synthetic read %s returned HTTP %d.', $synPath, $syn['status']));
            }
            if ($this->expectedContains !== null && $this->expectedContains !== '' && !str_contains($syn['body'], $this->expectedContains)) {
                throw new \RuntimeException(\sprintf('Post-restart synthetic read %s did not contain expected marker.', $synPath));
            }
        } elseif ($this->expectedContains !== null && $this->expectedContains !== '' && !str_contains($get['body'], $this->expectedContains)) {
            throw new \RuntimeException(\sprintf('Post-restart GET %s did not contain expected marker.', $mainPath));
        }
    }

    /**
     * @return array{status: int, body: string}
     */
    private static function streamRequest(string $method, string $url, int $timeoutSeconds): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'timeout' => $timeoutSeconds,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
        ]);

        $body = @file_get_contents($url, false, $context);
        if (!\is_string($body)) {
            throw new \RuntimeException(\sprintf('Post-restart %s %s could not connect.', $method, $url));
        }

        $headers = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : [];
        $status = 0;
        if (isset($headers[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0], $match) === 1) {
            $status = (int) $match[1];
        }

        return ['status' => $status, 'body' => $body];
    }
}
