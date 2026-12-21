<?php

declare(strict_types=1);

namespace App\Api\Model\Input\Attribute;

use App\Api\Model\Input\InputLimits;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Exactly one mode: "versionIds" (undo these changes), "operationId" (undo the changes of an
 * operation, by pages of assets), or "date" with "assets" (go back to the state of the
 * attributes at that date).
 */
class AttributeVersionRestoreInput
{
    /**
     * The versions to undo.
     *
     * @var string[]|null
     */
    #[Assert\Count(max: InputLimits::MAX_IDS)]
    #[Assert\All([new Assert\Uuid()])]
    public ?array $versionIds = null;

    /**
     * The operation to undo (the "operationId" of the versions).
     */
    #[Assert\Uuid]
    public ?string $operationId = null;

    /**
     * With "operationId": the "next" value of the previous call.
     */
    #[Assert\Uuid]
    public ?string $cursor = null;

    /**
     * The date to go back to, with "assets".
     */
    public ?\DateTimeImmutable $date = null;

    /**
     * With "date": the assets to restore.
     *
     * @var string[]|null
     */
    #[Assert\Count(max: InputLimits::MAX_IDS)]
    #[Assert\All([new Assert\Uuid()])]
    public ?array $assets = null;

    /**
     * With "date": only these attribute definitions (all of them by default).
     *
     * @var string[]|null
     */
    #[Assert\Count(max: InputLimits::MAX_IDS)]
    #[Assert\All([new Assert\Uuid()])]
    public ?array $definitionIds = null;

    /**
     * Only count what would be restored.
     */
    public bool $dryRun = false;

    /**
     * Also restore the attributes changed since the undone changes (the changes made since are undone as well).
     */
    public bool $overwrite = false;

    #[Assert\Callback]
    public function validateMode(ExecutionContextInterface $context): void
    {
        $modes = array_filter([
            'versionIds' => null !== $this->versionIds,
            'operationId' => null !== $this->operationId,
            'date' => null !== $this->date,
        ]);

        if (1 !== count($modes)) {
            $context->buildViolation('Exactly one of "versionIds", "operationId" and "date" must be given.')
                ->addViolation();

            return;
        }

        if (null !== $this->date && empty($this->assets)) {
            $context->buildViolation('The assets to restore must be given with "date".')
                ->atPath('assets')
                ->addViolation();
        }
        if (null !== $this->versionIds && empty($this->versionIds)) {
            $context->buildViolation('At least one version must be given.')
                ->atPath('versionIds')
                ->addViolation();
        }
    }
}
