<?php

// The parts of heimrichhannot/contao-monitorhealth-api (private repository) that the bundle uses.

namespace HeimrichHannot\ContaoMonitorHealthApi\Api;

interface ApiCheckInterface
{
    public function check(): iterable;
}

final class ApiStatus
{
    public const OK = 'ok';
    public const WARNING = 'warning';
    public const ERROR = 'error';

    public function __construct(
        public readonly string $label,
        public readonly string $status,
        public readonly string $message = '',
        public readonly ?int $durationMs = null,
        public readonly ?int $expiresAt = null,
    ) {
    }
}
