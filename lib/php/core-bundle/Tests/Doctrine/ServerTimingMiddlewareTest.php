<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Tests\Doctrine;

use Alchemy\CoreBundle\Doctrine\ServerTimingMiddleware;
use Alchemy\CoreBundle\Listener\ServerTimingCollector;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ServerTimingMiddlewareTest extends TestCase
{
    private ServerTimingCollector $collector;

    protected function setUp(): void
    {
        $this->collector = new ServerTimingCollector();
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function provideDisabledFlags(): iterable
    {
        yield 'server timing disabled' => [false, true];
        yield 'db disabled' => [true, false];
        yield 'both disabled' => [false, false];
    }

    #[DataProvider('provideDisabledFlags')]
    public function testTheDriverIsLeftUnwrappedWhenDisabled(bool $enabled, bool $dbEnabled): void
    {
        $driver = $this->createStub(Driver::class);

        $this->assertSame($driver, new ServerTimingMiddleware($this->collector, $enabled, $dbEnabled)->wrap($driver));
    }

    public function testEveryQueryIsTimedWhileRecording(): void
    {
        $result = $this->createStub(Result::class);
        $statement = $this->createStub(Statement::class);
        $statement->method('execute')->willReturn($result);
        $connection = $this->createConnection($statement, $result);

        $this->collector->start();
        $this->assertSame($result, $connection->query('SELECT 1'));
        $this->assertSame(1, $connection->exec('UPDATE a SET b = 1'));
        $this->assertSame($result, $connection->prepare('SELECT ?')->execute());

        $entries = $this->collector->getEntries();
        $this->assertSame([ServerTimingMiddleware::NAME], array_keys($entries));
        $this->assertSame(3, $entries['db']['count']);
        $this->assertSame('queries', $entries['db']['desc']);
        $this->assertGreaterThanOrEqual(0.0, $entries['db']['dur']);
    }

    public function testNothingIsTimedOutsideOfTheRecording(): void
    {
        $result = $this->createStub(Result::class);
        $statement = $this->createStub(Statement::class);
        $statement->method('execute')->willReturn($result);
        $connection = $this->createConnection($statement, $result);

        $this->assertSame($result, $connection->query('SELECT 1'));
        $this->assertSame(1, $connection->exec('UPDATE a SET b = 1'));
        $this->assertSame($result, $connection->prepare('SELECT ?')->execute());

        $this->collector->start();
        $this->collector->stop();
        $connection->query('SELECT 1');

        $this->assertSame([], $this->collector->getEntries());
    }

    public function testAPreparedStatementNotExecutedIsNotCounted(): void
    {
        $connection = $this->createConnection($this->createStub(Statement::class), $this->createStub(Result::class));

        $this->collector->start();
        $connection->prepare('SELECT ?');

        $this->assertSame([], $this->collector->getEntries());
    }

    public function testAFailingQueryIsCounted(): void
    {
        $exception = new \RuntimeException('Connection lost');
        $statement = $this->createStub(Statement::class);
        $statement->method('execute')->willThrowException($exception);
        $connection = $this->createConnection($statement, $this->createStub(Result::class));

        $this->collector->start();
        try {
            $connection->prepare('SELECT ?')->execute();
            $this->fail('The exception should be thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame($exception, $e);
        }

        $this->assertSame(1, $this->collector->getEntries()['db']['count']);
    }

    private function createConnection(Statement $statement, Result $result): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('prepare')->willReturn($statement);
        $connection->method('query')->willReturn($result);
        $connection->method('exec')->willReturn(1);

        $driver = $this->createStub(Driver::class);
        $driver->method('connect')->willReturn($connection);

        $wrapped = new ServerTimingMiddleware($this->collector, true, true)->wrap($driver);
        $this->assertNotSame($driver, $wrapped);

        return $wrapped->connect([]);
    }
}
