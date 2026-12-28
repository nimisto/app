<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\User;
use App\Repository\AuditLogRepository;
use App\Repository\SettingsRepository;
use App\Service\AuditLogService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

class AuditLogServiceTest extends TestCase
{
    private AuditLogRepository&MockObject $repo;
    private SettingsRepository&MockObject $settings;
    private RequestStack $requestStack;
    private Security&MockObject $security;

    protected function setUp(): void
    {
        $this->repo = $this->createMock(AuditLogRepository::class);
        $this->settings = $this->createMock(SettingsRepository::class);
        $this->requestStack = new RequestStack();
        $this->security = $this->createMock(Security::class);
    }

    private function service(): AuditLogService
    {
        return new AuditLogService($this->repo, $this->settings, $this->requestStack, $this->security);
    }

    private function pushRequest(string $ip = '203.0.113.7', ?string $userAgent = 'Mozilla/5.0'): void
    {
        $request = new Request();
        $request->server->set('REMOTE_ADDR', $ip);
        if ($userAgent !== null) {
            $request->headers->set('User-Agent', $userAgent);
        }
        $this->requestStack->push($request);
    }

    public function testLogActionResolvesUserIdFromSecurity(): void
    {
        $this->pushRequest();
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(42);
        $this->security->method('getUser')->willReturn($user);

        $captured = &$this->captureRef();

        $this->service()->logAction('zone.create', 'zone', '7');

        $this->assertSame(42, $captured['user_id']);
        $this->assertSame('zone.create', $captured['action']);
        $this->assertSame('zone', $captured['entity_type']);
        $this->assertSame('7', $captured['entity_id']);
    }

    public function testLogActionLeavesUserIdNullWhenNoAuthenticatedUser(): void
    {
        $this->pushRequest();
        $this->security->method('getUser')->willReturn(null);

        $captured = &$this->captureRef();

        $this->service()->logAction('login.failed', 'security');

        $this->assertNull($captured['user_id']);
    }

    public function testExplicitUserIdTakesPrecedenceOverSecurity(): void
    {
        $this->pushRequest();
        $this->security->expects($this->never())->method('getUser');

        $captured = &$this->captureRef();

        $this->service()->logAction('admin.impersonate', 'user', '3', null, 99);

        $this->assertSame(99, $captured['user_id']);
    }

    public function testRequestIpAndUserAgentAreRecorded(): void
    {
        $this->pushRequest('198.51.100.4', 'curl/8.0');
        $this->security->method('getUser')->willReturn(null);

        $captured = &$this->captureRef();

        $this->service()->logAction('api.call', 'api');

        $this->assertSame('198.51.100.4', $captured['ip_address']);
        $this->assertSame('curl/8.0', $captured['user_agent']);
    }

    public function testFallsBackToZeroIpWhenNoRequest(): void
    {
        // No request pushed onto the stack.
        $this->security->method('getUser')->willReturn(null);

        $captured = &$this->captureRef();

        $this->service()->logAction('cron.run', 'system');

        $this->assertSame('0.0.0.0', $captured['ip_address']);
        $this->assertNull($captured['user_agent']);
    }

    public function testDetailsAreJsonEncoded(): void
    {
        $this->pushRequest();
        $this->security->method('getUser')->willReturn(null);

        $captured = &$this->captureRef();

        $this->service()->logAction('setting.update', 'setting', 'site.name', ['key' => 'site.name', 'value' => 'X']);

        $this->assertIsString($captured['details']);
        $this->assertSame(['key' => 'site.name', 'value' => 'X'], json_decode((string) $captured['details'], true));
    }

    public function testNullDetailsStoredAsNull(): void
    {
        $this->pushRequest();
        $this->security->method('getUser')->willReturn(null);

        $captured = &$this->captureRef();

        $this->service()->logAction('zone.delete', 'zone', '5');

        $this->assertNull($captured['details']);
    }

    public function testUserAgentTruncatedTo512Chars(): void
    {
        $longUa = str_repeat('A', 600);

        $captured = &$this->captureRef();

        $this->service()->log(1, 'x', 'y', null, null, '1.2.3.4', $longUa);

        $this->assertSame(512, mb_strlen((string) $captured['user_agent']));
    }

    public function testCreatedAtIsUtcFormatted(): void
    {
        $captured = &$this->captureRef();

        $this->service()->log(1, 'x', 'y', null, null, '1.2.3.4', null);

        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            (string) $captured['created_at'],
        );
    }

    public function testGetLogsPaginatedClampsLowPageToOne(): void
    {
        $this->settings->method('get')->willReturn('25');
        $this->repo->method('countFiltered')->willReturn(10);
        $this->repo->expects($this->once())->method('findPaginated')
            ->with(1, 25, null, null, null, null, null, 'newest')
            ->willReturn([]);

        $result = $this->service()->getLogsPaginated(-3, null, null, null, null);

        $this->assertSame(1, $result['page']);
        $this->assertSame(25, $result['per_page']);
        $this->assertSame(10, $result['total']);
        $this->assertSame(1, $result['total_pages']);
    }

    public function testGetLogsPaginatedClampsHighPageToTotalPages(): void
    {
        $this->settings->method('get')->willReturn('10');
        $this->repo->method('countFiltered')->willReturn(25); // 3 pages
        $this->repo->expects($this->once())->method('findPaginated')
            ->with(3, 10, null, null, null, null, null, 'newest')
            ->willReturn([]);

        $result = $this->service()->getLogsPaginated(99, null, null, null, null);

        $this->assertSame(3, $result['page']);
        $this->assertSame(3, $result['total_pages']);
    }

    public function testGetLogsPaginatedUsesDefaultPerPageWhenUnset(): void
    {
        $this->settings->method('get')->willReturn(null);
        $this->repo->method('countFiltered')->willReturn(0);
        $this->repo->method('findPaginated')->willReturn([]);

        $result = $this->service()->getLogsPaginated(1, null, null, null, null);

        $this->assertSame(25, $result['per_page']);
        $this->assertSame(1, $result['total_pages']); // total 0 -> at least 1 page
    }

    public function testGetDistinctActionsDelegatesToRepository(): void
    {
        $this->repo->method('getDistinctActions')->willReturn(['zone.create', 'login.failed']);

        $this->assertSame(['zone.create', 'login.failed'], $this->service()->getDistinctActions());
    }

    /**
     * Helper: register a create() capture and return a reference to the array
     * that will hold the captured payload.
     *
     * @return array<string, mixed>
     */
    private function &captureRef(): array
    {
        $this->captured = [];
        $this->repo->expects($this->once())->method('create')
            ->willReturnCallback(function (array $data): int {
                $this->captured = $data;

                return 1;
            });

        return $this->captured;
    }

    /** @var array<string, mixed> */
    private array $captured = [];
}
