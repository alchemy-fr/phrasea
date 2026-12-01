<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\TestBundle\Helper\TestServicesTrait;
use Alchemy\TrackBundle\Entity\ChangeLog;
use Alchemy\TrackBundle\Model\TrackActionTypeEnum;
use Symfony\Component\DomCrawler\Crawler;

class ChangeLogAdminTest extends AbstractDataboxAdminTestCase
{
    use TestServicesTrait;

    private const string UNKNOWN_USER_ID = 'aaaaaaaa-0000-4000-8000-000000000000';
    private const string USER_NAME = 'user (Test User)';

    public function setUp(): void
    {
        parent::setUp();
        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
    }

    public function testUserIsShownByName(): void
    {
        $knownId = $this->createChangeLog(KeycloakClientTestMock::USER_UID);
        $this->createChangeLog(self::UNKNOWN_USER_ID);

        $crawler = $this->client->request('GET', '/admin/change-log');
        $this->assertResponseIsSuccessful();
        $users = $crawler->filter('td[data-column="userId"]')->each(static fn (Crawler $node): string => trim($node->text()));
        sort($users);
        $this->assertSame([self::UNKNOWN_USER_ID, self::USER_NAME], $users);

        $crawler = $this->client->request('GET', sprintf('/admin/change-log/%s', $knownId));
        $this->assertResponseIsSuccessful();
        $content = $crawler->filter('body')->text();
        $this->assertStringContainsString(self::USER_NAME, $content);
        $this->assertStringContainsString(KeycloakClientTestMock::USER_UID, $content);
    }

    public function testMessengerAndQueuesAreInMaintenanceMenu(): void
    {
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        $maintenance = $this->getSubmenuLabels($crawler, 'Maintenance');
        $this->assertContains('Messenger Failed Events', $maintenance);
        $this->assertContains('Queues', $maintenance);
        $this->assertContains('Operation Tasks', $maintenance);

        $this->assertSame(['PHP Info'], $this->getSubmenuLabels($crawler, 'Dev'));
    }

    /**
     * @return string[]
     */
    private function getSubmenuLabels(Crawler $crawler, string $submenu): array
    {
        $submenus = $crawler
            ->filter('nav#main-menu .ea-sidebar-submenu')
            ->reduce(static fn (Crawler $node): bool => $submenu === trim($node->filter('.ea-sidebar-submenu-title')->text('')));
        $this->assertCount(1, $submenus, sprintf('No "%s" submenu', $submenu));

        return $submenus
            ->filter('.ea-sidebar-submenu-items .ea-sidebar-item-label')
            ->each(static fn (Crawler $node): string => trim($node->text()));
    }

    private function createChangeLog(string $userId): string
    {
        $log = new ChangeLog();
        $log->setAction(TrackActionTypeEnum::UPDATE);
        $log->setUserId($userId);
        $em = $this->getEntityManager();
        $em->persist($log);
        $em->flush();

        return $log->getId();
    }
}
