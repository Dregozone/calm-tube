<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * One line of the health page: what it is about, whether it is fine, and a
 * plain sentence saying so. $ok is null where there is nothing to judge yet.
 */
final readonly class HealthCheck
{
    public function __construct(
        public string $label,
        public ?bool $ok,
        public string $detail,
        public ?CarbonImmutable $at = null,
    ) {}
}
