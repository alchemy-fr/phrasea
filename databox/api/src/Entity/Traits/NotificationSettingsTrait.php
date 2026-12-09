<?php

declare(strict_types=1);

namespace App\Entity\Traits;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

trait NotificationSettingsTrait
{
    private const string NS_AUTO_SUBSCRIBE_OWNER = 'aso';

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    protected array $notificationSettings = [];

    /**
     * @return array<string, mixed>
     */
    public function getNotificationSettings(): ?array
    {
        return $this->notificationSettings;
    }

    public function isAutoSubscribeOwner(): bool
    {
        return $this->notificationSettings[self::NS_AUTO_SUBSCRIBE_OWNER] ?? true;
    }

    public function setAutoSubscribeOwner(bool $value): void
    {
        $this->notificationSettings[self::NS_AUTO_SUBSCRIBE_OWNER] = $value;
    }
}
