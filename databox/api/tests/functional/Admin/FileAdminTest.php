<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use Alchemy\MessengerBundle\Transport\TestTransport;
use App\Consumer\Handler\File\ImportFile;
use App\Entity\Core\File;
use App\Entity\Core\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

class FileAdminTest extends AbstractDataboxAdminTestCase
{
    private InMemoryTransport $inMemory;
    private Workspace $workspace;

    public function setUp(): void
    {
        parent::setUp();
        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        // The kernel must survive the redirect, otherwise the intercepting
        // transport is rebuilt and forgets what was sent
        $this->client->disableReboot();

        /** @var TestTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.heavy');
        $this->inMemory = $transport->intercept();

        $this->workspace = new Workspace();
        $this->workspace->setName('Files');
        $this->workspace->setSlug('files');
        $this->workspace->setOwnerId('custom_owner');
        $this->getEntityManager()->persist($this->workspace);
        $this->getEntityManager()->flush();
    }

    public function testImportActionsAreOnlyShownForImportableFiles(): void
    {
        $pending = $this->createFile(File::STORAGE_URL, importPending: true);
        $notPending = $this->createFile(File::STORAGE_URL, importPending: false);
        $stored = $this->createFile(File::STORAGE_S3_MAIN, importPending: false);
        $storedPending = $this->createFile(File::STORAGE_S3_MAIN, importPending: true);
        $privateUrl = $this->createFile(File::STORAGE_URL, importPending: true, pathPublic: false);
        $privateUrlNotPending = $this->createFile(File::STORAGE_URL, importPending: false, pathPublic: false);

        $expected = [
            $pending => ['importFile' => 1, 'forceImportFile' => 0],
            $notPending => ['importFile' => 0, 'forceImportFile' => 1],
            $stored => ['importFile' => 0, 'forceImportFile' => 0],
            $storedPending => ['importFile' => 0, 'forceImportFile' => 0],
            $privateUrl => ['importFile' => 0, 'forceImportFile' => 0],
            $privateUrlNotPending => ['importFile' => 0, 'forceImportFile' => 0],
        ];

        $index = $this->loadPage('/admin/file');
        foreach ($expected as $id => $actions) {
            $row = $index->filter(sprintf('tr[data-id="%s"]', $id));
            $this->assertCount(1, $row, sprintf('file %s is listed', $id));
            $detail = $this->loadPage('/admin/file/'.$id);
            foreach ($actions as $action => $count) {
                $selector = sprintf('[data-action-name="%s"]', $action);
                $this->assertCount($count, $row->filter($selector), sprintf('"%s" on the row of file %s', $action, $id));
                $this->assertCount($count, $detail->filter($selector), sprintf('"%s" on the detail page of file %s', $action, $id));
            }
        }

        $this->assertSame('true', $index->filter(sprintf('tr[data-id="%s"] [data-action-name="forceImportFile"]', $notPending))->attr('data-action-confirmation'), '"Force import" asks for a confirmation');
        $this->assertSame([], $this->getDispatchedFileIds());
    }

    public function testImportPendingFile(): void
    {
        $id = $this->createFile(File::STORAGE_URL, importPending: true);

        $this->client->request('GET', $this->getRowActionUrl($id, 'importFile'));
        $this->assertResponseRedirects();
        // read before following the redirect: the next request resets the in-memory transport
        $this->assertSame([$id], $this->getDispatchedFileIds());
        $this->assertTrue($this->isImportPending($id));

        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString(sprintf('Import of file %s dispatched', $id), $crawler->filter('#flash-messages')->text());
    }

    public function testImportFileWithoutPendingImport(): void
    {
        $id = $this->createFile(File::STORAGE_URL, importPending: false);

        $this->client->request('GET', '/admin/file/'.$id.'/import');
        $this->assertResponseRedirects();
        $this->assertSame([], $this->getDispatchedFileIds());
        $this->assertFalse($this->isImportPending($id));

        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString(sprintf('File %s has no pending import', $id), $crawler->filter('#flash-messages')->text());
    }

    public function testForceImportMarksTheFileAsPending(): void
    {
        $id = $this->createFile(File::STORAGE_URL, importPending: false);

        $this->client->request('GET', $this->getRowActionUrl($id, 'forceImportFile'));
        $this->assertResponseRedirects();
        $this->assertSame([$id], $this->getDispatchedFileIds());
        $this->assertTrue($this->isImportPending($id));

        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString(sprintf('Import of file %s dispatched', $id), $crawler->filter('#flash-messages')->text());
    }

    public function testForceImportOfAPendingFileDispatchesNothing(): void
    {
        $id = $this->createFile(File::STORAGE_URL, importPending: true);

        $this->client->request('GET', '/admin/file/'.$id.'/force-import');
        $this->assertResponseRedirects();
        $this->assertSame([], $this->getDispatchedFileIds());

        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString(sprintf('File %s cannot be imported', $id), $crawler->filter('#flash-messages')->text());
    }

    public function testBatchImportDispatchesPendingFilesOnly(): void
    {
        [$pending1, $pending2, $notPending, $stored] = $this->createSelection();

        $this->postBatchAction('batchImportFile', [$pending1, $pending2, $notPending, $stored]);
        $this->assertResponseRedirects();
        $dispatched = $this->getDispatchedFileIds();
        sort($dispatched);
        $expected = [$pending1, $pending2];
        sort($expected);
        $this->assertSame($expected, $dispatched);
        $this->assertFalse($this->isImportPending($notPending));

        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('2 file(s) dispatched for import, 2 skipped', $crawler->filter('#flash-messages')->text());
    }

    public function testBatchForceImportDispatchesNotPendingFilesOnly(): void
    {
        [$pending1, $pending2, $notPending, $stored] = $this->createSelection();

        $this->postBatchAction('batchForceImportFile', [$pending1, $pending2, $notPending, $stored]);
        $this->assertResponseRedirects();
        $this->assertSame([$notPending], $this->getDispatchedFileIds());
        $this->assertTrue($this->isImportPending($notPending));
        $this->assertFalse($this->isImportPending($stored));

        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('1 file(s) dispatched for import, 3 skipped', $crawler->filter('#flash-messages')->text());
    }

    public function testBatchImportWithoutEligibleFile(): void
    {
        $notPending = $this->createFile(File::STORAGE_URL, importPending: false);

        $this->postBatchAction('batchImportFile', [$notPending]);
        $this->assertResponseRedirects();
        $this->assertSame([], $this->getDispatchedFileIds());

        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('No file to import', $crawler->filter('#flash-messages')->text());
    }

    public function testBatchImportRejectsInvalidCsrfToken(): void
    {
        $ids = $this->createSelection();

        $this->postBatchAction('batchImportFile', $ids, csrfToken: 'invalid');
        $this->assertResponseRedirects();
        $this->assertSame([], $this->getDispatchedFileIds());

        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('Invalid CSRF token', $crawler->filter('#flash-messages')->text());
    }

    public function testBatchForceImportRejectsAnotherEntity(): void
    {
        $ids = $this->createSelection();

        $this->postBatchAction('batchForceImportFile', $ids, entityFqcn: \stdClass::class);
        $this->assertResponseStatusCodeSame(400);
        $this->assertSame([], $this->getDispatchedFileIds());
        $this->assertFalse($this->isImportPending($ids[2]));
    }

    /**
     * @return array{string, string, string, string} two pending files, a file not meant to be imported, a stored file
     */
    private function createSelection(): array
    {
        return [
            $this->createFile(File::STORAGE_URL, importPending: true),
            $this->createFile(File::STORAGE_URL, importPending: true),
            $this->createFile(File::STORAGE_URL, importPending: false),
            $this->createFile(File::STORAGE_S3_MAIN, importPending: false),
        ];
    }

    /**
     * @param list<string> $ids
     */
    private function postBatchAction(string $actionName, array $ids, ?string $csrfToken = null, string $entityFqcn = File::class): void
    {
        $button = $this->loadPage('/admin/file')->filter(sprintf('[data-action-name="%s"]', $actionName));
        $this->assertCount(1, $button, sprintf('the "%s" batch action is on the list page', $actionName));

        $this->client->request('POST', $button->attr('data-action-url'), [
            'batchActionName' => $actionName,
            'entityFqcn' => $entityFqcn,
            'batchActionEntityIds' => $ids,
            'batchActionCsrfToken' => $csrfToken ?? $button->attr('data-action-csrf-token'),
        ]);
    }

    private function getRowActionUrl(string $id, string $actionName): string
    {
        $link = $this->loadPage('/admin/file')->filter(sprintf('tr[data-id="%s"] a[data-action-name="%s"]', $id, $actionName));
        $this->assertCount(1, $link, sprintf('the "%s" action is on the row of file %s', $actionName, $id));

        return $link->attr('href');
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

    private function createFile(string $storage, bool $importPending, bool $pathPublic = true): string
    {
        $file = new File();
        $file->setWorkspace($this->workspace);
        $file->setStorage($storage);
        $file->setPath(File::STORAGE_URL === $storage ? 'https://example.com/'.uniqid().'.jpg' : 'test/'.uniqid().'.jpg');
        $file->setPathPublic($pathPublic);
        $file->setImportPending($importPending);
        $em = $this->getEntityManager();
        $em->persist($file);
        $em->flush();

        return $file->getId();
    }

    private function isImportPending(string $id): bool
    {
        $em = $this->getEntityManager();
        $em->clear();

        $file = $em->find(File::class, $id);
        $this->assertInstanceOf(File::class, $file);

        return $file->isImportPending();
    }

    /**
     * @return list<string>
     */
    private function getDispatchedFileIds(): array
    {
        $ids = [];
        foreach ($this->inMemory->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof ImportFile) {
                $ids[] = $message->getFileId();
            }
        }

        return $ids;
    }

    private function getEntityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
