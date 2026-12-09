<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Publication;
use App\Entity\PublicationProfile;
use Symfony\Component\Serializer\Attribute\Groups;

class MapOptions extends AbstractOptions
{
    #[Groups([PublicationProfile::GROUP_READ, Publication::GROUP_ADMIN_READ])]
    private ?float $lat = null;

    #[Groups([PublicationProfile::GROUP_READ, Publication::GROUP_ADMIN_READ])]
    private ?float $lng = null;

    #[Groups([PublicationProfile::GROUP_READ, Publication::GROUP_ADMIN_READ])]
    private ?int $zoom = null;

    #[Groups([PublicationProfile::GROUP_READ, Publication::GROUP_ADMIN_READ])]
    private ?string $mapLayout = null;

    /**
     * @return array{lat?: float, lng?: float, zoom?: int, mapLayout?: string}
     */
    public function jsonSerialize(): array
    {
        return array_filter([
            'lat' => $this->lat,
            'lng' => $this->lng,
            'zoom' => $this->zoom,
            'mapLayout' => $this->mapLayout,
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function fromJson(array $options = []): void
    {
        $this->lat = $options['lat'] ?? null;
        $this->lng = $options['lng'] ?? null;
        $this->zoom = $options['zoom'] ?? null;
        $this->mapLayout = $options['mapLayout'] ?? null;
    }

    public function getLat(): ?float
    {
        return $this->lat;
    }

    public function setLat(?float $lat): void
    {
        $this->lat = $lat;
    }

    public function getLng(): ?float
    {
        return $this->lng;
    }

    public function setLng(?float $lng): void
    {
        $this->lng = $lng;
    }

    public function getZoom(): ?int
    {
        return $this->zoom;
    }

    public function setZoom(?int $zoom): void
    {
        $this->zoom = $zoom;
    }

    public function getMapLayout(): ?string
    {
        return $this->mapLayout;
    }

    public function setMapLayout(?string $mapLayout): void
    {
        $this->mapLayout = $mapLayout;
    }
}
