<?php

declare(strict_types=1);

namespace App\Tests\Unit\Attribute\Version;

use App\Attribute\Version\AttributeHistoryReplayer;
use App\Attribute\Version\AttributeTextPatcher;
use App\Entity\Core\Attribute;
use PHPUnit\Framework\TestCase;

class AttributeHistoryReplayerTest extends TestCase
{
    private int $sequence = 1000;

    public function testRewindOfAMultiValuedDelta(): void
    {
        $state = [self::item('sea', 0), self::item('wave', 1)];

        // "wave" added, "sky" removed
        $result = $this->replayer()->rewind($state, [$this->version(removed: [self::item('sky', 1)], added: ['wave'])]);

        $this->assertTrue($result->clean);
        $this->assertFalse($result->broken);
        $this->assertSame(['sea', 'sky'], self::values($result->state));
    }

    public function testRewindOfASingleValuedDelta(): void
    {
        $result = $this->replayer()->rewind([self::item('After')], [
            $this->version(removed: [self::item('Before', 0, Attribute::ORIGIN_MACHINE, 'aws')], added: ['After']),
        ]);

        $this->assertTrue($result->clean);
        $this->assertSame(['Before'], self::values($result->state));
        $this->assertSame('aws', $result->state[0]['originVendor']);
        $this->assertSame(Attribute::ORIGIN_MACHINE, $result->state[0]['origin']);
    }

    public function testSeveralVersionsAreUndoneFromTheMostRecent(): void
    {
        $v1 = $this->version(removed: [], added: ['A']);
        $v2 = $this->version(removed: [self::item('A')], added: ['B']);
        $v3 = $this->version(removed: [self::item('B')], added: ['C']);

        // Given in any order
        $replayer = $this->replayer();
        $this->assertSame([], $replayer->rewind([self::item('C')], [$v2, $v1, $v3])->state);
        $this->assertSame(['A'], self::values($replayer->rewind([self::item('C')], [$v3, $v2])->state));
        $this->assertSame(['B'], self::values($replayer->rewind([self::item('C')], [$v3])->state));
        $this->assertTrue($replayer->rewind([self::item('C')], [$v2, $v1, $v3])->clean);
    }

    public function testTheSequenceOrdersTheVersionsThenTheId(): void
    {
        $v1 = $this->version(removed: [self::item('A')], added: ['B'], sequence: 5, id: 'a');
        $v2 = $this->version(removed: [self::item('B')], added: ['C'], sequence: 5, id: 'b');

        $result = $this->replayer()->rewind([self::item('C')], [$v1, $v2]);

        $this->assertTrue($result->clean);
        $this->assertSame(['A'], self::values($result->state));
    }

    public function testAnAddedValueGoneSinceIsNotClean(): void
    {
        $result = $this->replayer()->rewind([self::item('sea')], [
            $this->version(removed: [], added: ['wave']),
        ]);

        $this->assertFalse($result->clean);
        $this->assertFalse($result->broken);
        $this->assertSame(['sea'], self::values($result->state));
    }

    public function testARemovedValueBackSinceIsNotClean(): void
    {
        $result = $this->replayer()->rewind([self::item('sea'), self::item('sky')], [
            $this->version(removed: [self::item('sky')], added: []),
        ]);

        $this->assertFalse($result->clean);
        $this->assertSame(['sea', 'sky'], self::values($result->state));
    }

    public function testAPatchGivesBackTheExactText(): void
    {
        $patcher = new AttributeTextPatcher();
        $old = str_repeat('An old long text. ', 50);
        $new = str_replace('old', 'new', $old);
        $version = $this->patchVersion($patcher, $old, $new, self::item(null, 0, Attribute::ORIGIN_MACHINE, 'ocr'));

        $result = $this->replayer()->rewind([self::item($new)], [$version]);

        $this->assertFalse($result->broken);
        $this->assertTrue($result->clean);
        $this->assertSame([$old], self::values($result->state));
        $this->assertSame('ocr', $result->state[0]['originVendor']);
    }

    public function testChainedPatches(): void
    {
        $patcher = new AttributeTextPatcher();
        $t1 = str_repeat('First version of the text. ', 40);
        $t2 = str_replace('First', 'Second', $t1);
        $t3 = $t2.' With an end.';

        $result = $this->replayer()->rewind([self::item($t3)], [
            $this->patchVersion($patcher, $t1, $t2),
            $this->patchVersion($patcher, $t2, $t3),
        ]);

        $this->assertSame([$t1], self::values($result->state));
    }

    public function testADivergentBaseBreaksTheChain(): void
    {
        $patcher = new AttributeTextPatcher();
        $old = str_repeat('An old long text. ', 50);
        $new = str_replace('old', 'new', $old);

        $result = $this->replayer()->rewind([self::item($new.' edited outside')], [$this->patchVersion($patcher, $old, $new)]);

        $this->assertTrue($result->broken);
        $this->assertSame([], $result->state);
    }

    public function testAWrongResultBreaksTheChain(): void
    {
        $patcher = new AttributeTextPatcher();
        $old = str_repeat('An old long text. ', 50);
        $new = str_replace('old', 'new', $old);
        $version = $this->patchVersion($patcher, $old, $new);
        $version['resultHash'] = AttributeTextPatcher::hash('something else');

        $this->assertTrue($this->replayer()->rewind([self::item($new)], [$version])->broken);
    }

    private function replayer(): AttributeHistoryReplayer
    {
        return new AttributeHistoryReplayer(new AttributeTextPatcher());
    }

    /**
     * @param list<array<string, mixed>> $removed
     * @param list<string>               $added
     *
     * @return array<string, mixed>
     */
    private function version(array $removed, array $added, ?int $sequence = null, ?string $id = null): array
    {
        $sequence ??= ++$this->sequence;

        return [
            'id' => $id ?? sprintf('%08d', $sequence),
            'sequence' => $sequence,
            'removed' => $removed,
            'added' => $added,
            'patch' => null,
            'baseHash' => null,
            'resultHash' => null,
        ];
    }

    /**
     * @param array<string, mixed>|null $removed
     *
     * @return array<string, mixed>
     */
    private function patchVersion(AttributeTextPatcher $patcher, string $old, string $new, ?array $removed = null): array
    {
        return [
            ...$this->version([$removed ?? self::item(null)], []),
            'patch' => $patcher->make($new, $old),
            'baseHash' => AttributeTextPatcher::hash($new),
            'resultHash' => AttributeTextPatcher::hash($old),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function item(?string $value, int $position = 0, int $origin = Attribute::ORIGIN_HUMAN, ?string $originVendor = null): array
    {
        return [
            'value' => $value,
            'position' => $position,
            'origin' => $origin,
            'originVendor' => $originVendor,
            'originVendorContext' => null,
            'originUserId' => null,
            'confidence' => 1.0,
            'locked' => false,
            'annotations' => null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $state
     *
     * @return list<string>
     */
    private static function values(array $state): array
    {
        return array_map(static fn (array $item): string => (string) $item['value'], $state);
    }
}
