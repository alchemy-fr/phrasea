<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Core\FaceRecognition;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\ESBundle\Listener\DeferredIndexListener;
use Alchemy\StorageBundle\Storage\FileStorageManager;
use App\Attribute\Type\EntityAttributeType;
use App\Doctrine\Delete\AssetDelete;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Entity\Core\File;
use App\Entity\Core\ImageSet;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Entity\Integration\WorkspaceIntegration;
use App\Entity\Traits\AssetAnnotationsInterface;
use App\Integration\Core\FaceRecognition\FaceDetectionLock;
use App\Integration\Core\FaceRecognition\FaceIndex;
use App\Integration\Core\FaceRecognition\FaceManager;
use App\Integration\Core\FaceRecognition\FacePhotoCropper;
use App\Integration\Core\FaceRecognition\FaceRecognitionAnalyzer;
use App\Integration\Core\FaceRecognition\FaceRecognitionClient;
use App\Integration\Core\FaceRecognition\FaceRecognitionIntegration;
use App\Integration\Core\FaceRecognition\Message\FaceRecognitionAnalyze;
use App\Integration\Core\FaceRecognition\Message\FaceRecognitionAnalyzeHandler;
use App\Integration\Core\FaceRecognition\Message\FaceRecognitionPhoto;
use App\Integration\Core\FaceRecognition\Message\FaceRecognitionPhotoHandler;
use App\Integration\IntegrationConfig;
use App\Integration\IntegrationManager;
use App\Repository\Core\AttributeRepository;
use App\Service\Storage\FileManager;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Attribute\AttributeApiTestTrait;
use App\Tests\Functional\Api\ImageUploadTestTrait;
use App\Tests\Functional\Face\FaceRecognitionClientMock;
use App\Tests\Functional\InterceptedTransports;
use App\Tests\Functional\Search\SearchTestTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Faces are values of the configured entity attribute, persons are the entities of its list.
 */
class FaceRecognitionIntegrationTest extends AbstractDataboxTestCase
{
    use AttributeApiTestTrait;
    use ImageUploadTestTrait;
    use SearchTestTrait;

    private const string FIXTURE_IMAGE = __DIR__.'/../../../../fixtures/files/alchemy.png';

    private const array BOX_LEFT = ['x' => 0.1, 'y' => 0.2, 'w' => 0.2, 'h' => 0.3];
    private const array BOX_RIGHT = ['x' => 0.6, 'y' => 0.2, 'w' => 0.2, 'h' => 0.3];

    private const array ALICE = [1.0, 0.0, 0.0, 0.0];
    private const array ALICE_LOOKALIKE = [0.95, 0.05, 0.0, 0.0];
    private const array BOB = [0.0, 1.0, 0.0, 0.0];
    private const array STRANGER = [0.0, 0.0, 1.0, 0.0];

    private Workspace $workspace;
    private EntityList $list;
    private AttributeDefinition $definition;

    public function testDetectNameRecognizeAndPropagate(): void
    {
        $em = self::getEntityManager();
        $this->setUpScene();
        $config = $this->createConfig(['matchThreshold' => 0.6]);

        $analyzer = self::getService(FaceRecognitionAnalyzer::class);
        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);
        $faceManager = self::getService(FaceManager::class);

        $groupPhoto = $this->createImageAsset();
        $otherPhoto = $this->createImageAsset();

        // 1. Detection keeps confident faces only; nobody is known yet: one pending person per face
        $client->setFaces([
            self::face(self::BOX_LEFT, self::ALICE),
            self::face(self::BOX_RIGHT, self::BOB),
            self::face(['x' => 0.4, 'y' => 0.8, 'w' => 0.1, 'h' => 0.1], self::STRANGER, 0.2),
        ]);
        $faces = $analyzer->analyze($groupPhoto, $config);
        $this->assertNotNull($faces);
        $this->assertCount(2, $faces);
        $this->assertCount(1, $client->getCalls());
        [$leftFace, $rightFace] = $faces;
        foreach ($faces as $face) {
            $annotations = $face->getAssetAnnotations() ?? [];
            $this->assertCount(1, $annotations, 'One annotation per face');
            $this->assertSame(AssetAnnotationsInterface::TYPE_FACE, $annotations[0]['type']);
        }
        $this->assertSame(self::BOX_LEFT, self::boxOf($leftFace));
        $this->assertSame(self::BOX_RIGHT, self::boxOf($rightFace));
        $this->assertSame(Attribute::ORIGIN_MACHINE, $leftFace->getOrigin());
        $this->assertSame(FaceRecognitionIntegration::getName(), $leftFace->getOriginVendor());
        $this->assertSame(self::vector(self::ALICE), $leftFace->getEmbedding()['v']);
        $unknownAlice = $this->person($leftFace);
        $unknownBob = $this->person($rightFace);
        $this->assertNotSame($unknownAlice->getId(), $unknownBob->getId(), 'Different persons');
        $this->assertSame(AttributeEntity::STATUS_PENDING, $unknownAlice->getStatus());
        $this->assertStringStartsWith('Unknown person · ', $unknownAlice->getValue());
        $this->assertSame($this->list->getId(), $unknownAlice->getListId());

        // 2. A user names the left face through the attribute API: the face becomes a reference
        //    and the pending person it came from disappears
        $alice = $this->createEntity($this->list(), 'Alice');
        $this->api('PATCH', '/attributes/'.$leftFace->getId(), KeycloakClientTestMock::ADMIN_UID, ['value' => $alice->getId()]);
        $this->assertResponseStatusCodeSame(200);
        $em->clear();
        $leftFace = $em->find(Attribute::class, $leftFace->getId());
        $this->assertSame($alice->getId(), $leftFace->getValue());
        $this->assertSame(Attribute::ORIGIN_HUMAN, $leftFace->getOrigin());
        $this->assertSame(KeycloakClientTestMock::ADMIN_UID, $leftFace->getOriginUserId());
        $this->assertSame(1.0, $leftFace->getConfidence());
        $this->assertNull($em->find(AttributeEntity::class, $unknownAlice->getId()), 'The orphan unknown person is removed');
        $this->assertNotNull($em->find(AttributeEntity::class, $unknownBob->getId()), 'The other unknown person stays');

