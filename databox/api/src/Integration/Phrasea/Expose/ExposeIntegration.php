<?php

declare(strict_types=1);

namespace App\Integration\Phrasea\Expose;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use Alchemy\CoreBundle\Util\UuidUtil;
use App\Consumer\MessageDeduplication;
use App\Entity\Basket\Basket;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Integration\IntegrationData;
use App\Integration\AbstractIntegration;
use App\Integration\Action\UserActionsTrait;
use App\Integration\Auth\IntegrationTokenRenewerInterface;
use App\Integration\Auth\IntegrationTokenTrait;
use App\Integration\BasketUpdateHandlerIntegrationInterface;
use App\Integration\Config\ConfigWidget;
use App\Integration\IntegrationCategory;
use App\Integration\IntegrationConfig;
use App\Integration\IntegrationContext;
use App\Integration\IntegrationDataTransformerInterface;
use App\Integration\Phrasea\Expose\Message\SyncBasket;
use App\Integration\Phrasea\PhraseaApiIdentifier;
use App\Integration\Phrasea\PhraseaClientFactory;
use App\Integration\UserActionsIntegrationInterface;
use App\Security\Voter\AbstractVoter;
use App\Security\Voter\RenditionDefinitionVoter;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Constraints\Url;

#[AsTaggedItem(index: self::NAME)]
class ExposeIntegration extends AbstractIntegration implements UserActionsIntegrationInterface, IntegrationDataTransformerInterface, BasketUpdateHandlerIntegrationInterface, IntegrationTokenRenewerInterface
{
    use IntegrationTokenTrait;
    use UserActionsTrait;

