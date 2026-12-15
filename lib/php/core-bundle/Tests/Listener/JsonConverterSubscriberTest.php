<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Tests\Listener;

use Alchemy\CoreBundle\Listener\JsonConverterSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

class JsonConverterSubscriberTest extends TestCase
{
    public function testAJsonBodyFillsTheRequestParameters(): void
    {
        $request = $this->createRequest('{"a": 1}');

        $this->convert($request, HttpKernelInterface::MAIN_REQUEST);

        $this->assertSame(['a' => 1], $request->request->all());
    }

    public function testAJsonBodyOfASubRequestIsConverted(): void
    {
        $request = $this->createRequest('{"a": 1}');

        $this->convert($request, HttpKernelInterface::SUB_REQUEST);

        $this->assertSame(['a' => 1], $request->request->all());
    }

    public function testAnInvalidJsonBodyIsABadRequest(): void
    {
        $this->expectException(BadRequestHttpException::class);

        $this->convert($this->createRequest('{not json'), HttpKernelInterface::MAIN_REQUEST);
    }

    public function testTheErrorSubRequestIgnoresTheInvalidBody(): void
    {
        $exception = new BadRequestHttpException('Invalid json body');
        $request = $this->createRequest('{not json')->duplicate(null, null, ['exception' => $exception]);

        $this->convert($request, HttpKernelInterface::SUB_REQUEST);

        $this->assertSame([], $request->request->all());
    }

    private function createRequest(string $body): Request
    {
        return Request::create('/x', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
    }

    private function convert(Request $request, int $requestType): void
    {
        $event = new ControllerEvent($this->createMock(HttpKernelInterface::class), static fn () => null, $request, $requestType);

        (new JsonConverterSubscriber())->convertJsonStringToArray($event);
    }
}