        // 3. Another asset with a look-alike of Alice and a stranger: Alice is recognized, the stranger starts a new person
        $client->setFaces([
            self::face(self::BOX_LEFT, self::ALICE_LOOKALIKE),
            self::face(self::BOX_RIGHT, self::STRANGER),
        ]);
        $faces = $analyzer->analyze($otherPhoto, $config);
        $this->assertCount(2, $faces);
        [$lookalike, $strangerFace] = $faces;
        $this->assertSame($alice->getId(), $lookalike->getValue());
        $this->assertSame(Attribute::ORIGIN_MACHINE, $lookalike->getOrigin());
        $this->assertGreaterThanOrEqual(0.6, $lookalike->getConfidence());
        $this->assertLessThan(1.0, $lookalike->getConfidence());
        $unknownStranger = $this->person($strangerFace);
        $this->assertSame(AttributeEntity::STATUS_PENDING, $unknownStranger->getStatus());
        $this->assertNotSame($unknownBob->getId(), $unknownStranger->getId());

        // 4. Re-running the detection on the group photo keeps what the user said
        $client->setFaces([
            self::face(self::BOX_LEFT, self::ALICE),
            self::face(self::BOX_RIGHT, self::BOB),
        ]);
        $faces = $analyzer->analyze($groupPhoto, $config);
        $this->assertCount(2, $faces);
        $this->assertSame($alice->getId(), $faces[0]->getValue());
        $this->assertSame(Attribute::ORIGIN_HUMAN, $faces[0]->getOrigin());
        $this->assertSame(KeycloakClientTestMock::ADMIN_UID, $faces[0]->getOriginUserId());
        $this->assertSame($unknownBob->getId(), $faces[1]->getValue(), 'The unknown face joins its pending person again');
        $this->assertCount(2, $this->getFaces($groupPhoto), 'Previous faces are replaced');
        $leftFace = $faces[0];

        // 5. A user names Bob: nobody else looks like him, nothing else changes
        $bob = $this->createEntity($this->list(), 'Bob');
        $this->api('PATCH', '/attributes/'.$faces[1]->getId(), KeycloakClientTestMock::ADMIN_UID, ['value' => $bob->getId()]);
        $this->assertResponseStatusCodeSame(200);
        $em->clear();
        $bobFace = $em->find(Attribute::class, $faces[1]->getId());
        $this->assertSame(0, $faceManager->propagate($bobFace, $config));
        $this->assertNull($em->find(AttributeEntity::class, $unknownBob->getId()));

        // 6. Alice gets a second look-alike recognized from her reference: propagation moves a
        //    face of a pending person, never a face a user named
        $strangerFace = $em->find(Attribute::class, $strangerFace->getId());
        $strangerFace->setEmbedding(['m' => 'mock', 'v' => self::vector(self::ALICE_LOOKALIKE)]);
        $em->flush();
        // An embedding never changes otherwise: nothing else sends it to the face index again
        self::getService(FaceIndex::class)->update([$strangerFace]);
        $leftFace = $em->find(Attribute::class, $leftFace->getId());
        $this->assertSame(1, $faceManager->propagate($leftFace, $config));
        $em->clear();
        $this->assertSame($alice->getId(), $em->find(Attribute::class, $strangerFace->getId())->getValue());
        $this->assertNull($em->find(AttributeEntity::class, $unknownStranger->getId()), 'The emptied unknown person is removed');
        $this->assertSame($bob->getId(), $em->find(Attribute::class, $bobFace->getId())->getValue(), 'Bob stays Bob');

        // 7. Homonyms: another Alice, told apart by her note, is a distinct person for the recognition
        $otherAlice = $this->createEntity($this->list(), 'Alice');
        $otherAlice->setNote('the photographer');
        $em->flush();
        $this->api('PATCH', '/attributes/'.$strangerFace->getId(), KeycloakClientTestMock::ADMIN_UID, ['value' => $otherAlice->getId()]);
        $this->assertResponseStatusCodeSame(200);
        $em->clear();
        $this->assertSame($otherAlice->getId(), $em->find(Attribute::class, $strangerFace->getId())->getValue());
        $this->assertSame(Attribute::ORIGIN_HUMAN, $em->find(Attribute::class, $strangerFace->getId())->getOrigin());

        // 8. Deleting a face through the API forgets it
        $this->api('DELETE', '/attributes/'.$strangerFace->getId(), KeycloakClientTestMock::ADMIN_UID);
        $this->assertResponseStatusCodeSame(204);
        $em->clear();
        $this->assertCount(1, $this->getFaces($otherPhoto));

