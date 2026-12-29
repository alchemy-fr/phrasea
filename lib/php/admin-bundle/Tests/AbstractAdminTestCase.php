<?php

declare(strict_types=1);

namespace Alchemy\AdminBundle\Tests;

use Alchemy\AdminBundle\Controller\PhpInfoController;
use Alchemy\AdminBundle\Controller\QueuesListController;
use Alchemy\AdminBundle\Controller\RealtimeStatusController;
use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\User\UserInterface;

abstract class AbstractAdminTestCase extends WebTestCase
{
    protected KernelBrowser $client;

    public function setUp(): void
    {
        $this->client = static::createClient();
    }

    protected function doTestAllPages(): void
    {
        $this->client->request('GET', '/admin');
        $this->client->followRedirects();
        $response = $this->client->getResponse();
        if (302 !== $response->getStatusCode()) {
            // dump($response->getContent());
        }

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertEquals(sprintf(
            '%s/realms/phrasea/protocol/openid-connect/auth?client_id=%s&response_type=code&redirect_uri=%s&state=%s',
            getenv('KEYCLOAK_URL'),
            getenv('ADMIN_CLIENT_ID'),
            urlencode('http://localhost/admin/oauth/check'),
            'cj1odHRwJTNBJTJGJTJGbG9jYWxob3N0JTJGYWRtaW4%3D',
        ), $response->getTargetUrl());

        $this->logIn($this->client);
        $crawler = $this->client->request('GET', '/admin');
        $response = $this->client->getResponse();
        if (200 !== $response->getStatusCode()) {
            echo $response->getContent();
        }
        $this->assertEquals(200, $response->getStatusCode());

        // Every menu entry, submenu toggles included, has a Font Awesome icon
        $crawler->filter('nav#main-menu .ea-sidebar-item-link')
            ->each(function (Crawler $node): void {
                $this->assertCount(
                    1,
                    $node->filter('.ea-sidebar-item-icon i[class*="fa-"]'),
                    sprintf('No icon on the admin menu entry "%s"', trim($node->filter('.ea-sidebar-item-label')->text(''))),
                );
            });

        $menuLinks = $crawler->filter('nav#main-menu a.ea-sidebar-item-link');
        $this->assertGreaterThan(0, $menuLinks->count(), 'No link found in the admin menu');
        $menuLinks
            ->each(function (Crawler $node): void {
                if ('#' !== $href = $node->attr('href')) {
                    $this->assertMatchesRegularExpression('#^http://localhost/admin([/?].*)?$#', $href);
                    // The home page (dashboard link) is the page being explored
                    if ('http://localhost/admin' !== $href) {
                        $this->explore($href);
                    }
                }
            });
    }

    /**
     * index() turns a failing source into an error card rather than a failing page: any card,
     * block or chart in error fails the test, unless its label or title is in $allowedErrors
     * (sources that depend on a service the test environment may lack, such as Elasticsearch).
     *
     * @param string[] $expectedStatLabels
     * @param string[] $expectedBlockTitles
     * @param string[] $expectedChartTitles
     * @param string[] $allowedErrors
     */
    protected function doTestHomePage(array $expectedStatLabels, array $expectedBlockTitles, array $expectedChartTitles = [], array $allowedErrors = []): Crawler
    {
        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $crawler = $this->loadPage('/admin');

        $crawler->filter('.admin-home-stat.is-error')->each(function (Crawler $node) use ($allowedErrors): void {
            $label = trim($node->filter('.admin-home-stat-label')->text(''));
            $this->assertContains($label, $allowedErrors, sprintf('The "%s" card of the admin home page is in error: %s', $label, $node->attr('title')));
        });
        foreach (['.admin-home-block', '.admin-home-chart'] as $selector) {
            $crawler->filter($selector)->each(function (Crawler $node) use ($allowedErrors): void {
                $error = $node->filter('.card-body .text-danger');
                if (0 === $error->count()) {
                    return;
                }
                $title = trim($node->filter('.card-header > span')->text(''));
                $this->assertContains($title, $allowedErrors, sprintf('The "%s" block of the admin home page is in error: %s', $title, trim($error->text())));
            });
        }

        $this->assertStringContainsString('Home', $crawler->filter('title')->text());
        $this->assertCount(1, $crawler->filter('nav#main-menu a.ea-sidebar-item-link[href="http://localhost/admin"]'), 'No Home link in the admin menu');

        $statLabels = $crawler->filter('.admin-home-stat')->each(static fn (Crawler $node): string => trim($node->filter('.card-body > div')->first()->text()));
        foreach ($expectedStatLabels as $label) {
            $this->assertContains($label, $statLabels, sprintf('No "%s" card on the admin home page', $label));
        }

        $blockTitles = $crawler->filter('.admin-home-block .card-header > span')->each(static fn (Crawler $node): string => trim($node->text()));
        foreach ($expectedBlockTitles as $title) {
            $this->assertContains($title, $blockTitles, sprintf('No "%s" block on the admin home page', $title));
        }

        $chartTitles = $crawler->filter('.admin-home-chart .card-header > span')->each(static fn (Crawler $node): string => trim($node->text()));
        foreach ($expectedChartTitles as $title) {
            $this->assertContains($title, $chartTitles, sprintf('No "%s" chart on the admin home page', $title));
        }

        return $crawler;
    }

