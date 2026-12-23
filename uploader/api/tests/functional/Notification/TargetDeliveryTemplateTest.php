<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use Alchemy\NotifierBundle\Channel\ChannelType;
use Alchemy\NotifierBundle\Notification\NotificationRenderer;
use Alchemy\NotifierBundle\Topic\TopicRegistry;
use App\Consumer\TargetDeliveryReporter;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The notifications of the owner of a target, in every language of the catalogs.
 */
final class TargetDeliveryTemplateTest extends KernelTestCase
{
    private const string URL = 'https://api-uploader.example.com/admin/target/t-1/edit';

    private NotificationRenderer $renderer;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->renderer = self::getContainer()->get(NotificationRenderer::class);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function getLocales(): array
    {
        return ['en' => ['en'], 'fr' => ['fr'], 'de' => ['de']];
    }

    public function testTheTopicsAreDeclared(): void
    {
        $registry = self::getContainer()->get(TopicRegistry::class);

        $this->assertNull($registry->get(TargetDeliveryReporter::TOPIC_REJECTED)->digest);
        $digest = $registry->get(TargetDeliveryReporter::TOPIC_FAILED)->digest;
        $this->assertNotNull($digest);
        $this->assertSame('targetId', $digest->groupBy);
        $this->assertTrue($digest->applies(ChannelType::Email));
        $this->assertFalse($digest->applies(ChannelType::InApp));
    }

    #[DataProvider('getLocales')]
    public function testARefusedCommitWarnsBeforeTheTargetIsDisabled(string $locale): void
    {
        $params = self::createParams() + ['errorCount' => 2, 'maxErrors' => 3, 'disabled' => false];

        $email = $this->renderer->render(TargetDeliveryReporter::TOPIC_REJECTED, ChannelType::Email, $params, $locale);
        $this->assertNotNull($email);
        $this->assertTranslated($email->subject, $locale);
        $this->assertTranslated($email->body, $locale);
        $this->assertStringContainsString('Press &lt;room&gt;', $email->body);
        $this->assertStringNotContainsString('Press <room>', $email->body);
        $this->assertStringContainsString('HTTP 403 Forbidden', $email->body);
        $this->assertStringContainsString('2026-12-23', $email->body);
        $this->assertMatchesRegularExpression('#\b2\b[^<]*\b3\b#', $email->body, 'Error 2 of 3');
        $this->assertStringContainsString('href="'.self::URL.'"', html_entity_decode($email->body));
        $this->assertSame(self::URL, $email->uri);
        $this->assertNotNull($email->action);
        $this->assertTranslated($email->action, $locale);

        $disabledEmail = $this->renderer->render(TargetDeliveryReporter::TOPIC_REJECTED, ChannelType::Email, ['errorCount' => 3, 'disabled' => true] + $params, $locale);
        $this->assertNotSame($email->subject, $disabledEmail->subject);
        $this->assertNotSame($email->body, $disabledEmail->body);
        $this->assertTranslated($disabledEmail->subject, $locale);
        $this->assertTranslated($disabledEmail->body, $locale);

        foreach ([false, true] as $disabled) {
            $inApp = $this->renderer->render(TargetDeliveryReporter::TOPIC_REJECTED, ChannelType::InApp, ['disabled' => $disabled] + $params, $locale);
            $this->assertNotNull($inApp);
            $this->assertTranslated($inApp->subject, $locale);
            $this->assertTranslated($inApp->body, $locale);
            $this->assertStringContainsString('Press &lt;room&gt;', $inApp->body);
            $this->assertSame(self::URL, $inApp->uri);

            $sms = $this->renderer->render(TargetDeliveryReporter::TOPIC_REJECTED, ChannelType::Sms, ['disabled' => $disabled] + $params, $locale);
            $this->assertNotNull($sms);
            $this->assertTranslated($sms->body, $locale);
            $this->assertStringContainsString('Press <room>', $sms->body);
        }
    }

    public function testTheNotificationOfADisabledTargetSaysSo(): void
    {
        $params = self::createParams() + ['errorCount' => 3, 'maxErrors' => 3, 'disabled' => true];

        $email = $this->renderer->render(TargetDeliveryReporter::TOPIC_REJECTED, ChannelType::Email, $params, 'en');
        $this->assertSame('Target Press <room> has been disabled', $email->subject);
        $this->assertStringContainsString('is now disabled', $email->body);
        $this->assertStringContainsString('enable the target again in the admin', $email->body);
        $this->assertStringContainsString('1 file)', $email->body);

        $warning = $this->renderer->render(TargetDeliveryReporter::TOPIC_REJECTED, ChannelType::Email, ['errorCount' => 2, 'disabled' => false, 'assetCount' => 4] + $params, 'en');
        $this->assertSame('Target Press <room> refused a commit', $warning->subject);
        $this->assertStringContainsString('error 2 of 3 in a row', $warning->body);
        $this->assertStringContainsString('will be disabled at error 3', $warning->body);
        $this->assertStringNotContainsString('is now disabled', $warning->body);
        $this->assertStringContainsString('4 files)', $warning->body);

        $fr = $this->renderer->render(TargetDeliveryReporter::TOPIC_REJECTED, ChannelType::Email, $params, 'fr');
        $this->assertStringContainsString('est maintenant désactivée', $fr->body);
        $de = $this->renderer->render(TargetDeliveryReporter::TOPIC_REJECTED, ChannelType::Email, $params, 'de');
        $this->assertStringContainsString('ist jetzt deaktiviert', $de->body);
    }