    public const string NAME = 'phrasea.expose';
    /**
     * The name of the data of a basket synchronization (see readPublicationData()).
     */
    public const string DATA_PUBLICATION_ID = 'publication_id';
    private const string DATA_PUBLICATION = 'publication';
    public const string MISSING_TOKEN_MESSAGE = 'You have not authorized the Expose integration, or its authorization has expired: authorize it again from the Integrations tab, then retry.';
    private const int MAX_RENDITIONS = 20;

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ExposeClient $exposeClient,
        private readonly MessageBusInterface $bus,
        private readonly PhraseaClientFactory $clientFactory,
        private readonly PhraseaApiIdentifier $apiIdentifier,
    ) {
    }

    public function renewIntegrationToken(IntegrationConfig $config, string $refreshToken): array
    {
        return $this->clientFactory->createTokenRenewer($config['baseUrl'], $config['clientId'])($refreshToken);
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        $builder
            ->scalarNode('baseUrl')
                ->defaultValue('${EXPOSE_API_URL}')
                ->cannotBeEmpty()
                ->info('The Expose API base URL')
                ->attribute(ConfigWidget::ATTR_URL, true)
            ->end();
        ConfigWidget::apply($builder->scalarNode('clientId'), ConfigWidget::OAuthClient)
                ->defaultValue('${DATABOX_EXPOSE_INTEGRATION_CLIENT_ID}')
                ->cannotBeEmpty()
                ->info('Keycloak OAuth client (public, standard flow) used to authorize users on Expose')
            ->end()
            ->scalarNode('clientUrl')
                ->defaultValue('${EXPOSE_CLIENT_URL}')
                ->cannotBeEmpty()
                ->info('The Expose Client base URL')
                ->attribute(ConfigWidget::ATTR_URL, true)
            ->end()
        ;
    }

    public function handleUserAction(
        string $action,
        Request $request,
        IntegrationConfig $config,
    ): ?Response {
        $userId = $this->getStrictUserOrOAuthClient()->getUserIdentifier();
        switch ($action) {
            case 'sync':
                $integrationToken = $this->getIntegrationToken($config->getWorkspaceIntegration());
                if (null === $integrationToken) {
                    throw new BadRequestHttpException(self::MISSING_TOKEN_MESSAGE);
                }

                $data = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
                $basket = DoctrineUtil::findReference($this->em, Basket::class, $data['basketId'] ?? null, 'basketId');
                // The basket assets are published: it must be one the user can read
                $this->denyAccessUnlessGranted(AbstractVoter::READ, $basket);

                $publication = $data['publication'] ?? null;
                if (!is_array($publication)) {
                    throw new BadRequestHttpException('Missing "publication"');
                }
                // Fixed for the life of the publication
                $ignoreRoi = filter_var($data['ignoreRoi'] ?? false, FILTER_VALIDATE_BOOL);
                $renditionIds = $this->resolveRenditionIds($data['renditions'] ?? [], $config);

                $created = $this->exposeClient->createPublicationFromInput($config, $integrationToken, $publication);

                $integrationData = $this->integrationDataManager->storeData(
                    $config->getWorkspaceIntegration(),
                    $userId,
                    $basket,
                    self::DATA_PUBLICATION_ID,
                    self::encodePublicationData([
                        'id' => $created['id'],
                        'ignoreRoi' => $ignoreRoi,
                        // As created: a later renaming in Expose is not reflected
                        'title' => $created['title'],
                        'renditions' => $renditionIds,
                    ]),
                    multiple: true,
                );

                $this->bus->dispatch(MessageDeduplication::coalesce(new SyncBasket($integrationData->getId()), 900));

                return $this->createNewDataResponse($integrationData);
            case 'force-sync':
                $data = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
                $intData = $this->integrationDataManager->getById(
                    $config->getWorkspaceIntegration(),
                    UuidUtil::assertValid($data['id'] ?? null, 'id'),
                    $userId,
                );

                $this->bus->dispatch(MessageDeduplication::coalesce(new SyncBasket($intData->getId()), 900));

                return null;
            case 'stop':
                $data = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
                $id = UuidUtil::assertValid($data['id'] ?? null, 'id');
                $deletePublication = !empty($data['deletePublication']);

                if ($deletePublication) {
                    $integrationToken = $this->getIntegrationToken($config->getWorkspaceIntegration());
                    if (null === $integrationToken) {
                        throw new BadRequestHttpException(self::MISSING_TOKEN_MESSAGE);
                    }

                    $intData = $this->integrationDataManager->getById(
                        $config->getWorkspaceIntegration(),
                        $id,
                        $userId,
                    );
                    $publicationId = self::readPublicationData($intData)['id'];

                    $this->exposeClient->deletePublication($config, $integrationToken, $publicationId);
                }

                $this->integrationDataManager->deleteById(
                    $config->getWorkspaceIntegration(),
                    $id,
                    $userId,
                );
                break;
            default:
                throw new \InvalidArgumentException(sprintf('Unsupported basket action "%s"', $action));
        }

        return null;
    }

    /**
     * The additional renditions of a new synchronization: rendition definitions of the workspace of the
     * integration (any workspace for an integration without one) the user may share. Checked here for
     * the request, and again at each synchronization (see ExposeRenditionSelector).
     *
     * @return string[] the rendition definition IDs, in the given order
     */
    private function resolveRenditionIds(mixed $renditions, IntegrationConfig $config): array
    {
        if (!is_array($renditions) || !array_is_list($renditions)) {
            throw new BadRequestHttpException('"renditions" must be a list of rendition definition IDs');
        }

        $ids = [];
        foreach ($renditions as $id) {
            $ids[strtolower(UuidUtil::assertValid($id, 'renditions'))] = true;
        }
        if (count($ids) > self::MAX_RENDITIONS) {
            throw new BadRequestHttpException(sprintf('At most %d renditions can be published', self::MAX_RENDITIONS));
        }

        $workspaceId = $config->getWorkspaceId();
        $definitions = DoctrineUtil::getIndexFromIds($this->em->getRepository(RenditionDefinition::class), array_keys($ids));
        foreach (array_keys($ids) as $id) {
            $definition = $definitions[$id] ?? null;
            if (!$definition instanceof RenditionDefinition || (null !== $workspaceId && $definition->getWorkspaceId() !== $workspaceId)) {
                throw new BadRequestHttpException(sprintf('Rendition definition "%s" not found in the workspace of the integration', $id));
            }
            if (!$this->isGranted(RenditionDefinitionVoter::SHARE, $definition)) {
                throw new AccessDeniedHttpException(sprintf('You are not allowed to share rendition "%s"', $id));
            }
        }

        return array_map(strval(...), array_keys($ids));
    }

    public function handleBasketUpdate(IntegrationData $data, IntegrationConfig $config): void
    {
        $this->bus->dispatch(MessageDeduplication::coalesce(new SyncBasket($data->getId()), 900));
    }

    public function transformData(IntegrationData $data, IntegrationConfig $config): void
    {
        $publication = self::readPublicationData($data);
        $publicationId = $publication['id'];

        $renditions = [];
        if (!empty($publication['renditions'])) {
            /** @var RenditionDefinition[] $definitions */
            $definitions = $this->em->getRepository(RenditionDefinition::class)->findBy(['id' => $publication['renditions']]);
            $names = [];
            foreach ($definitions as $definition) {
                $names[$definition->getId()] = $definition->getName();
            }
            // In the stored order, without the deleted definitions
            foreach ($publication['renditions'] as $id) {
                if (isset($names[$id])) {
                    $renditions[] = ['id' => $id, 'name' => $names[$id]];
                }
            }
        }

        $data->setValue([
            'id' => $publicationId,
            'title' => $publication['title'],
            'url' => self::getPublicationUrl($config, $publicationId),
            'editUrl' => $config['clientUrl'].'/publications/'.$publicationId.'/edit',
            'ignoreRoi' => $publication['ignoreRoi'],
            'renditions' => $renditions,
            'skipped' => $publication['skipped'],
            'skippedTotal' => $publication['skippedTotal'],
        ]);
        $data->setName(self::DATA_PUBLICATION);
    }

    public static function getPublicationUrl(IntegrationConfig $config, string $publicationId): string
    {
        return $config['clientUrl'].'/'.$publicationId;
    }

    /**
     * The publication of a basket synchronization: stored as JSON, or as the bare publication ID
     * by the synchronizations created before the option to publish the whole files.
     * The title is only known for the synchronizations created since it is stored.
     * The additional rendition definitions published with the assets are listed in "renditions" (by ID).
     * The assets refused by Expose during the last synchronization are listed in "skipped"
     * (the first ones only, "skippedTotal" counts them all).
     *
     * @return array{id: string, ignoreRoi: bool, title: string|null, renditions: list<string>, skipped: list<array<string, mixed>>, skippedTotal: int}
     */
    public static function readPublicationData(IntegrationData $data): array
    {
        $value = $data->getValue();
        if (is_string($value) && str_starts_with($value, '{')) {
            $decoded = json_decode($value, true);
            if (is_array($decoded) && is_string($decoded['id'] ?? null)) {
                $skipped = is_array($decoded['skipped'] ?? null)
                    ? array_values(array_filter($decoded['skipped'], is_array(...)))
                    : [];

                $renditions = is_array($decoded['renditions'] ?? null)
                    ? array_values(array_filter($decoded['renditions'], UuidUtil::isValid(...)))
                    : [];

                return [
                    'id' => $decoded['id'],
                    'ignoreRoi' => true === ($decoded['ignoreRoi'] ?? false),
                    'title' => is_string($decoded['title'] ?? null) ? $decoded['title'] : null,
                    'renditions' => $renditions,
                    'skipped' => $skipped,
                    'skippedTotal' => max(count($skipped), is_int($decoded['skippedTotal'] ?? null) ? $decoded['skippedTotal'] : 0),
                ];
            }
        }

        return [
            'id' => (string) $value,
            'ignoreRoi' => false,
            'title' => null,
            'renditions' => [],
            'skipped' => [],
            'skippedTotal' => 0,
        ];
    }

    /**
     * @param array{id: string, ignoreRoi: bool, title: string|null, renditions?: list<string>, skipped?: list<array<string, mixed>>, skippedTotal?: int} $publication
     */
    public static function writePublicationData(IntegrationData $data, array $publication): void
    {
        $data->setValue(self::encodePublicationData($publication));
    }

    /**
     * @param array{id: string, ignoreRoi: bool, title: string|null, renditions?: list<string>, skipped?: list<array<string, mixed>>, skippedTotal?: int} $publication
     */
    private static function encodePublicationData(array $publication): string
    {
        $skipped = $publication['skipped'] ?? [];

        return json_encode([
            'id' => $publication['id'],
            'ignoreRoi' => $publication['ignoreRoi'],
            'title' => $publication['title'],
            'renditions' => $publication['renditions'] ?? [],
            'skipped' => $skipped,
            'skippedTotal' => $publication['skippedTotal'] ?? count($skipped),
        ], JSON_THROW_ON_ERROR);
    }

    public function supportData(string $integrationName, string $dataName, IntegrationConfig $config): bool
    {
        return $integrationName === static::getName() && self::DATA_PUBLICATION_ID === $dataName;
    }

    #[\Override]
    public static function requiresWorkspace(): bool
    {
        return false;
    }

    public function validateConfiguration(IntegrationConfig $config): void
    {
        $this->validate($config, 'baseUrl', [
            new Url(),
        ]);

        $this->apiIdentifier->assertIsExposeApi((string) $config['baseUrl']);
    }

    #[\Override]
    public function getConfigurationInfo(IntegrationConfig $config): array
    {
        return [
            [
                'label' => 'Redirect URI',
                'description' => 'The URI that must be allowed in the OAuth client configuration of Expose.',
                'value' => $this->urlGenerator->generate('integration_auth_code', [
                    'integrationId' => $config->getIntegrationId(),
                ], UrlGeneratorInterface::ABSOLUTE_URL),
            ],
        ];
    }

    public static function getDisplayName(): string
    {
        return 'Expose';
    }

    public static function getCategories(): array
    {
        return [
            IntegrationCategory::Publication,
        ];
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    #[\Override]
    public function getSupportedContexts(): array
    {
        return [IntegrationContext::Basket, IntegrationContext::Automation];
    }
}
