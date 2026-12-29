<?php

declare(strict_types=1);

namespace App\Automation\Export;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Keeps the remote servers (export destinations, remote inboxes) away from the private network:
 * their host is set by a user, and would otherwise reach the services of the platform (databases,
 * storage, metadata endpoint of the cloud provider…).
 *
 * The hosts listed in REMOTE_SERVER_PRIVATE_HOSTS are the exception, and every host in the dev
 * environment.
 */
final readonly class RemoteHostGuard
{
    /**
     * @var array<string, true>
     */
    private array $privateHosts;

    private bool $privateNetworkAllowed;

    /**
     * @var \Closure(string): string[]
     */
    private \Closure $resolver;

    /**
     * @param (\Closure(string): string[])|null $resolver the IP addresses of a host name, from the DNS by default
     */
    public function __construct(
        #[Autowire(param: 'kernel.environment')]
        string $kernelEnv = 'prod',
        // Comma separated
        #[Autowire('%env(default::REMOTE_SERVER_PRIVATE_HOSTS)%')]
        ?string $privateHosts = null,
        ?\Closure $resolver = null,
    ) {
        $this->privateNetworkAllowed = 'dev' === $kernelEnv;

        $hosts = [];
        foreach (explode(',', $privateHosts ?? '') as $host) {
            if ('' !== $host = self::normalize($host)) {
                $hosts[$host] = true;
            }
        }
        $this->privateHosts = $hosts;
        $this->resolver = $resolver ?? self::lookup(...);
    }

    /**
     * The address to connect to, in place of the host: the one that was checked, since the name
     * may resolve to another one the next time it is asked.
     *
     * @return string an IP address, or the host itself when it is allowed whatever its address
     *
     * @throws RemoteHostNotAllowedException
     */
    public function resolve(string $host): string
    {
        $host = self::normalize($host);
        if ($this->privateNetworkAllowed || isset($this->privateHosts[$host])) {
            return $host;
        }

        $addresses = false !== filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->resolver)($host);
        $addresses = array_values(array_filter($addresses, static fn (string $address): bool => false !== filter_var($address, FILTER_VALIDATE_IP)));

        // One message for both: whether a name of the private network exists is not to be told
        if ([] === $addresses || [] !== array_filter($addresses, IpUtils::isPrivateIp(...))) {
            throw new RemoteHostNotAllowedException(sprintf('The host "%s" is unknown or belongs to a private network', $host));
        }

        return $addresses[0];
    }

    private static function normalize(string $host): string
    {
        return strtolower(rtrim(trim(trim($host), '[]'), '.'));
    }

    /**
     * @return string[]
     */
    private static function lookup(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return $addresses;
    }
}