    #[DataProvider('getLocales')]
    public function testACommitTheWorkerGaveUpSending(string $locale): void
    {
        $params = ['reason' => null] + self::createParams();

        $email = $this->renderer->render(TargetDeliveryReporter::TOPIC_FAILED, ChannelType::Email, $params, $locale);
        $this->assertNotNull($email);
        $this->assertTranslated($email->subject, $locale);
        $this->assertTranslated($email->body, $locale);
        $this->assertStringContainsString('Press &lt;room&gt;', $email->body);
        $this->assertStringNotContainsString('HTTP', $email->body);
        $this->assertSame(self::URL, $email->uri);

        $inApp = $this->renderer->render(TargetDeliveryReporter::TOPIC_FAILED, ChannelType::InApp, $params, $locale);
        $this->assertNotNull($inApp);
        $this->assertTranslated($inApp->subject, $locale);
        $this->assertTranslated($inApp->body, $locale);

        $sms = $this->renderer->render(TargetDeliveryReporter::TOPIC_FAILED, ChannelType::Sms, $params, $locale);
        $this->assertNotNull($sms);
        $this->assertTranslated($sms->body, $locale);
    }

    #[DataProvider('getLocales')]
    public function testTheCommitsTheWorkerGaveUpSendingAreGroupedByTarget(string $locale): void
    {
        $this->assertTrue($this->renderer->hasDigestTemplate(TargetDeliveryReporter::TOPIC_FAILED, ChannelType::Email));

        $at = new \DateTimeImmutable('2026-12-23 12:30:00');
        $events = [];
        for ($i = 0; $i < 12; ++$i) {
            $events[] = ['params' => ['reason' => 'HTTP 503 Service Unavailable'] + self::createParams(), 'at' => $at];
        }
        $other = ['params' => ['targetId' => 't-2', 'targetName' => 'Archive', 'reason' => null] + self::createParams(), 'at' => $at];
        $events[] = $other;

        $digest = $this->renderer->renderDigest(TargetDeliveryReporter::TOPIC_FAILED, ChannelType::Email, [
            'events' => $events,
            'count' => 15,
            'overflowCount' => 2,
            'byObject' => ['t-1' => array_slice($events, 0, 12), 't-2' => [$other]],
            'firstEventAt' => $at,
            'lastEventAt' => $at,
            'recipient' => ['userId' => 'u-1', 'displayName' => 'John', 'email' => 'john@example.com', 'locale' => $locale],
        ], $locale);

        $this->assertNotNull($digest);
        $this->assertTranslated($digest->subject, $locale);
        $this->assertTranslated($digest->body, $locale);
        $this->assertStringContainsString('15', $digest->subject);
        $this->assertStringContainsString('John', $digest->body);
        $this->assertStringContainsString('Press &lt;room&gt;', $digest->body);
        $this->assertStringContainsString('Archive', $digest->body);
        $this->assertSame(2, substr_count($digest->body, '<ul>'));
        // Ten commits of the first target, the line telling how many more, and the commit of the other target
        $this->assertSame(12, substr_count($digest->body, '<li>'));
        $this->assertSame(10, substr_count($digest->body, 'HTTP 503 Service Unavailable'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function createParams(): array
    {
        return [
            'targetId' => 't-1',
            'targetName' => 'Press <room>',
            'commitId' => 'c-1',
            'commitDate' => '2026-12-23T12:00:00+00:00',
            'assetCount' => 1,
            'reason' => 'HTTP 403 Forbidden',
            'url' => self::URL,
            'recipient' => ['userId' => 'u-1', 'displayName' => 'John', 'email' => 'john@example.com'],
        ];
    }

    /**
     * A message missing from a catalog is rendered as its key, or in English.
     */
    private function assertTranslated(?string $text, string $locale): void
    {
        $this->assertNotNull($text);
        $this->assertNotSame('', trim($text));
        $this->assertDoesNotMatchRegularExpression('#\b(target|notification_digest)\.[a-z_.]+#', $text);
        $this->assertStringNotContainsString('%', $text, 'A parameter was left in the text');

        static $english = [];
        if ('en' === $locale) {
            $english[$text] = true;
        } else {
            $this->assertArrayNotHasKey($text, $english, sprintf('Not translated in "%s"', $locale));
        }
    }
}
