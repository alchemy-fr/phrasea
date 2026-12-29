<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use Alchemy\TestBundle\Helper\TestServicesTrait;
use App\Tests\Functional\DataboxTestTrait;
use Symfony\Component\DomCrawler\Crawler;

class IdFieldAdminTest extends AbstractDataboxAdminTestCase
{
    use DataboxTestTrait;
    use TestServicesTrait;

    /**
     * The tracking ID of an asset is set by whoever creates the asset: it is shown, and copied
     * to the clipboard, without ever being part of the script of the field.
     */
    public function testAnIdIsNeverWrittenIntoTheScriptOfItsField(): void
    {
        $trackingId = "x');alert(document.domain);//<b>";
        $asset = $this->createAsset(['no_flush' => true]);
        $asset->setTrackingId($trackingId);
        self::getEntityManager()->flush();

        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        $crawler = $this->client->request('GET', '/admin/asset/'.$asset->getId());
        $this->assertResponseIsSuccessful();

        // Attributes as the browser reads them, entities decoded
        $field = $crawler->filter('span[data-value]')->reduce(static fn (Crawler $node): bool => $trackingId === $node->attr('data-value'));
        $this->assertCount(1, $field, 'The tracking ID is not shown by its ID field');
        $this->assertSame(substr($trackingId, 0, 7), $field->attr('data-label'));
        $this->assertSame(substr($trackingId, 0, 7), trim($field->text()));
        $this->assertSame($trackingId, $field->attr('title'));

        $crawler->filter('[onclick]')->each(function (Crawler $node): void {
            $this->assertStringNotContainsString('alert', (string) $node->attr('onclick'));
        });
        $this->assertStringNotContainsString('//<b>', (string) $this->client->getResponse()->getContent());
    }
}