        // 9. Relinking from scratch: the look-alike still belongs to Alice, the named faces are untouched
        $this->assertSame(0, $faceManager->relink($config));
        $em->clear();
        $this->assertSame($alice->getId(), $em->find(Attribute::class, $lookalike->getId())->getValue());
        $this->assertSame(Attribute::ORIGIN_HUMAN, $em->find(Attribute::class, $bobFace->getId())->getOrigin());
    }

    public function testDetectionGivesTheUnknownPersonThePhotoOfItsFace(): void
    {
        $this->setUpScene();
        $config = $this->createConfig();
        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);
        $transport = self::interceptImageMessages();

        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE)]);
        $face = self::getService(FaceRecognitionAnalyzer::class)->analyze($this->createImageAsset(), $config)[0];
        $person = (string) $face->getValue();
        $messages = self::sentPhotoMessages($transport);
        $this->assertSame([$person], array_map(fn (FaceRecognitionPhoto $m): string => $m->getEntityId(), $messages));
        $this->assertNull($this->photoOf($person), 'Nothing is done before the message is handled');

        $transport->reset();
        $handler = self::getService(FaceRecognitionPhotoHandler::class);
        $handler($messages[0]);

        $photo = $this->photoOf($person);
        $this->assertInstanceOf(ImageSet::class, $photo);
        $this->assertTrue($photo->isAuto());
        $this->assertSame($face->getId(), $photo->getSourceAttributeId());
        $this->assertSame($this->workspace->getId(), $photo->getWorkspace()->getId());
        $original = $photo->getImageFile();
        $this->assertSame('image/jpeg', $original->getType());
        [$width, $height] = getimagesize(self::FIXTURE_IMAGE);
        $side = FacePhotoCropper::square(self::BOX_LEFT, $width, $height)['side'];
        $this->assertGreaterThan(1, $side);
        $this->assertSame([$side, $side], self::storedImageSize($original), 'Square framing around the face');
        $processed = self::sentProcessImageSetMessages($transport);
        $this->assertCount(1, $processed);
        $this->assertSame($photo->getId(), $processed[0]->getImageSetId());

        // Handled again: nothing changes
        $handler($messages[0]);
        $this->assertSame($photo->getId(), $this->photoOf($person)->getId());
    }

    public function testAnAutoPhotoIsReplacedByANamedFaceOrWhenItsFaceIsGoneOnly(): void
    {
        $this->setUpScene();
        $config = $this->createConfig(['matchThreshold' => 0.6]);
        $analyzer = self::getService(FaceRecognitionAnalyzer::class);
        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);
        $transport = self::interceptImageMessages();

        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE)]);
        $first = $analyzer->analyze($this->createImageAsset(), $config)[0];
        $person = (string) $first->getValue();
        $this->handlePhotoMessages($transport);
        $photo = $this->photoOf($person);
        $this->assertSame($first->getId(), $photo->getSourceAttributeId());
        $photoFiles = self::imageFilesOf($photo);

        // 1. A more confident face recognized by the machine does not replace it
        $client->setFaces([self::face(self::BOX_RIGHT, self::ALICE_LOOKALIKE)]);
        $second = $analyzer->analyze($this->createImageAsset(), $config)[0];
        $this->assertSame($person, (string) $second->getValue());
        $this->assertGreaterThan($first->getConfidence(), $second->getConfidence());
        $this->handlePhotoMessages($transport);
        $this->assertSame($photo->getId(), $this->photoOf($person)->getId());

        // 2. A face named by a user does: the previous photo and its files are removed
        $client->setFaces([self::face(self::BOX_LEFT, self::STRANGER)]);
        $third = $analyzer->analyze($this->createImageAsset(), $config)[0];
        $this->handlePhotoMessages($transport);
        $em = self::getEntityManager();
        $third = $em->find(Attribute::class, $third->getId());
        $third->setValue($person);
        self::getService(FaceManager::class)->confirm($third, KeycloakClientTestMock::ADMIN_UID);
        $em->flush();
        self::stopInterceptingImageMessages();
        self::getService(FaceRecognitionPhotoHandler::class)(new FaceRecognitionPhoto($person, $config->getIntegrationId()));
        $named = $this->photoOf($person);
        $this->assertNotSame($photo->getId(), $named->getId());
        $this->assertSame($third->getId(), $named->getSourceAttributeId());
        $this->assertNull(self::getEntityManager()->find(ImageSet::class, $photo->getId()));
        $this->assertImageFilesAreDeleted($photoFiles);
        $namedFiles = self::imageFilesOf($named);
        $this->assertCount(2, $namedFiles, 'Processed like an uploaded image');

        // 3. Deleting its face gives the person the photo of its best face left
        $em = self::getEntityManager();
        $em->remove($em->find(Attribute::class, $third->getId()));
        $em->flush();
        $rebuilt = $this->photoOf($person);
        $this->assertNotSame($named->getId(), $rebuilt->getId());
        $this->assertSame($second->getId(), $rebuilt->getSourceAttributeId());
        $this->assertNull(self::getEntityManager()->find(ImageSet::class, $named->getId()));
        $this->assertImageFilesAreDeleted($namedFiles);
    }

    public function testAPhotoUploadedByAUserIsNeverReplaced(): void
    {
        $this->setUpScene();
        $config = $this->createConfig();
        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);
        $transport = self::interceptImageMessages();

        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE)]);
        $face = self::getService(FaceRecognitionAnalyzer::class)->analyze($this->createImageAsset(), $config)[0];
        $person = (string) $face->getValue();
        $uploaded = $this->attachImage($person);
        $this->handlePhotoMessages($transport);
        $this->assertSame($uploaded->getId(), $this->photoOf($person)->getId());
        $this->assertFalse($this->photoOf($person)->isAuto());

        // Even once a user named its face
        $em = self::getEntityManager();
        self::getService(FaceManager::class)->confirm($em->find(Attribute::class, $face->getId()), KeycloakClientTestMock::ADMIN_UID);
        $em->flush();
        self::getService(FaceRecognitionPhotoHandler::class)(new FaceRecognitionPhoto($person, $config->getIntegrationId()));
        $this->assertSame($uploaded->getId(), $this->photoOf($person)->getId());
    }

    public function testNoPhotoWhenAutoPhotoIsDisabled(): void
    {
        $this->setUpScene();
        $config = $this->createConfig(['autoPhoto' => false]);
        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);

        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE)]);
        $face = self::getService(FaceRecognitionAnalyzer::class)->analyze($this->createImageAsset(), $config)[0];
        $person = (string) $face->getValue();
        $this->assertNull($this->photoOf($person));
        self::getService(FaceRecognitionPhotoHandler::class)(new FaceRecognitionPhoto($person, $config->getIntegrationId()));
        $this->assertNull($this->photoOf($person));
        $this->assertSame([], self::getEntityManager()->getRepository(ImageSet::class)->findAll());
    }

    public function testApprovingAPendingPersonAsksForItsPhoto(): void
    {
        $httpClient = static::createClient();
        $httpClient->disableReboot();
        $this->setUpScene();
        $config = $this->createConfig();
        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);
        $transport = self::interceptImageMessages();

        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE)]);
        $face = self::getService(FaceRecognitionAnalyzer::class)->analyze($this->createImageAsset(), $config)[0];
        $person = (string) $face->getValue();
        $transport->reset();

        $httpClient->request('PATCH', '/attribute-entities/'.$person, [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
                'Content-Type' => 'application/merge-patch+json',
            ],
            'json' => ['value' => 'Alice', 'status' => AttributeEntity::STATUS_APPROVED],
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame([$person], array_map(fn (FaceRecognitionPhoto $m): string => $m->getEntityId(), self::sentPhotoMessages($transport)));
    }

    public function testMergingAsksForThePhotoOfTheMainPersonAndKeepsItsUploadedPhoto(): void
    {
        $httpClient = static::createClient();
        $httpClient->disableReboot();
        $this->setUpScene();
        $config = $this->createConfig();
        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);
        $transport = self::interceptImageMessages();

        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE)]);
        $face = self::getService(FaceRecognitionAnalyzer::class)->analyze($this->createImageAsset(), $config)[0];
        $unknown = (string) $face->getValue();
        $alice = $this->createEntity($this->list(), 'Alice');
        $uploaded = $this->attachImage($alice->getId());
        $transport->reset();

        $httpClient->request('PUT', '/attribute-entities/'.$alice->getId().'/merge', [
            'headers' => ['Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID)],
            'json' => ['ids' => [$unknown]],
        ]);
        $this->assertResponseIsSuccessful();
        $em = self::getEntityManager();
        $em->clear();
        $this->assertSame($alice->getId(), (string) $em->find(Attribute::class, $face->getId())->getValue());
        $this->assertSame([$alice->getId()], array_map(fn (FaceRecognitionPhoto $m): string => $m->getEntityId(), self::sentPhotoMessages($transport)));

        $this->handlePhotoMessages($transport);
        $this->assertSame($uploaded->getId(), $this->photoOf($alice->getId())->getId());
    }

    public function testPhotosCommandQueuesThePersonsWithoutAPhotoOrWithAnAutomaticOne(): void
    {
        $this->setUpScene();
        $this->createIntegration();
        $none = $this->createEntity($this->list, 'No photo');
        $uploaded = $this->createEntity($this->list, 'Uploaded photo');
        $this->attachImage($uploaded->getId());
        $auto = $this->createEntity($this->list, 'Automatic photo');
        $this->attachImage($auto->getId(), '2f1c7f0e-0b0a-4b6e-9a51-3c1b4f8f0a99');
        $this->createEntity($this->createEntityList(['name' => 'Places', 'workspace' => $this->workspace]), 'Elsewhere');
        $transport = self::interceptImageMessages();

        $tester = new CommandTester((new Application(self::$kernel))->find('app:face-recognition:photos'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $this->assertEqualsCanonicalizing(
            [$none->getId(), $auto->getId()],
            array_map(fn (FaceRecognitionPhoto $m): string => $m->getEntityId(), self::sentPhotoMessages($transport)),
        );
    }

    public function testIndexCommandDetectsTheFacesSynchronously(): void
    {
        $this->setUpScene();
        $this->createIntegration();
        $group = $this->createImageAsset();
        $portrait = $this->createImageAsset();
        $noImage = $this->createAsset(['workspace' => $this->workspace]);

        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);
        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE), self::face(self::BOX_RIGHT, self::BOB)]);

        $tester = new CommandTester((new Application(self::$kernel))->find('app:face-recognition:index'));
        $tester->execute(['--sync' => true, '--workspace' => $this->workspace->getId()]);
        $tester->assertCommandIsSuccessful();

        $display = $tester->getDisplay();
        $this->assertStringContainsString($group->getId().' 2 face(s)', $display);
        $this->assertStringContainsString($portrait->getId().' 2 face(s)', $display);
        $this->assertStringContainsString($noImage->getId().' skipped', $display);
        $this->assertStringContainsString('3 asset(s) processed', $display);
        $this->assertCount(2, $this->getFaces($group));
        $this->assertCount(2, $this->getFaces($portrait));
        $this->assertCount(0, $this->getFaces($noImage));
    }

    public function testApprovingAnUnknownPersonMakesItsBestFaceAReference(): void
    {
        $em = self::getEntityManager();
        $this->setUpScene();
        $config = $this->createConfig(['matchThreshold' => 0.6]);
        $analyzer = self::getService(FaceRecognitionAnalyzer::class);
        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);

        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE, 0.7)]);
        $first = $analyzer->analyze($this->createImageAsset(), $config)[0];
        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE_LOOKALIKE, 0.9)]);
        $second = $analyzer->analyze($this->createImageAsset(), $config)[0];
        $this->assertSame($first->getValue(), $second->getValue(), 'Look-alikes share their pending person');
        $unknown = $this->person($first);
        $this->assertSame(AttributeEntity::STATUS_PENDING, $unknown->getStatus());

        // Pending persons are listed to the attribute editors of the workspace, so that they can name them,
        // with their usage counted in the asset index
        self::bootSearch(static::$kernel);
        $response = $this->api('GET', '/attribute-entities', KeycloakClientTestMock::ADMIN_UID, options: ['query' => ['list' => $this->list->getId(), 'status' => AttributeEntity::STATUS_PENDING, 'usage' => 1]]);
        $this->assertResponseStatusCodeSame(200);
        $member = $response->toArray()['member'];
        $this->assertCount(1, $member);
        $this->assertSame($unknown->getId(), $member[0]['id']);
        $this->assertSame(['attributes' => 2, 'humanAttributes' => 0], $member[0]['usage']);

        // Naming the person = renaming and approving the entity: its most confident face becomes the reference
        $this->api('PATCH', '/attribute-entities/'.$unknown->getId(), KeycloakClientTestMock::ADMIN_UID, ['value' => 'Alice', 'status' => AttributeEntity::STATUS_APPROVED]);
        $this->assertResponseStatusCodeSame(200);
        $em->clear();
        $this->assertSame('Alice', $em->find(AttributeEntity::class, $unknown->getId())->getValue());
        $this->assertSame(Attribute::ORIGIN_HUMAN, $em->find(Attribute::class, $second->getId())->getOrigin());
        $this->assertSame(KeycloakClientTestMock::ADMIN_UID, $em->find(Attribute::class, $second->getId())->getOriginUserId());
        $this->assertSame(Attribute::ORIGIN_MACHINE, $em->find(Attribute::class, $first->getId())->getOrigin());

        // The faces of a person are listed through the attributes of the definition
        $response = $this->api('GET', '/attributes', KeycloakClientTestMock::ADMIN_UID, options: ['query' => ['definition' => $this->definition->getId(), 'value' => $unknown->getId(), 'origin' => 'human']]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame([$second->getId()], array_column($response->toArray()['member'], 'id'));
    }

    public function testIncompleteIntegrationDoesNotBlockApprovingEntities(): void
    {
        $em = self::getEntityManager();
        $this->setUpScene();
        $integration = $this->createIntegration();
        $integration->setConfig([]);
        $em->flush();

        $entity = $this->createEntity($this->list, 'Alice', ['status' => AttributeEntity::STATUS_PENDING]);
        $this->api('PATCH', '/attribute-entities/'.$entity->getId(), KeycloakClientTestMock::ADMIN_UID, ['status' => AttributeEntity::STATUS_APPROVED]);
        $this->assertResponseStatusCodeSame(200);
        $em->clear();
        $this->assertSame(AttributeEntity::STATUS_APPROVED, $em->find(AttributeEntity::class, $entity->getId())->getStatus());
    }

    public function testEveryFaceIsANewPersonWithoutThreshold(): void
    {
        $this->setUpScene();
        $config = $this->createConfig(['matchThreshold' => 0]);

        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);
        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE), self::face(self::BOX_RIGHT, self::ALICE)]);
        $faces = self::getService(FaceRecognitionAnalyzer::class)->analyze($this->createImageAsset(), $config);
        $this->assertCount(2, $faces);
        $this->assertNotSame($faces[0]->getValue(), $faces[1]->getValue());
    }

    public function testAFaceTheDatabaseNoLongerHasIsNotRecognized(): void
    {
        $em = self::getEntityManager();
        $this->setUpScene();
        $config = $this->createConfig(['matchThreshold' => 0.6]);

        $analyzer = self::getService(FaceRecognitionAnalyzer::class);
        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);

        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE)]);
        [$aliceFace] = $analyzer->analyze($this->createImageAsset(), $config);
        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE_LOOKALIKE)]);
        [$recognized] = $analyzer->analyze($this->createImageAsset(), $config);
        $this->assertSame($aliceFace->getValue(), $recognized->getValue(), 'Recognized through the face index');

        // Deleted by a DQL query: the face index still holds both faces
        $em->createQueryBuilder()
            ->delete(Attribute::class, 'a')
            ->andWhere('a.id IN (:ids)')
            ->setParameter('ids', [$aliceFace->getId(), $recognized->getId()])
            ->getQuery()
            ->execute();
        $em->clear();

        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE)]);
        [$face] = $analyzer->analyze($this->createImageAsset(), $config);
        $this->assertNotSame($aliceFace->getValue(), $face->getValue(), 'A new unknown person');
    }

    public function testAFaceOfATrashedAssetStillRecognizesItsPersonButIsNeverItsReference(): void
    {
        $em = self::getEntityManager();
        $this->setUpScene();
        $config = $this->createConfig(['matchThreshold' => 0.6]);

        $analyzer = self::getService(FaceRecognitionAnalyzer::class);
        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);

        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE, 1.0)]);
        $trashed = $this->createImageAsset();
        [$trashedFace] = $analyzer->analyze($trashed, $config);
        $em->find(Asset::class, $trashed->getId())->setDeletedAt(new \DateTimeImmutable());
        $em->flush();

        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE_LOOKALIKE)]);
        [$recognized] = $analyzer->analyze($this->createImageAsset(), $config);
        $this->assertSame($trashedFace->getValue(), $recognized->getValue(), 'Recognized from the trashed asset');

        $reference = self::getService(FaceManager::class)->markReference($this->person($recognized), $config, KeycloakClientTestMock::USER_UID);
        $this->assertSame($recognized->getId(), $reference?->getId(), 'The most confident face is in the trash');
    }

    public function testTheFacesOfADeletedAssetLeaveTheFaceIndex(): void
    {
        $this->setUpScene();
        $config = $this->createConfig(['matchThreshold' => 0.6]);

        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);
        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE)]);
        $asset = $this->createImageAsset();
        [$face] = self::getService(FaceRecognitionAnalyzer::class)->analyze($asset, $config);
        $definitionId = $face->getDefinition()->getId();

        $faceIndex = self::getService(FaceIndex::class);
        $this->assertSame([$face->getId()], $faceIndex->findNearest($definitionId, self::vector(self::ALICE), 0.6));

        self::getEntityManager()->clear();
        self::getService(AssetDelete::class)->deleteAssets([$asset->getId()]);
        $this->assertSame([], $faceIndex->findNearest($definitionId, self::vector(self::ALICE), 0.6));
    }

    public function testAssetWithoutImageIsSkipped(): void
    {
        $this->setUpScene();
        $config = $this->createConfig();
        $this->assertInstanceOf(IntegrationConfig::class, $config);

        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);
        $calls = count($client->getCalls());

        $asset = $this->createAsset(['workspace' => $this->workspace]);
        $this->assertNull(self::getService(FaceRecognitionAnalyzer::class)->analyze($asset, $config));
        $this->assertCount($calls, $client->getCalls(), 'The service is not called');
    }

    public function testThePhotoComesFromAFaceEveryReaderOfTheListSees(): void
    {
        $this->setUpScene();
        $config = $this->createConfig(['matchThreshold' => 0.6]);
        $analyzer = self::getService(FaceRecognitionAnalyzer::class);
        /** @var FaceRecognitionClientMock $client */
        $client = self::getService(FaceRecognitionClient::class);
        self::interceptImageMessages();

        // The most confident face of the person is on a secret asset
        $client->setFaces([self::face(self::BOX_LEFT, self::ALICE)]);
        $secretAsset = $this->createImageAsset(WorkspaceItemPrivacyInterface::SECRET);
        $secretFace = $analyzer->analyze($secretAsset, $config)[0];
        $person = (string) $secretFace->getValue();
        $client->setFaces([self::face(self::BOX_RIGHT, self::ALICE_LOOKALIKE)]);
        $openAsset = $this->createImageAsset();
        $openFace = $analyzer->analyze($openAsset, $config)[0];
        $this->assertSame($person, (string) $openFace->getValue());
        $em = self::getEntityManager();
        $em->find(Attribute::class, $secretFace->getId())->setConfidence(0.99);
        $em->find(Attribute::class, $openFace->getId())->setConfidence(0.7);
        $em->flush();
        // The files of a removed photo are deleted by a message
        self::stopInterceptingImageMessages();
        $photo = fn () => self::getService(FaceRecognitionPhotoHandler::class)(new FaceRecognitionPhoto($person, $config->getIntegrationId()));

        // 1. Only the face of the asset every reader of the workspace sees is a candidate
        $photo();
        $this->assertSame($openFace->getId(), $this->photoOf($person)?->getSourceAttributeId());

        // 2. Its asset is not open to every reader any more: the photo is removed with its files
        $files = self::imageFilesOf($this->photoOf($person));
        $this->updateAsset($openAsset, fn (Asset $a) => $a->setPrivacy(WorkspaceItemPrivacyInterface::PRIVATE_IN_WORKSPACE));
        $photo();
        $this->assertNull($this->photoOf($person));
        $this->assertImageFilesAreDeleted($files);

        // 3. The most confident face becomes visible to every reader
        $this->updateAsset($secretAsset, fn (Asset $a) => $a->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE));
        $photo();
        $this->assertSame($secretFace->getId(), $this->photoOf($person)?->getSourceAttributeId());

        // 4. Anyone reads the list of a public workspace: only the public assets are candidates
        $this->workspace()->setPublic(true);
        self::getEntityManager()->flush();
        $photo();
        $this->assertNull($this->photoOf($person));
        $this->updateAsset($secretAsset, fn (Asset $a) => $a->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC));
        $photo();
        $this->assertSame($secretFace->getId(), $this->photoOf($person)?->getSourceAttributeId());

        // 5. A quarantined asset is not a candidate
        $this->updateAsset($secretAsset, fn (Asset $a) => $a->setStatus(AssetStatusEnum::Quarantined));
        $photo();
        $this->assertNull($this->photoOf($person));
        $this->updateAsset($secretAsset, fn (Asset $a) => $a->setStatus(AssetStatusEnum::Accepted));

        // 6. Nor an asset that an attribute filter rule hides from some user
        $tag = $this->findOrCreateTagEntity('Visible to all', $this->workspace());
        $tagsDefinitionId = $this->getOrCreateTagsDefinition($this->workspace())->getId();
        self::getAttributeFilterManager()->saveRule($this->workspace(), ['some_user'], [], sprintf('tags = "%s"', $tag->getId()));
        $photo();
        $this->assertNull($this->photoOf($person));
        $this->updateAsset($secretAsset, function (Asset $a) use ($tag, $tagsDefinitionId): void {
            $em = self::getEntityManager();
            $attribute = new Attribute();
            $attribute->setAsset($a);
            $attribute->setDefinition($em->find(AttributeDefinition::class, $tagsDefinitionId));
            $attribute->setOrigin(Attribute::ORIGIN_HUMAN);
            $attribute->setValue($tag->getId());
            $em->persist($attribute);
        });
        $photo();
        $this->assertSame($secretFace->getId(), $this->photoOf($person)?->getSourceAttributeId());
    }

    public function testAnalyzeActionRefusesARejectedSource(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration();
        $asset = $this->createImageAsset();
        $asset->getSource()->rejectContent('Declared type "image/jpeg", content is "text/html"');
        self::getEntityManager()->flush();

        $response = static::createClient()->request('POST', '/integrations/'.$integration->getId().'/actions/'.FaceRecognitionIntegration::ACTION_ANALYZE, [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
            'json' => ['assetId' => $asset->getId()],
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('its content was rejected', $response->toArray(false)['detail'] ?? '');
    }

    public function testDetectionLock(): void
    {
        $lock = self::getService(FaceDetectionLock::class);
        $integrationId = 'integration-'.uniqid();
        $assetId = 'asset-'.uniqid();

        $this->assertFalse($lock->isPending($integrationId, $assetId));
        $key = $lock->acquire($integrationId, $assetId);
        $this->assertNotNull($key, 'Probing the status does not take the lock');
        $this->assertTrue($lock->isPending($integrationId, $assetId));
        $this->assertTrue($lock->isPending($integrationId, $assetId), 'Probing does not release the lock');
        $this->assertNull($lock->acquire($integrationId, $assetId), 'Already pending');
        $this->assertFalse($lock->isPending($integrationId, 'other-asset'));

        $lock->release($key);
        $this->assertFalse($lock->isPending($integrationId, $assetId));
        $key = $lock->acquire($integrationId, $assetId);
        $this->assertNotNull($key);
        $lock->release($key);
    }

    public function testAnalyzeActionKeepsTheDetectionPendingUntilItIsHandled(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $heavy = InterceptedTransports::intercept(self::getContainer(), 'heavy');

        $this->setUpScene();
        $integration = $this->createIntegration();
        // No image: handled without calling the service
        $asset = $this->createAsset(['workspace' => $this->workspace]);

        $action = fn (string $action): array => $client->request('POST', '/integrations/'.$integration->getId().'/actions/'.$action, [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
            'json' => ['assetId' => $asset->getId()],
        ])->toArray();

        // Every request resets the services, the intercepted messages included: they are read right after the request
        $this->assertSame(['pending' => false], $action(FaceRecognitionIntegration::ACTION_STATUS));
        $this->assertSame(['pending' => true], $action(FaceRecognitionIntegration::ACTION_ANALYZE));
        $messages = self::sentAnalyzeMessages($heavy);
        $this->assertCount(1, $messages);
        $this->assertNotNull($messages[0]->getLockKey());

        $this->assertSame(['pending' => true], $action(FaceRecognitionIntegration::ACTION_STATUS));
        $this->assertSame(['pending' => true], $action(FaceRecognitionIntegration::ACTION_ANALYZE), 'Requested again while pending');
        $this->assertSame([], self::sentAnalyzeMessages($heavy), 'Not queued again while pending');

        // The lock key travels serialized in the message, the worker releases the lock
        self::getService(FaceRecognitionAnalyzeHandler::class)(unserialize(serialize($messages[0])));
        $this->assertSame(['pending' => false], $action(FaceRecognitionIntegration::ACTION_STATUS));

        $this->assertSame(['pending' => true], $action(FaceRecognitionIntegration::ACTION_ANALYZE));
        $this->assertCount(1, self::sentAnalyzeMessages($heavy), 'Queued again once handled');
        $heavy->reset();
    }

    public function testTheDetectionLockIsReleasedWhenNothingIsAnalyzed(): void
    {
        $em = self::getEntityManager();
        $this->setUpScene();
        $integration = $this->createIntegration();
        $asset = $this->createAsset(['workspace' => $this->workspace]);
        $integrationId = $integration->getId();
        $lock = self::getService(FaceDetectionLock::class);
        $handler = self::getService(FaceRecognitionAnalyzeHandler::class);

        $handle = function (string $assetId, string $integrationId) use ($lock, $handler): void {
            $key = $lock->acquire($integrationId, $assetId);
            $this->assertNotNull($key);
            try {
                $handler(new FaceRecognitionAnalyze($assetId, $integrationId, $key));
            } finally {
                $this->assertFalse($lock->isPending($integrationId, $assetId));
            }
        };

        // No image
        $handle($asset->getId(), $integrationId);

        // Asset gone
        $handle('00000000-0000-4000-8000-000000000000', $integrationId);

        // Integration disabled
        $integration->setEnabled(false);
        $em->flush();
        $handle($asset->getId(), $integrationId);

        // Failure
        try {
            $handle($asset->getId(), '00000000-0000-4000-8000-000000000000');
            $this->fail('Expected the unknown integration to fail');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testConfigurationIsValidated(): void
    {
        $this->setUpScene();
        $integrationManager = self::getService(IntegrationManager::class);

        $this->createAttributeDefinition(['workspace' => $this->workspace, 'name' => 'Names', 'slug' => 'names', 'multiple' => true]);
        $this->createAttributeDefinition(['workspace' => $this->workspace, 'name' => 'Single', 'slug' => 'single', 'type' => EntityAttributeType::NAME, 'list' => $this->list]);
        $this->createAttributeDefinition(['workspace' => $this->workspace, 'name' => 'Listless', 'slug' => 'listless', 'multiple' => true, 'type' => EntityAttributeType::NAME]);

        $integrationManager->validateIntegration($this->createIntegration());

        foreach ([
            ['attribute' => 'names'],
            ['attribute' => 'single'],
            ['attribute' => 'listless'],
            ['attribute' => 'nope'],
        ] as $invalid) {
            try {
                $integrationManager->validateIntegration($this->createIntegration($invalid));
                $this->fail('Expected an invalid configuration for '.json_encode($invalid));
            } catch (InvalidConfigurationException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function setUpScene(): void
    {
        $this->workspace = $this->getOrCreateDefaultWorkspace(['ownerId' => KeycloakClientTestMock::ADMIN_UID]);
        $this->list = $this->createEntityList(['name' => 'Persons', 'workspace' => $this->workspace]);
        $this->definition = $this->createAttributeDefinition([
            'workspace' => $this->workspace,
            'name' => 'Persons',
            'slug' => 'persons',
            'multiple' => true,
            'type' => EntityAttributeType::NAME,
            'list' => $this->list,
        ]);
    }

    /**
     * The list, reattached after the entity manager was cleared.
     */
    private function list(): EntityList
    {
        $em = self::getEntityManager();
        if (!$em->contains($this->list)) {
            $this->list = $em->find(EntityList::class, $this->list->getId());
        }

        return $this->list;
    }

    /**
     * The workspace, reattached after the entity manager was cleared.
     */
    private function workspace(): Workspace
    {
        $em = self::getEntityManager();
        if (!$em->contains($this->workspace)) {
            $this->workspace = $em->find(Workspace::class, $this->workspace->getId());
        }

        return $this->workspace;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createConfig(array $config = []): IntegrationConfig
    {
        return self::getService(IntegrationManager::class)->getIntegrationConfiguration($this->createIntegration($config));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createIntegration(array $config = []): WorkspaceIntegration
    {
        $em = self::getEntityManager();

        $integration = new WorkspaceIntegration();
        $integration->setPublic(true);
        $integration->setWorkspace($this->workspace);
        $integration->setName('Faces '.uniqid());
        $integration->setIntegration(FaceRecognitionIntegration::getName());
        $integration->setConfig(array_merge([
            'attribute' => 'persons',
        ], $config));
        $integration->setOwnerId('custom_owner');
        $em->persist($integration);
        $em->flush();

        return $integration;
    }

    /**
     * @param array{x: float, y: float, w: float, h: float} $box
     * @param float[]                                       $embedding
     *
     * @return array{box: array{x: float, y: float, w: float, h: float}, confidence: float, embedding: float[], age: int, gender: string}
     */
    private static function face(array $box, array $embedding, float $confidence = 0.9): array
    {
        return [
            'box' => $box,
            'confidence' => $confidence,
            'embedding' => self::vector($embedding),
            'age' => 30,
            'gender' => 'F',
        ];
    }

    /**
     * The embedding of the face index (512 dimensions) from its first dimensions.
     *
     * @param float[] $dimensions
     *
     * @return float[]
     */
    private static function vector(array $dimensions): array
    {
        return array_pad($dimensions, 512, 0.0);
    }

    /**
     * @return array<string, float>
     */
    private static function boxOf(Attribute $face): array
    {
        return array_map('floatval', array_intersect_key(FaceRecognitionAnalyzer::boxOf($face) ?? [], array_flip(['x', 'y', 'w', 'h'])));
    }

    private function person(Attribute $face): AttributeEntity
    {
        $entity = self::getEntityManager()->find(AttributeEntity::class, $face->getValue());
        $this->assertInstanceOf(AttributeEntity::class, $entity);

        return $entity;
    }

    /**
     * @return FaceRecognitionPhoto[]
     */
    private static function sentPhotoMessages(InterceptedTransports $transport): array
    {
        return array_values(array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent()),
            static fn (object $message): bool => $message instanceof FaceRecognitionPhoto,
        ));
    }

    /**
     * @return FaceRecognitionAnalyze[]
     */
    private static function sentAnalyzeMessages(InterceptedTransports $transport): array
    {
        return array_values(array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent()),
            static fn (object $message): bool => $message instanceof FaceRecognitionAnalyze,
        ));
    }

    /**
     * Handles the photo messages kept by the intercepted transport, after forgetting every message.
     */
    private function handlePhotoMessages(InterceptedTransports $transport): void
    {
        $messages = self::sentPhotoMessages($transport);
        $transport->reset();
        $handler = self::getService(FaceRecognitionPhotoHandler::class);
        foreach ($messages as $message) {
            $handler($message);
        }
    }

    private function photoOf(string $entityId): ?ImageSet
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->find(AttributeEntity::class, $entityId)?->getImage();
    }

    /**
     * A photo uploaded by a user, unless it comes from a face.
     */
    private function attachImage(string $entityId, ?string $sourceAttributeId = null): ImageSet
    {
        $em = self::getEntityManager();
        $entity = $em->find(AttributeEntity::class, $entityId);
        $path = sprintf('test-images/%s.png', uniqid());
        $content = self::createImage(10, 10, 'png');
        self::getService(FileStorageManager::class)->store($path, $content);

        $imageSet = new ImageSet();
        $imageSet->setWorkspace($entity->getWorkspace());
        $imageSet->setImageFile(self::getService(FileManager::class)->createFile(File::STORAGE_S3_MAIN, $path, 'image/png', strlen($content), 'image.png', $entity->getWorkspace()));
        $imageSet->setSourceAttributeId($sourceAttributeId);
        $entity->setImage($imageSet);
        $em->flush();

        return $imageSet;
    }

    /**
     * @return array<string, string> file ID => storage path
     */
    private static function imageFilesOf(ImageSet $imageSet): array
    {
        $files = [];
        foreach ([$imageSet->getImageFile(), $imageSet->getThumbnailFile()] as $file) {
            if (null !== $file) {
                $files[$file->getId()] = $file->getPath();
            }
        }

        return $files;
    }

    /**
     * @param array<string, string> $files file ID => storage path
     */
    private function assertImageFilesAreDeleted(array $files): void
    {
        $this->assertNotEmpty($files);
        $em = self::getEntityManager();
        foreach ($files as $fileId => $path) {
            $this->assertNull($em->find(File::class, $fileId), 'The file is removed');
            $this->assertFalse(self::isStored($path), 'The file is removed from the storage');
        }
    }

    /**
     * An image asset open to every reader of the workspace by default (a candidate for the photo of
     * its persons), indexed.
     */
    private function createImageAsset(int $privacy = WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE): Asset
    {
        $em = self::getEntityManager();
        $workspace = $this->workspace();

        $file = new File();
        $file->setWorkspace($workspace);
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPathPublic(true);
        $file->setPath('test/'.uniqid().'.png');
        $file->setType('image/png');
        // Short-circuits the storage fetch, as long as the entity manager is not cleared
        $file->localTmpPath = self::FIXTURE_IMAGE;
        self::getService(FileStorageManager::class)->store($file->getPath(), file_get_contents(self::FIXTURE_IMAGE));
        $em->persist($file);

        $asset = $this->createAsset([
            'workspace' => $workspace,
            'no_flush' => true,
        ]);
        $asset->setPrivacy($privacy);
        $asset->setSource($file);
        $em->flush();
        self::indexAssets();

        return $asset;
    }

    /**
     * @param \Closure(Asset): void $change
     */
    private function updateAsset(Asset $asset, \Closure $change): void
    {
        $em = self::getEntityManager();
        $managed = $em->find(Asset::class, $asset->getId());
        $change($managed);
        $em->flush();
        // A change of its attributes alone does not schedule the asset for indexing
        self::getService(DeferredIndexListener::class)->scheduleForUpdate($managed);
        self::indexAssets();
    }

    /**
     * Sends the pending changes of the assets to the index, without repopulating it.
     */
    private static function indexAssets(): void
    {
        self::$documentIndices['asset'] = self::getContainer()->get('fos_elastica.index.asset');
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
    }

    /**
     * @return Attribute[]
     */
    private function getFaces(Asset $asset): array
    {
        return self::getService(AttributeRepository::class)->findEmbeddingsOfAsset($this->definition->getId(), $asset->getId());
    }
}
