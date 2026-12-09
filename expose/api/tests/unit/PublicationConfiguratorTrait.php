<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Publication;
use App\Entity\PublicationConfig;
use App\Entity\PublicationProfile;

/**
 * Sets up publications and profiles from a list of options, without the database.
 */
trait PublicationConfiguratorTrait
{
    /**
     * @param array<string, mixed> $options
     */
    protected function configurePublication(Publication $publication, array $options): void
    {
        $options = array_merge([
            'enabled' => true,
            'publiclyListed' => true,
            'layout' => 'gallery',
        ], $options);

        $this->configureConfig($publication->getConfig(), $options);

        if (isset($options['ownerId'])) {
            $publication->setOwnerId($options['ownerId']);
        }
        if (isset($options['profile'])) {
            $publication->setProfile($options['profile']);
        }
        if (isset($options['slug'])) {
            $publication->setSlug($options['slug']);
        }
        if (isset($options['parent'])) {
            $options['parent']->addChild($publication);
        }

        $publication->setTitle($options['title'] ?? 'Foo');
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function configureConfig(PublicationConfig $config, array $options): void
    {
        if (isset($options['enabled'])) {
            $config->setEnabled($options['enabled']);
        }
        if (isset($options['publiclyListed'])) {
            $config->setPubliclyListed($options['publiclyListed']);
        }
        if (isset($options['css'])) {
            $config->setCss($options['css']);
        }
        if (isset($options['password'])) {
            $config->setPassword($options['password']);
        }
        if (isset($options['layout'])) {
            $config->setLayout($options['layout']);
        }
        if (isset($options['mapOptions'])) {
            $config->setMapOptions($options['mapOptions']);
        }
        if (isset($options['startDate'])) {
            $config->setBeginsAt($options['startDate']);
        }
        if (isset($options['endDate'])) {
            $config->setExpiresAt($options['endDate']);
        }
        if (isset($options['downloadEnabled'])) {
            $config->setDownloadEnabled($options['downloadEnabled']);
        }
        if (isset($options['downloadViaEmail'])) {
            $config->setDownloadViaEmail($options['downloadViaEmail']);
        }
        if (isset($options['downloadTerms'])) {
            $config->getDownloadTerms()->setEnabled($options['downloadTerms']);
            $config->getDownloadTerms()->setText('Download terms');
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function configureProfile(PublicationProfile $profile, array $options): void
    {
        $options = array_merge([
            'enabled' => true,
        ], $options);

        $config = $profile->getConfig();

        $this->configureConfig($config, $options);

        if (isset($options['ownerId'])) {
            $profile->setOwnerId($options['ownerId']);
        }

        $profile->setName($options['name'] ?? 'profile_foo');
    }
}
