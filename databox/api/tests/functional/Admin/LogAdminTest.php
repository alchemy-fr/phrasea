<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use Alchemy\TestBundle\Helper\TestServicesTrait;
use Alchemy\TrackBundle\Entity\AbstractLog;
use Alchemy\TrackBundle\Entity\ChangeLog;
use Alchemy\TrackBundle\Model\TrackActionTypeEnum;
use App\Entity\Log\AuditLog;
use App\Model\AuditLogActionEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

class LogAdminTest extends AbstractDataboxAdminTestCase
{
    use TestServicesTrait;

    private const string KEPT_IP = '192.0.2.10';
    private const string FILTERED_OUT_IP = '198.51.100.7';

    public function setUp(): void
    {
        parent::setUp();
        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
    }

    #[DataProvider('getLogCruds')]
    public function testIpIsShownAndFilterable(string $uri, string $logClass): void
    {
        $kept = $this->createLog($logClass, self::KEPT_IP);
        $filteredOut = $this->createLog($logClass, self::FILTERED_OUT_IP);

        $crawler = $this->client->request('GET', $uri);
        $this->assertResponseIsSuccessful();
        $ips = $crawler->filter('td[data-column="ip"] .code')->each(static fn (Crawler $node): string => trim($node->text()));
        sort($ips);
        $this->assertSame([self::KEPT_IP, self::FILTERED_OUT_IP], $ips);

        $crawler = $this->client->request('GET', $uri, ['filters' => ['ip' => self::KEPT_IP]]);
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('tr[data-id]'));
        $this->assertCount(1, $crawler->filter(sprintf('tr[data-id="%s"]', $kept->getId())));
        $this->assertCount(0, $crawler->filter(sprintf('tr[data-id="%s"]', $filteredOut->getId())));

        foreach (['not-an-ip', '10.0.0.0/8', '192.0.2'] as $invalid) {
            $crawler = $this->client->request('GET', $uri, ['filters' => ['ip' => $invalid]]);
            $this->assertResponseIsSuccessful($invalid);
            $this->assertCount(0, $crawler->filter('tr[data-id]'), $invalid);
        }

        $crawler = $this->client->request('GET', sprintf('%s/%s', $uri, $kept->getId()));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(self::KEPT_IP, $crawler->filter('body')->text());
    }

    /**
     * @return array<string, array{0: string, 1: class-string<AuditLog|ChangeLog>}>
     */
    public static function getLogCruds(): array
    {
        return [
            'audit log' => ['/admin/audit-log', AuditLog::class],
            'change log' => ['/admin/change-log', ChangeLog::class],
        ];
    }

    /**
     * @param class-string<AuditLog|ChangeLog> $logClass
     */
    private function createLog(string $logClass, string $ip): AbstractLog
    {
        if (AuditLog::class === $logClass) {
            $log = new AuditLog();
            $log->setAction(AuditLogActionEnum::AssetMoved);
        } else {
            $log = new ChangeLog();
            $log->setAction(TrackActionTypeEnum::CREATE);
        }
        $log->setIp($ip);

        $em = $this->getEntityManager();
        $em->persist($log);
        $em->flush();

        return $log;
    }
}
