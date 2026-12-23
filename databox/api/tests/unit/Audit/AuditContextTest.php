<?php

declare(strict_types=1);

namespace App\Tests\Unit\Audit;

use Alchemy\AuthBundle\Security\JwtUser;
use App\Audit\AuditContext;
use App\Model\AuditActorTypeEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

class AuditContextTest extends TestCase
{
    private function resolveActorType(?object $user, ?Request $request): int
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $requestStack = new RequestStack();
        if (null !== $request) {
            $requestStack->push($request);
        }

        return new AuditContext($security, $requestStack)->resolve()['actorType'];
    }

    public function testAnHttpRequestWithoutUserIsAnonymous(): void
    {
        $this->assertSame(AuditActorTypeEnum::Anonymous->value, $this->resolveActorType(null, Request::create('/s/1/unlock', 'POST')));
    }

    public function testOutsideOfARequestTheSystemActs(): void
    {
        $this->assertSame(AuditActorTypeEnum::System->value, $this->resolveActorType(null, null));
    }

    public function testTheEndpointsOfExternalServicesActAsTheSystem(): void
    {
        $request = Request::create('/integrations/uploader/1/incoming-commit', 'POST');
        $request->attributes->set(AuditContext::SYSTEM_ROUTE_ATTRIBUTE, true);

        $this->assertSame(AuditActorTypeEnum::System->value, $this->resolveActorType(null, $request));
    }

    public function testASignedInUserActs(): void
    {
        $this->assertSame(AuditActorTypeEnum::User->value, $this->resolveActorType(new JwtUser('jwt', 'u1', 'alice'), Request::create('/assets')));
    }

    public function testRunningAsAnActorKeepsTheImpersonation(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('/renditions/1/download'));
        $context = new AuditContext($this->createStub(Security::class), $requestStack);
        $correlationId = $context->getCorrelationId();
        $actor = [
            'actorType' => AuditActorTypeEnum::User->value,
            'userId' => 'u1',
            'userName' => 'alice',
            'impersonatorId' => 'admin1',
            'clientId' => null,
        ];

        $resolved = $context->runAsActor($actor, AuditContext::SOURCE_API, static fn (): array => $context->resolve());

        $this->assertSame($actor, array_intersect_key($resolved, $actor));
        $this->assertSame(AuditContext::SOURCE_API, $resolved['source']);
        $this->assertSame($correlationId, $resolved['correlationId']);
        $this->assertSame('/renditions/1/download', $resolved['uri']);

        // Only for the code run
        $this->assertSame(AuditActorTypeEnum::Anonymous->value, $context->resolve()['actorType']);
        $this->assertSame($correlationId, $context->resolve()['correlationId']);
    }

    #[DataProvider('getUris')]
    public function testTheSecretsOfTheUriAreMasked(string $uri, string $expected): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create($uri));

        $this->assertSame($expected, new AuditContext($this->createStub(Security::class), $requestStack)->resolve()['uri']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function getUris(): array
    {
        return [
            'no secret' => ['/assets?page=2&query=token', '/assets?page=2&query=token'],
            'download token' => ['/renditions/1/download?jwt=aaa.bbb.ccc', '/renditions/1/download?jwt=***'],
            'share token' => ['/s/1/unlock?token=s3cr3t', '/s/1/unlock?token=***'],
            'share token and access token' => ['/shares/1/public?access=123.abc&token=s3cr3t', '/shares/1/public?access=***&token=***'],
            'among other parameters' => ['/s/1/a/2/r/3/download?a=1&token=s3cr3t&z=2', '/s/1/a/2/r/3/download?a=1&token=***&z=2'],
            'a parameter ending the same' => ['/assets?mytoken=1', '/assets?mytoken=1'],
        ];
    }
}
