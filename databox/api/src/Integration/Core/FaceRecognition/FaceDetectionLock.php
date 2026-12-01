<?php

declare(strict_types=1);

namespace App\Integration\Core\FaceRecognition;

use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;

/**
 * Marks a face detection requested by a user as pending, per integration and asset, until the
 * worker has handled it.
 *
 * The lock is acquired by the HTTP request and released by the worker: its key travels in the
 * message (the store only lets the owner of the key release it).
 */
final readonly class FaceDetectionLock
{
    /**
     * A killed worker does not block the detection longer than this (seconds).
     */
    public const float TTL = 900;

    private const int ACQUIRE_ATTEMPTS = 3;
    private const int ACQUIRE_RETRY_DELAY_US = 50_000;

    public function __construct(
        private LockFactory $lockFactory,
    ) {
    }

    public static function getLockName(string $integrationId, string $assetId): string
    {
        return 'face-detection-'.$integrationId.'-'.$assetId;
    }

    /**
     * @return Key|null the key of the acquired lock, null when a detection is already pending
     */
    public function acquire(string $integrationId, string $assetId): ?Key
    {
        $key = new Key(self::getLockName($integrationId, $assetId));
        $lock = $this->lockFactory->createLockFromKey($key, self::TTL, autoRelease: false);

        // isPending() holds the lock for a split second: a concurrent probe is not a pending detection
        for ($attempt = 1; $attempt <= self::ACQUIRE_ATTEMPTS; ++$attempt) {
            if ($lock->acquire()) {
                return $key;
            }
            if ($attempt < self::ACQUIRE_ATTEMPTS) {
                usleep(self::ACQUIRE_RETRY_DELAY_US);
            }
        }

        return null;
    }

    public function release(Key $key): void
    {
        $this->lockFactory->createLockFromKey($key, autoRelease: false)->release();
    }

    public function isPending(string $integrationId, string $assetId): bool
    {
        $probe = $this->lockFactory->createLock(self::getLockName($integrationId, $assetId), autoRelease: false);
        if (!$probe->acquire()) {
            return true;
        }

        $probe->release();

        return false;
    }
}
