<?php

declare(strict_types=1);

namespace App\Tests\Unit\PerfDataset;

use App\PerfDataset\DatasetConfig;
use App\PerfDataset\KeycloakProvisioner;
use App\PerfDataset\KeycloakScript;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Runs the script with a stand-in for curl, which answers like Keycloak and records the requests.
 */
final class KeycloakScriptTest extends TestCase
{
    private const string FAKE_CURL = <<<'SH'
        #!/bin/sh
        out=
        url=
        while [ $# -gt 0 ]; do
            case $1 in
                -o) out=$2; shift ;;
                -w | -d | -H | -X | --data-urlencode) shift ;;
                --data-binary) cat > "$LOG_DIR/body.json"; shift ;;
                http*) url=$1 ;;
            esac
            shift
        done
        echo "$url" >> "$LOG_DIR/urls"
        case $url in
            */protocol/openid-connect/token) printf '{"access_token":"t0k3n","expires_in":60}' > "$out"; printf 200 ;;
            */partialImport) printf '{"overwritten":0,"added":5,"skipped":2,"results":[]}' > "$out"; printf 200 ;;
            *"/$MISSING_ID") printf '{"error":"Could not find"}' > "$out"; printf 404 ;;
            *) printf '{}' > "$out"; printf 200 ;;
        esac
        SH;

    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/keycloak-script-'.bin2hex(random_bytes(4));
        mkdir($this->directory.'/bin', 0o777, true);
        file_put_contents($this->directory.'/bin/curl', self::FAKE_CURL);
        chmod($this->directory.'/bin/curl', 0o755);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testImportsTheAccountsWithTheIdentifiersOfTheDump(): void
    {
        $config = self::config();
        $process = $this->runScript($config);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('5 added, 0 overwritten, 2 already there', $process->getOutput());

        $body = $this->body();
        $this->assertSame('SKIP', $body['ifResourceExists']);
        $this->assertSame(array_column($config->groups, 'id'), array_column($body['groups'], 'id'));
        $this->assertSame(array_map(static fn (array $group): string => '/'.$group['name'], $config->groups), array_column($body['groups'], 'path'));
        $this->assertSame(array_column($config->users, 'id'), array_column($body['users'], 'id'));
        foreach ($body['users'] as $index => $user) {
            $this->assertSame(KeycloakProvisioner::userRepresentation($config->users[$index]['username'], 'perf-'), array_intersect_key($user, KeycloakProvisioner::userRepresentation('', '')));
            $this->assertSame(
                array_map(static fn (int $groupIndex): string => '/'.$config->groups[$groupIndex]['name'], DatasetConfig::groupIndexesOfUser($index, count($config->groups))),
                $user['groups'],
            );
            $this->assertSame([], $user['credentials']);
        }

        $urls = file($this->directory.'/urls', FILE_IGNORE_NEW_LINES);
        $this->assertSame('https://kc.test/realms/master/protocol/openid-connect/token', $urls[0]);
        $this->assertSame('https://kc.test/admin/realms/phrasea/partialImport', $urls[1]);
        // Then every identifier is checked
        $this->assertCount(2 + count($config->users) + count($config->groups), $urls);
        $this->assertContains('https://kc.test/admin/realms/phrasea/users/'.$config->users[0]['id'], $urls);
        $this->assertContains('https://kc.test/admin/realms/phrasea/groups/'.$config->groups[0]['id'], $urls);
    }

    public function testGivesThePasswordToEveryUser(): void
    {
        $password = "p\"a\\s s&|/\$x\té\n\r\x01";
        $process = $this->runScript(self::config(), ['PERF_USER_PASSWORD' => $password, 'IF_EXISTS' => 'OVERWRITE', 'KEYCLOAK_REALM' => 'other']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $body = $this->body();
        $this->assertSame('OVERWRITE', $body['ifResourceExists']);
        foreach ($body['users'] as $user) {
            $this->assertSame([['type' => 'password', 'value' => $password, 'temporary' => false]], $user['credentials']);
        }
        $this->assertContains('https://kc.test/admin/realms/other/partialImport', file($this->directory.'/urls', FILE_IGNORE_NEW_LINES));
    }

    public function testFailsWhenAnAccountOfTheSameNameKeptItsOwnIdentifier(): void
    {
        $config = self::config();
        $process = $this->runScript($config, ['MISSING_ID' => $config->users[2]['id']]);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString(sprintf('"%s" exists with another identifier', $config->users[2]['username']), $process->getErrorOutput());
        $this->assertStringContainsString('IF_EXISTS=OVERWRITE', $process->getErrorOutput());
    }

    public function testUsesTheTokenGiven(): void
    {
        $process = $this->runScript(self::config(), ['KEYCLOAK_TOKEN' => 'given']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringEndsWith('/partialImport', file($this->directory.'/urls', FILE_IGNORE_NEW_LINES)[0]);
    }

    public function testRefusesAnUnknownConflictPolicy(): void
    {
        $process = $this->runScript(self::config(), ['IF_EXISTS' => 'FAIL']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertFileDoesNotExist($this->directory.'/urls');
    }

    /**
     * @param array<string, string> $env
     */
    private function runScript(DatasetConfig $config, array $env = []): Process
    {
        KeycloakScript::write($config, $this->directory);
        $this->assertTrue(is_executable($this->directory.'/'.KeycloakScript::FILE));

        $process = new Process(['sh', $this->directory.'/'.KeycloakScript::FILE], $this->directory, $env + [
            'PATH' => $this->directory.'/bin:'.getenv('PATH'),
            'LOG_DIR' => $this->directory,
            'MISSING_ID' => 'none',
            'KEYCLOAK_URL' => 'https://kc.test/',
            'KEYCLOAK_ADMIN' => 'admin',
            'KEYCLOAK_ADMIN_PASSWORD' => 'secret',
            // Not inherited from the environment of the test
            'KEYCLOAK_TOKEN' => false,
            'KEYCLOAK_CLIENT_ID' => false,
            'KEYCLOAK_REALM' => false,
            'PERF_USER_PASSWORD' => false,
            'IF_EXISTS' => false,
            'CURL_OPTIONS' => false,
        ]);
        $process->run();

        return $process;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        return json_decode((string) file_get_contents($this->directory.'/body.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function config(): DatasetConfig
    {
        $accounts = KeycloakProvisioner::synthetic(6, 3, 'perf-', 7);

        return new DatasetConfig(1000, 7, 'rich', DatasetConfig::TIER_RICH, 1.0, 4, 1.0, 200, 250_000, 1, 1.0, 1_780_000_000, $accounts['users'], $accounts['groups']);
    }
}
