<?php

declare(strict_types=1);

namespace App\Service\User;

use Alchemy\AuthBundle\Repository\GroupRepositoryInterface;
use Alchemy\AuthBundle\Repository\UserRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Reads the users and groups shown next to the data (owners, authors, members…), where a name is
 * only a label: a failure of the identity provider is reported with an IdentityUnavailableException,
 * for the caller to fall back on the identifier.
 *
 * After a first failure, the identity provider is not called again until the end of the request or
 * of the message: a list of objects would otherwise wait for one failing call per object.
 *
 * Not for security decisions nor for processing, which must fail with the identity provider.
 */
final class IdentityLookup implements ResetInterface
{
    private bool $unavailable = false;

    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly GroupRepositoryInterface $groupRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     *
     * @throws IdentityUnavailableException
     */
    public function getUser(string $userId): ?array
    {
        return $this->lookup(fn (): ?array => $this->userRepository->getUser($userId));
    }

    /**
     * @param string[] $ids
     *
     * @return array<string, array<string, mixed>> the users found, by ID
     *
     * @throws IdentityUnavailableException
     */
    public function getUsersByIds(array $ids): array
    {
        return $this->lookup(fn (): array => $this->userRepository->getUsersByIds($ids));
    }

    /**
     * @return array<string, mixed>|null
     *
     * @throws IdentityUnavailableException
     */
    public function getGroup(string $groupId): ?array
    {
        return $this->lookup(fn (): ?array => $this->groupRepository->getGroup($groupId));
    }

    public function reset(): void
    {
        $this->unavailable = false;
    }

    /**
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    private function lookup(callable $read): mixed
    {
        if ($this->unavailable) {
            throw new IdentityUnavailableException('The identity provider is unavailable');
        }

        try {
            return $read();
        } catch (HttpExceptionInterface|HttpClientExceptionInterface $e) {
            $this->unavailable = true;
            $this->logger->error(sprintf('The identity provider is unavailable, users and groups are shown by their identifier: %s', $e->getMessage()), [
                'exception' => $e,
            ]);

            throw new IdentityUnavailableException('The identity provider is unavailable', 0, $e);
        }
    }
}