    /**
     * The figures shown by a card of the admin home page, as displayed.
     *
     * @return array{total: string, periods: array<string, string>}
     */
    protected function getHomeStatFigures(Crawler $crawler, string $label): array
    {
        $card = $crawler->filter('.admin-home-stat')->reduce(static fn (Crawler $node): bool => $label === trim($node->filter('.admin-home-stat-label')->text('')));
        $this->assertCount(1, $card, sprintf('No "%s" card on the admin home page', $label));

        $periods = [];
        $card->filter('.admin-home-period')->each(static function (Crawler $node) use (&$periods): void {
            $periods[trim($node->filter('.admin-home-period-name')->text())] = trim($node->filter('.admin-home-period-value')->text());
        });

        return [
            'total' => trim($card->filter('.admin-home-stat-value')->text()),
            'periods' => $periods,
        ];
    }

    protected function doTestRealtimePage(): void
    {
        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $this->client->followRedirects();
        $path = static::getContainer()->get('router')->generate(RealtimeStatusController::ROUTE_NAME);
        $this->assertSame('/admin/realtime', $path);

        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter(sprintf('nav#main-menu a.ea-sidebar-item-link[href$="%s"]', $path)), 'No Realtime link in the admin menu');

        $crawler = $this->loadPage($path);
        $this->assertStringContainsString('Realtime (Sockudo)', $crawler->filter('title')->text());
        $this->assertStringContainsString('Disabled', (string) $this->client->getResponse()->getContent());
    }

    /**
     * The page is served under /admin only, and prints no credential of the application:
     * neither its environment nor the request variables.
     */
    protected function doTestPhpInfoPage(): void
    {
        $path = static::getContainer()->get('router')->generate(PhpInfoController::ROUTE_NAME);
        $this->assertSame('/admin/php-info', $path);

        // Outside /admin, the stateless API firewall would serve it to a bearer token
        $this->client->request('GET', '/php-info');
        $this->assertResponseStatusCodeSame(404);

        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $this->client->request('GET', $path);
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('PHP Version', $content);
        $this->assertStringNotContainsString('APP_SECRET', $content);
        $this->assertStringNotContainsString('ADMIN_CLIENT_SECRET', $content);
    }

    protected function doTestQueuesPage(): void
    {
        $router = static::getContainer()->get('router');
        // The test environment has no AMQP transport: no queue is listed nor can be inspected
        $inspectPath = $router->generate(QueuesListController::ROUTE_INSPECT, ['queue' => 'p1']);

        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $this->client->request('GET', $router->generate(QueuesListController::ROUTE_LIST));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('No RabbitMQ transport is configured', (string) $this->client->getResponse()->getContent());

        $this->client->request('POST', $inspectPath, ['token' => 'invalid']);
        $this->assertResponseStatusCodeSame(404);

        $this->client->request('GET', $inspectPath);
        $this->assertResponseStatusCodeSame(405);
    }

    private function explore(string $path): void
    {
        $crawler = $this->loadPage($path);

        // The detail, edit and delete row actions of the lists are icon buttons, labelled by their tooltip
        $rowActionSelectors = [];
        foreach (['detail', 'edit', 'delete'] as $name) {
            foreach (['a', 'button'] as $element) {
                $rowActionSelectors[] = sprintf('td.actions %s.action-%s', $element, $name);
            }
        }
        $crawler
            ->filter(implode(', ', $rowActionSelectors))
            ->each(function (Crawler $node) use ($path): void {
                $this->assertCount(0, $node->filter('.action-label'), sprintf('The "%s" row action has a text label on page: %s', $node->attr('class'), $path));
                $this->assertNotEmpty(trim((string) $node->attr('title')), sprintf('The "%s" row action has no title on page: %s', $node->attr('class'), $path));
            });

        $crawler
            ->filter('a.action-new')
            ->each(function ($node, $i) {
                if ('#' !== $href = $node->attr('href')) {
                    $this->loadPage($href);
                }
            });

        $crawler
            ->filter('a.action-permissions')
            ->each(function ($node, $i) {
                if ('#' !== $href = $node->attr('href')) {
                    $this->loadPage($href);
                }
            });
    }

    private function loadPage(string $path): Crawler
    {
        $crawler = $this->client->request('GET', $path);
        $response = $this->client->getResponse();
        if (200 !== $response->getStatusCode()) {
            echo $response->getContent();
        }
        $this->assertEquals(200, $response->getStatusCode(), 'On page: '.$path);

        return $crawler;
    }

    private function logIn(KernelBrowser $client): void
    {
        $user = $this->getAuthAdminUser();
        $client->loginUser($user, 'admin');
    }

    protected function getAuthAdminUser(): UserInterface
    {
        return new JwtUser(KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID), KeycloakClientTestMock::ADMIN_UID, 'admin', [
            JwtUser::ROLE_ADMIN,
        ]);
    }
}
