// @vitest-environment node
import {describe, expect, it} from 'vitest';
import {isPrivateAddress, publicLookup} from './privateNetwork';

describe('isPrivateAddress', () => {
    it('takes the loopback, private, link-local and reserved ranges', () => {
        for (const address of [
            '127.0.0.1',
            '10.1.2.3',
            '172.16.0.1',
            '172.31.255.255',
            '192.168.1.1',
            '169.254.169.254',
            '100.64.0.1',
            '0.0.0.0',
            '224.0.0.1',
            '255.255.255.255',
            '::1',
            '::',
            'fd00::1',
            'fe80::1',
            '::ffff:10.0.0.1',
            '::ffff:7f00:1',
            'not an address',
        ]) {
            expect(isPrivateAddress(address), address).toBe(true);
        }
    });

    it('leaves the public addresses', () => {
        for (const address of [
            '8.8.8.8',
            '172.32.0.1',
            '93.184.215.14',
            '2606:2800:21f:cb07:6820:80da:af6b:8b2c',
            '::ffff:8.8.8.8',
        ]) {
            expect(isPrivateAddress(address), address).toBe(false);
        }
    });
});

describe('publicLookup', () => {
    it('fails on a name of the private network', async () => {
        for (const all of [false, true]) {
            const error = await new Promise<NodeJS.ErrnoException | null>(
                resolve => publicLookup('localhost', {all}, err => resolve(err))
            );
            expect(error?.code).toBe('EPRIVATENETWORK');
        }
    });
});
