import 'server-only';
import dns from 'node:dns';
import net from 'node:net';

/**
 * Everything but the public Internet: loopback, private, link-local (the
 * metadata endpoint of the cloud providers), shared, reserved and multicast
 * ranges. An IPv4 address written as IPv6 (`::ffff:10.0.0.1`) is checked as
 * the IPv4 one.
 */
const privateRanges = new net.BlockList();
for (const [address, prefix] of [
    ['0.0.0.0', 8],
    ['10.0.0.0', 8],
    ['100.64.0.0', 10],
    ['127.0.0.0', 8],
    ['169.254.0.0', 16],
    ['172.16.0.0', 12],
    ['192.0.0.0', 24],
    ['192.0.2.0', 24],
    ['192.168.0.0', 16],
    ['198.18.0.0', 15],
    ['198.51.100.0', 24],
    ['203.0.113.0', 24],
    ['224.0.0.0', 3],
] as const) {
    privateRanges.addSubnet(address, prefix, 'ipv4');
}
for (const [address, prefix] of [
    ['::', 127],
    ['64:ff9b::', 96],
    ['2001:db8::', 32],
    ['fc00::', 7],
    ['fe80::', 10],
    ['ff00::', 8],
] as const) {
    privateRanges.addSubnet(address, prefix, 'ipv6');
}

/** Whether an IP address is out of the public Internet; true for anything else than an address */
export function isPrivateAddress(address: string): boolean {
    const family = net.isIP(address);
    if (family === 0) {
        return true;
    }

    return privateRanges.check(address, family === 6 ? 'ipv6' : 'ipv4');
}

/**
 * The DNS lookup of a connection that must stay on the public Internet: it
 * fails when the name resolves to a private address, even among public ones.
 * Checked on the addresses the socket connects to, so that the name cannot
 * answer something else between a check and the connection.
 */
export const publicLookup: net.LookupFunction = (
    hostname,
    options,
    callback
) => {
    dns.lookup(hostname, options, (err, address, family) => {
        if (err) {
            callback(err, address, family);

            return;
        }
        const addresses =
            typeof address === 'string'
                ? [address]
                : address.map(a => a.address);
        if (addresses.length === 0 || addresses.some(isPrivateAddress)) {
            callback(
                Object.assign(
                    new Error(`${hostname} is not on the public network`),
                    {code: 'EPRIVATENETWORK'}
                ),
                address,
                family
            );

            return;
        }
        callback(null, address, family);
    });
};
