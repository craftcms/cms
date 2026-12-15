<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\mail;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\errors\SiteNotFoundException;
use craft\mail\Message;
use craft\models\SystemMessage;
use craft\test\TestCase;
use craft\test\TestMailer;
use craft\web\twig\CpExtension;
use craft\web\View;
use crafttests\fixtures\SitesFixture;
use ReflectionException;
use UnitTester;
use yii\base\ErrorException;
use yii\base\Exception;
use yii\base\InvalidConfigException;
use yii\base\NotSupportedException;
use yii\web\ServerErrorHttpException;

/**
 * Unit tests for MailerTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class MailerTest extends TestCase
{
    public TestMailer $mailer;

    protected UnitTester $tester;

    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    /**
     * Tests mail from key composition
     *
     * @throws InvalidConfigException
     */
    #[DataProvider('fromKeyCompositionDataProvider')]
    public function testFromKeyComposition(string $key, array $variables = []): void
    {
        $res = $this->mailer->composeFromKey($key, $variables);
        self::assertInstanceOf(Message::class, $res);
        self::assertSame($key, $res->key);
        self::assertSame($variables, $res->variables);
    }

    /**
     *
     */
    public function testSendMail(): void
    {
        $this->_sendMail();
        self::assertInstanceOf(Message::class, $this->tester->grabLastSentEmail());
    }

    /**
     * @throws InvalidConfigException
     * @throws SiteNotFoundException
     * @throws ReflectionException
     */
    public function testSendMailLanguageDetermination(): void
    {
        $this->_testSendMailLanguage(true, 'nl');
        $this->_testSendMailLanguage(false, 'en-US');
    }

    /**
     *
     */
    public function testDefaultFrom(): void
    {
        $this->mailer->from = 'info@craftcms.com';

        $this->_sendMail();

        self::assertSame(
            $this->mailer->from,
            array_key_first($this->tester->grabLastSentEmail()->getFrom())
        );
    }

    /**
     *
     */
    public function testEmailVariables(): void
    {
        $this->_sendMail();

        $variables = $this->tester->grabLastSentEmail()->variables;

        self::assertSame('1', (string)$variables['user']->id);
        self::assertSame('https://craftcms.com', $variables['link']);
    }

    /**
     * @throws ErrorException
     * @throws Exception
     * @throws NotSupportedException
     * @throws ServerErrorHttpException
     */
    public function testMessageProperties(): void
    {
        Craft::$app->getProjectConfig()->set('email', ['fromName' => '$FROM_EMAIL_NAME', 'fromEmail' => '$FROM_EMAIL_ADDRESS']);
        $this->tester->mockCraftMethods('systemMessages', [
            'getMessage' => new SystemMessage([
                'body' => '{{fromEmail}} || {{fromName}}',
                'subject' => '{{fromName}} || {{fromEmail}}',
            ]),
        ]);

        $this->_sendMail('test@craft.test');

        /* @var Message $lastMessage */
        $lastMessage = $this->tester->grabLastSentEmail();

        self::assertSame('Craft CMS || info@craftcms.com', $lastMessage->getSubject());
        self::assertStringContainsString('info@craftcms.com || Craft CMS', (string) $lastMessage->toString());
    }

    /**
     *
     */
    public function testSendMessageCustomTemplate(): void
    {
        Craft::$app->edition = CmsEdition::Pro;
        $this->mailer->template = 'withvar';

        $this->_sendMail('test@craft.test');

        $lastMessage = $this->tester->grabLastSentEmail();
        self::assertStringContainsString('Hello iam This is a name', (string) $lastMessage->toString());
    }

    /**
     *
     */
    public function testToEmailAddress(): void
    {
        Craft::$app->getConfig()->getGeneral()->testToEmailAddress = ['giel@yellowflash.net', 'info@craftcms.com'];

        $this->_sendMail();
        $lastMessage = $this->tester->grabLastSentEmail();

        self::assertSame([
            'giel@yellowflash.net' => 'Test Recipient',
            'info@craftcms.com' => 'Test Recipient',
        ], $lastMessage->to);
    }

    /**
     *
     */
    public function testToEmailAddressWithCustomName(): void
    {
        Craft::$app->getConfig()->getGeneral()->testToEmailAddress = ['giel@yellowflash.net' => 'Giel', 'info@craftcms.com' => 'Craft CMS'];

        $this->_sendMail();
        $lastMessage = $this->tester->grabLastSentEmail();

        self::assertSame([
            'giel@yellowflash.net' => 'Giel',
            'info@craftcms.com' => 'Craft CMS',
        ], $lastMessage->to);
    }

    /**
     * @see https://github.com/craftcms/cms/issues/20855
     */
    public function testSendMailForOtherSiteRestoresTwig(): void
    {
        $view = Craft::$app->getView();
        // createTwig() picks extensions based on the active template mode
        $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
        $siteTwig = $view->getTwig();
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        $cpTwig = $view->getTwig();

        $otherSite = Craft::$app->getSites()->getSiteByHandle('testSite1');
        self::assertNotSame(Craft::$app->getSites()->getCurrentSite()->id, $otherSite->id);

        $message = $this->mailer->composeFromKey('account_activation', [
            'user' => Craft::$app->getUsers()->getUserById(1),
            'link' => 'https://craftcms.com',
        ]);
        $message->setTo('test@craft.test');
        $message->siteId = $otherSite->id;
        $this->mailer->send($message);

        self::assertSame(View::TEMPLATE_MODE_CP, $view->getTemplateMode());
        self::assertSame($cpTwig, $view->getTwig(View::TEMPLATE_MODE_CP));
        self::assertSame($siteTwig, $view->getTwig(View::TEMPLATE_MODE_SITE));
        self::assertTrue($view->getTwig()->hasExtension(CpExtension::class));
    }

    public static function fromKeyCompositionDataProvider(): array
    {
        return [
            ['account_activation', []],
            ['not_a_key that exists'],
        ];
    }

    protected function _sendMail(?string $to = null): void
    {
        $user = Craft::$app->getUsers()->getUserById(1);
        $message = $this->mailer->composeFromKey('account_activation', [
            'user' => $user,
            'link' => 'https://craftcms.com',
            'name' => 'This is a name',
        ]);

        if ($to) {
            $message->setTo($to);
        }

        $this->mailer->send($message);
    }

    /**
     * @throws InvalidConfigException
     * @throws SiteNotFoundException
     * @throws ReflectionException
     */
    protected function _testSendMailLanguage(bool $isCpRequest, string $desiredLang): void
    {
        $this->setInaccessibleProperty(Craft::$app->getRequest(), '_isCpRequest', $isCpRequest);

        Craft::$app->getSites()->getPrimarySite()->language = 'nl';
        Craft::$app->language = 'en-US';

        $this->mailer->send($this->mailer->composeFromKey('account_activation', [
            'user' => new User(),
            'link' => 'https://craftcms.com',
        ]));

        self::assertSame($desiredLang, $this->tester->grabLastSentEmail()->language);
    }

    /**
     * @inheritdoc
     */
    protected function _before(): void
    {
        parent::_before();

        /** @var TestMailer $mailer */
        $mailer = Craft::$app->getMailer();
        $this->mailer = $mailer;
    }

    /**
     * @inheritdoc
     */
    protected function _after(): void
    {
        // Don't redirect emails sent by tests that run after this one
        Craft::$app->getConfig()->getGeneral()->testToEmailAddress = null;

        parent::_after();
    }
}
