<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Tenancy\Application\Service\ConfigTenantRepository;
use Semitexa\Tenancy\Domain\Enum\TenantStatus;

/**
 * Found on a hosting server (Semitexa 1.1.31): adding a tenant with
 * `TENANT_OFF_STATUS=inactive` made every request of every tenant 500,
 * "inactive" is not a valid backing value for enum TenantStatus, thrown
 * while the tenant list was read.
 */
final class UnknownTenantStatusTest extends TestCase
{
    private ?LoggerInterface $savedLogger = null;

    /** @var \ArrayObject<int, string> */
    private \ArrayObject $warnings;

    protected function setUp(): void
    {
        $slot = new \ReflectionProperty(StaticLoggerBridge::class, 'logger');
        $saved = $slot->getValue();
        $this->savedLogger = $saved instanceof LoggerInterface ? $saved : null;

        $this->warnings = new \ArrayObject();
        StaticLoggerBridge::set(new class($this->warnings) implements LoggerInterface {
            /** @param \ArrayObject<int, string> $warnings */
            public function __construct(private readonly \ArrayObject $warnings) {}

            public function warning(string $message, array $context = []): void
            {
                $this->warnings->append($message);
            }

            public function error(string $message, array $context = []): void {}

            public function critical(string $message, array $context = []): void {}

            public function info(string $message, array $context = []): void {}

            public function notice(string $message, array $context = []): void {}

            public function debug(string $message, array $context = []): void {}
        });
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(StaticLoggerBridge::class, 'logger'))->setValue(null, $this->savedLogger);
    }

    #[Test]
    public function a_tenant_switched_off_as_inactive_is_not_served_and_the_others_are(): void
    {
        $tenants = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme:active',
            'tenants' => ['off' => ['name' => 'Off', 'status' => 'inactive']],
        ]);

        self::assertNotNull($tenants->findActive('acme'));
        self::assertNotNull($tenants->find('off'));
        self::assertNull($tenants->findActive('off'));
        self::assertSame([], $this->warnings->getArrayCopy(), 'inactive is a word for suspended, nothing to report');
    }

    #[Test]
    public function a_status_that_is_no_status_is_not_served_and_said_in_the_log(): void
    {
        $tenants = new ConfigTenantRepository(['tenants_compact' => 'acme:Acme:active,typo:Typo:actve']);

        self::assertNotNull($tenants->findActive('acme'));
        self::assertNull($tenants->findActive('typo'));
        self::assertSame(TenantStatus::Suspended, $tenants->find('typo')?->status, 'registered, switched off, not dropped');
        $warnings = $this->warnings->getArrayCopy();
        self::assertCount(1, $warnings);
        self::assertStringContainsString('Tenant "typo" has status "actve"', $warnings[0] ?? '');
        self::assertStringContainsString('active, suspended, deleted', $warnings[0] ?? '');
    }
}
