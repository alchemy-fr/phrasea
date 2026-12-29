<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Alchemy\AdminBundle\Tests\AbstractAdminTestCase;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\MessengerBundle\Transport\TestTransport;
use Alchemy\TestBundle\Helper\FixturesTrait;
use App\Admin\Home\UploaderHomeCharts;
use App\Consumer\Handler\AssetConsumerNotify;
use App\Consumer\Handler\ResendPendingCommits;
use App\Consumer\TargetDeliveryReporter;
use App\Controller\Admin\GlobalPermissionsController;
use App\Entity\Asset;
use App\Entity\Commit;
use App\Entity\Target;
use App\Entity\TargetDeliveryError;
use App\Repository\TargetRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\KernelInterface;

class AdminTest extends AbstractAdminTestCase
{
    use FixturesTrait;

    /**
     * Restores the empty database at each boot, as the other functional tests expect.
     *
     * @param array<string, mixed> $options
     */
    protected static function bootKernel(array $options = []): KernelInterface
    {
        return static::bootKernelWithFixtures($options);
    }

    public function testAdmin(): void
    {
        $this->doTestAllPages();
    }

    public function testHomePage(): void
    {
        $this->doTestHomePage([
            'Commits',
            'Uploaded assets',
            'Uploaded volume',
            'Unacknowledged commits',
            'Targets',
            'Upload links',
            'Failed messages',
        ], [
            'Latest commits',
            'Latest upload links used',
        ], [
            UploaderHomeCharts::UPLOADS_TITLE,
            UploaderHomeCharts::FILE_TYPE_TITLE,
            UploaderHomeCharts::TARGET_TITLE,
        ]);
    }

    public function testHomePageActivity(): void
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $target = new Target();
        $target->setName('Home target');
        $target->setSlug('home-target');
        $target->setTargetUrl('http://localhost');
        $em->persist($target);

        $commit = new Commit();
        $commit->setTarget($target);
        $commit->setTotalSize(2048);
        $commit->setUserId(KeycloakClientTestMock::ADMIN_UID);
        $commit->setToken('secret_token');
        $em->persist($commit);

        foreach (['a.jpeg', 'b.jpeg'] as $name) {
            $asset = new Asset();
            $asset->setTarget($target);
            $asset->setMimeType('image/jpeg');
            $asset->setCommit($commit);
            $asset->setPath('a/b/'.$name);
            $asset->setSize(1024);
            $asset->setOriginalName($name);
            $asset->setUserId(KeycloakClientTestMock::ADMIN_UID);
            $em->persist($asset);
        }
        $em->flush();

        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $crawler = $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();

        $charts = $crawler->filter('.admin-home-chart');
        $this->assertCount(3, $charts);
        $this->assertCount(0, $charts->filter('.text-danger'), $charts->text(''));
        $configs = [];
        foreach ($charts as $node) {
            $chart = new Crawler($node);
            $configs[trim($chart->filter('.card-header > span')->text())] = json_decode((string) $chart->filter('canvas[data-chart]')->attr('data-chart'), true, 512, JSON_THROW_ON_ERROR);
        }
        $uploads = $configs[UploaderHomeCharts::UPLOADS_TITLE]['data']['datasets'];
        $this->assertSame(1, $uploads[0]['data'][29]);
        $this->assertSame(2048, $uploads[1]['data'][29]);
        $this->assertSame('line', $uploads[1]['type']);
        $this->assertSame(['Image'], $configs[UploaderHomeCharts::FILE_TYPE_TITLE]['data']['labels']);
        $this->assertSame([2], $configs[UploaderHomeCharts::FILE_TYPE_TITLE]['data']['datasets'][0]['data']);
        $this->assertSame(['Home target'], $configs[UploaderHomeCharts::TARGET_TITLE]['data']['labels']);
        $this->assertSame([1], $configs[UploaderHomeCharts::TARGET_TITLE]['data']['datasets'][0]['data']);

        $stats = $crawler->filter('.admin-home-stat');
        $this->assertStringContainsString('2.05 kB', $stats->eq(2)->text());
        $this->assertSame('24h 1', $stats->eq(0)->filter('.admin-home-period')->first()->text());

