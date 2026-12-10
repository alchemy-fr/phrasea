<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\DTO\Input\TargetFormInput;
use App\Entity\Target;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * @implements ProcessorInterface<TargetFormInput, JsonResponse>
 */
final readonly class TargetFormProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param TargetFormInput $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        $target = DoctrineUtil::findStrict($this->em, Target::class, (string) $uriVariables['id'], throw404: true);
        $target->setForm($data->form);
        $this->em->flush();

        // The constructor would turn null into {}
        return (new JsonResponse())->setData($target->getForm());
    }
}
