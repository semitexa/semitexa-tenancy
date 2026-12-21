<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Domain\Event;

use Semitexa\Tenancy\Context\TenantContext;

/**
 * `tenant:run` entered a tenant, or left it. Listen to it synchronously: it says what the process
 * is doing now, and a queued listener never gets it, since a queue rebuilds an event through a
 * constructor without arguments.
 */
final readonly class TenantSwitched
{
    public function __construct(
        public TenantContext $previous,
        public TenantContext $current,
    ) {}
}