        $row = $crawler->filter('.admin-home-block')->first()->filter('tbody tr')->first();
        $this->assertStringContainsString('Home target', $row->text());
        $this->assertStringContainsString('2 assets, 2.05 kB', $row->text());
        $this->assertSame('admin (Test User)', trim($row->filter('td')->eq(3)->text()));
        $this->assertStringContainsString('Pending', $row->filter('.badge.text-bg-warning')->text());
        $this->assertStringContainsString($commit->getId(), (string) $row->filter('a')->attr('href'));
    }

    public function testTargetAuthorizationKeyIsNeverShown(): void
    {
        $key = 'k3y-n0t-sh0wn';
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $target = new Target();
        $target->setName('Keyed target');
        $target->setTargetUrl('https://example.com/upload');
        $target->setAuthorizationKey($key);
        $em->persist($target);
        $em->flush();
        $id = $target->getId();

        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $editUrl = static::getContainer()->get('router')->generate('easyadmin_target_edit', ['entityId' => $id]);

        $crawler = $this->client->request('GET', $editUrl);
        $this->assertResponseIsSuccessful();
        $input = $crawler->filter('input[name="Target[authorizationKey]"]');
        $this->assertSame('password', $input->attr('type'));
        $this->assertSame('', (string) $input->attr('value'));
        $this->assertStringNotContainsString($key, (string) $this->client->getResponse()->getContent());

        $getKey = function () use ($id): ?string {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();

            return $em->find(Target::class, $id)->getAuthorizationKey();
        };
        $save = function (array $values) use ($editUrl): void {
            $crawler = $this->client->request('GET', $editUrl);
            $this->client->submit($crawler->selectButton('Save changes')->form(), $values);
            $this->assertResponseRedirects();
        };

        $save(['Target[name]' => 'Renamed', 'Target[targetUrl]' => 'https://example.com/other-path']);
        $this->assertSame($key, $getKey());

        $save(['Target[authorizationKey]' => 'new-key']);
        $this->assertSame('new-key', $getKey());

        $save(['Target[targetUrl]' => 'https://elsewhere.example.com/upload']);
        $this->assertNull($getKey());

        $save(['Target[targetUrl]' => 'https://example.com/upload', 'Target[authorizationKey]' => 'moved-key']);
        $this->assertSame('moved-key', $getKey());
    }

    public function testATargetIsNotSavedWithoutTheTokenOfItsForm(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $target = new Target();
        $target->setName('Target');
        $target->setTargetUrl('https://example.com/upload');
        $em->persist($target);
        $em->flush();
        $id = $target->getId();

        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $editUrl = static::getContainer()->get('router')->generate('easyadmin_target_edit', ['entityId' => $id]);
        $getTargetUrl = function () use ($id): ?string {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->clear();

            return $em->find(Target::class, $id)->getTargetUrl();
        };

        $crawler = $this->client->request('GET', $editUrl);
        $this->assertResponseIsSuccessful();
        $this->assertNotSame('', (string) $crawler->filter('input[name="Target[_token]"]')->attr('value'));
        $form = $crawler->selectButton('Save changes')->form();

        // What a page of another site would post with the session of the admin
        $this->client->submit($form, [
            'Target[targetUrl]' => 'https://attacker.example.com/upload',
            'Target[_token]' => 'forged',
        ]);
        $this->assertFalse($this->client->getResponse()->isRedirection());
        $this->assertSame('https://example.com/upload', $getTargetUrl());

        $values = $form->getPhpValues();
        unset($values['Target']['_token']);
        $values['Target']['targetUrl'] = 'https://attacker.example.com/upload';
        $this->client->request('POST', $editUrl, $values);
        $this->assertFalse($this->client->getResponse()->isRedirection());
        $this->assertSame('https://example.com/upload', $getTargetUrl());

        $crawler = $this->client->request('GET', $editUrl);
        $this->client->submit($crawler->selectButton('Save changes')->form(), [
            'Target[targetUrl]' => 'https://example.com/other',
        ]);
        $this->assertResponseRedirects();
        $this->assertSame('https://example.com/other', $getTargetUrl());
    }

    public function testTriggerCommitAgain(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $target = new Target();
        $target->setName('Notified target');
        $target->setTargetUrl(null);
        $em->persist($target);

        $commit = new Commit();
        $commit->setTarget($target);
        $commit->setTotalSize(42);
        $commit->setUserId(KeycloakClientTestMock::ADMIN_UID);
        $commit->setToken('secret_token');
        $em->persist($commit);
        $em->flush();
        $id = $commit->getId();

        /** @var TestTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.p2');
        $queue = $transport->intercept();

        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $router = static::getContainer()->get('router');
        $this->client->request('GET', $router->generate('easyadmin_commit_trigger_again', ['entityId' => $id]));
        $this->assertResponseRedirects();

        $sent = iterator_to_array($queue->getSent());
        $this->assertCount(1, $sent);
        $this->assertInstanceOf(AssetConsumerNotify::class, $sent[0]->getMessage());
        $this->assertSame($id, $sent[0]->getMessage()->getId());

        $em->clear();
        $this->assertNotNull($em->find(Commit::class, $id)->getNotifyDispatchedAt());

        $this->client->request('GET', $router->generate('easyadmin_commit_detail', ['entityId' => $id]));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Target notified at', (string) $this->client->getResponse()->getContent());
    }

    public function testTriggerAgainDoesNotSendACommitToADisabledTarget(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $target = new Target();
        $target->setName('Disabled target');
        $target->setTargetUrl('https://example.com/upload');
        $target->setEnabled(false);
        $em->persist($target);

        $commit = new Commit();
        $commit->setTarget($target);
        $commit->setTotalSize(42);
        $commit->setUserId(KeycloakClientTestMock::ADMIN_UID);
        $commit->setToken('secret_token');
        $em->persist($commit);
        $em->flush();
        $id = $commit->getId();

        /** @var TestTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.p2');
        $queue = $transport->intercept();

        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $this->client->request('GET', static::getContainer()->get('router')->generate('easyadmin_commit_trigger_again', ['entityId' => $id]));
        $this->assertResponseRedirects();

        $this->assertSame([], iterator_to_array($queue->getSent()));
        $em->clear();
        $this->assertNull($em->find(Commit::class, $id)->getNotifyDispatchedAt());

        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('enable the target again', $crawler->filter('.alert-danger')->text());
    }

    public function testEnablingATargetDisabledByItsErrorsSendsItsPendingCommits(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $target = new Target();
        $target->setName('Refusing target');
        $target->setTargetUrl('https://example.com/upload');
        $target->setAuthorizationKey('wrong-key');
        $em->persist($target);

        $commit = new Commit();
        $commit->setTarget($target);
        $commit->setTotalSize(42);
        $commit->setUserId(KeycloakClientTestMock::ADMIN_UID);
        $commit->setToken('secret_token');
        $em->persist($commit);
        $em->persist(new TargetDeliveryError($target, $commit, 403, 'HTTP 403 Forbidden', 'Wrong <key>', false, 1));
        $em->flush();
        $id = $target->getId();

        $repository = static::getContainer()->get(TargetRepository::class);
        for ($i = 0; $i < TargetDeliveryReporter::MAX_CONSECUTIVE_ERRORS; ++$i) {
            $repository->incrementDeliveryErrorCount($id);
        }
        $this->assertTrue($repository->disableOnDeliveryErrors($id, TargetDeliveryReporter::MAX_CONSECUTIVE_ERRORS));
        $em->clear();

        // The interception of the messages does not outlive the kernel of a request
        $this->client->disableReboot();
        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $router = static::getContainer()->get('router');

        $crawler = $this->client->request('GET', $router->generate('easyadmin_target_index'));
        $this->assertResponseIsSuccessful();
        $row = $crawler->filter(sprintf('tr[data-id="%s"]', $id));
        $this->assertCount(1, $row);
        $this->assertStringContainsString('No owner', $row->text());

        $crawler = $this->client->request('GET', $router->generate('easyadmin_target_detail', ['entityId' => $id]));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Delivery errors in a row', $crawler->text());
        $this->assertStringContainsString('Disabled by errors at', $crawler->text());

        /** @var TestTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.p2');
        $queue = $transport->intercept();

        $crawler = $this->client->request('GET', $router->generate('easyadmin_target_edit', ['entityId' => $id]));
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[name="Target[deliveryErrorCount]"], [name="Target[disabledByErrorsAt]"]'), 'Read-only');
        $this->assertCount(1, $crawler->filter('select[name="Target[ownerId]"]'));
        $this->client->submit($crawler->selectButton('Save changes')->form(), [
            'Target[enabled]' => '1',
        ]);
        $this->assertResponseRedirects();

        $resent = array_values(array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), iterator_to_array($queue->getSent())),
            static fn (object $message): bool => $message instanceof ResendPendingCommits,
        ));
        $this->assertCount(1, $resent);
        $this->assertSame($id, $resent[0]->getTargetId());

        $em->clear();
        $target = $em->find(Target::class, $id);
        $this->assertTrue($target->isEnabled());
        $this->assertSame(0, $target->getDeliveryErrorCount());
        $this->assertNull($target->getDisabledByErrorsAt());
        $this->assertNull($target->getOwnerId());
        $this->assertSame('wrong-key', $target->getAuthorizationKey());

        // Saving the form again changes nothing the target URL would answer differently to
        $target->setOwnerId(KeycloakClientTestMock::USER_UID);
        $em->flush();
        $queue->reset();
        $crawler = $this->client->request('GET', $router->generate('easyadmin_target_edit', ['entityId' => $id]));
        $this->assertSame(KeycloakClientTestMock::USER_UID, $crawler->filter('select[name="Target[ownerId]"] option[selected]')->attr('value'));
        $this->client->submit($crawler->selectButton('Save changes')->form(), ['Target[name]' => 'Renamed']);
        $this->assertResponseRedirects();
        $this->assertSame([], iterator_to_array($queue->getSent()));
        $em->clear();
        $target = $em->find(Target::class, $id);
        $this->assertSame('Renamed', $target->getName());
        $this->assertSame(KeycloakClientTestMock::USER_UID, $target->getOwnerId());

        $crawler = $this->client->request('GET', $router->generate('easyadmin_target_index'));
        $this->assertStringNotContainsString('No owner', $crawler->filter(sprintf('tr[data-id="%s"]', $id))->text());
    }

    public function testDeliveryErrorsAreReadOnly(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $target = new Target();
        $target->setName('Refusing target');
        $target->setTargetUrl('https://example.com/upload');
        $em->persist($target);
        $error = new TargetDeliveryError($target, null, 403, 'HTTP 403 Forbidden', 'Wrong <key>', false, 1);
        $em->persist($error);
        $em->flush();
        $id = $error->getId();

        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $router = static::getContainer()->get('router');

        $crawler = $this->client->request('GET', $router->generate('easyadmin_target_delivery_error_index'));
        $this->assertResponseIsSuccessful();
        $row = $crawler->filter(sprintf('tr[data-id="%s"]', $id));
        $this->assertCount(1, $row);
        $this->assertStringContainsString('Refusing target', $row->text());
        $this->assertStringContainsString('HTTP 403 Forbidden', $row->text());
        $this->assertCount(0, $crawler->filter('.action-new, .action-edit, .action-delete'));

        $crawler = $this->client->request('GET', $router->generate('easyadmin_target_delivery_error_detail', ['entityId' => $id]));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Wrong <key>', $crawler->text());
        $this->assertCount(0, $crawler->filter('.action-edit, .action-delete'));

        $this->client->request('GET', $router->generate('easyadmin_target_delivery_error_edit', ['entityId' => $id]));
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('GET', $router->generate('easyadmin_target_delivery_error_new'));
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('POST', $router->generate('easyadmin_target_delivery_error_delete', ['entityId' => $id]));
        $this->assertResponseStatusCodeSame(403);

        $em->clear();
        $this->assertNotNull($em->find(TargetDeliveryError::class, $id));
    }

    public function testAssetCanBeViewedButNotEdited(): void
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $target = new Target();
        $target->setName('Asset target');
        $target->setSlug('asset-target');
        $target->setTargetUrl('http://localhost');
        $em->persist($target);

        $commit = new Commit();
        $commit->setTarget($target);
        $commit->setTotalSize(1024);
        $commit->setUserId(KeycloakClientTestMock::ADMIN_UID);
        $commit->setToken('secret_token');
        $em->persist($commit);

        $asset = new Asset();
        $asset->setTarget($target);
        $asset->setMimeType('image/jpeg');
        $asset->setCommit($commit);
        $asset->setPath('a/b/c.jpeg');
        $asset->setSize(1024);
        $asset->setOriginalName('c.jpeg');
        $asset->setUserId(KeycloakClientTestMock::ADMIN_UID);
        $em->persist($asset);
        $em->flush();
        $id = $asset->getId();

        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $crawler = $this->client->request('GET', sprintf('/admin/asset/%s', $id));
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('.action-edit'));
        $this->assertCount(1, $crawler->filter('.action-delete'));

        $this->client->request('GET', sprintf('/admin/asset/%s/edit', $id));
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/asset/new');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testRealtimePage(): void
    {
        $this->doTestRealtimePage();
    }

    public function testOAuthLogin(): void
    {
        $this->doTestOAuthLogin();
    }

    public function testPhpInfoPage(): void
    {
        $this->doTestPhpInfoPage();
    }

    public function testQueuesPage(): void
    {
        $this->doTestQueuesPage();
    }

    public function testGlobalPermissionPages(): void
    {
        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $router = static::getContainer()->get('router');

        foreach ([
            GlobalPermissionsController::ROUTE_FORM_SCHEMA => 'form_schema',
            GlobalPermissionsController::ROUTE_TARGET_DATA => 'target_params',
            GlobalPermissionsController::ROUTE_UPLOAD_LINK => 'upload_link',
        ] as $route => $objectType) {
            $this->client->request('GET', $router->generate($route));
            $this->assertResponseIsSuccessful($route);
            $this->assertStringContainsString('Permissions on all <b>'.$objectType.'</b>', (string) $this->client->getResponse()->getContent(), $route);
        }
    }
}
