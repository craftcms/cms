<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\controllers\EntriesController;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Money;
use craft\fields\Number;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use DateTime;
use Money\Currency;
use Money\Money as MoneyLibrary;
use RuntimeException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\Response;

/**
 * Unit tests for EntriesController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.7
 */
class EntriesControllerTest extends TestCase
{
    private Number $numberField;
    private Money $moneyField;
    private EntryType $entryType;
    private Section $section;
    private ?Section $targetSection = null;
    private bool $originalIsCpRequest = false;
    private ?string $originalRequestMethod = null;

    public function testFailedSaveOmitsEditUrlForAuthorsWithoutControlPanelAccess(): void
    {
        $author = new User([
            'username' => 'author',
            'email' => 'author@example.com',
            'active' => true,
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($author));
        try {
            Craft::$app->getUserPermissions()->saveUserPermissions($author->id, [
                "viewEntries:{$this->section->uid}",
                "createEntries:{$this->section->uid}",
                "saveEntries:{$this->section->uid}",
            ]);
            $entry = $this->_createEntry(['authorId' => $author->id]);
            Craft::$app->getUser()->setIdentity($author);

            self::assertFalse($author->can('accessCp'));
            $response = $this->_saveEntry(['entryId' => $entry->id, 'postDate' => 'bogus']);

            self::assertSame(400, $response->getStatusCode());
            self::assertArrayHasKey('postDate', $response->data['errors']);
            self::assertSame($entry->id, $response->data['entry']['id']);
            self::assertArrayNotHasKey('cpEditUrl', $response->data['entry']);
        } finally {
            Craft::$app->getElements()->deleteElement($author, true);
        }
    }

    #[DataProvider('unparsableDateDataProvider')]
    public function testSaveEntryRejectsDatesItCantParse(string $attribute, string|array $value, bool $hasExpiryDate = true): void
    {
        $postDate = new DateTime('2020-01-01 10:00:00');
        $expiryDate = $hasExpiryDate ? new DateTime('2030-01-01 10:00:00') : null;
        $entry = $this->_createEntry(['postDate' => $postDate, 'expiryDate' => $expiryDate]);

        $response = $this->_saveEntry([
            'entryId' => $entry->id,
            'enabled' => true,
            $attribute => $value,
        ]);

        self::assertSame(400, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertArrayHasKey($attribute, $response->data['errors']);

        $entry = Entry::find()->id($entry->id)->status(null)->one();
        self::assertSame($postDate->getTimestamp(), $entry->postDate->getTimestamp());
        self::assertSame($expiryDate?->getTimestamp(), $entry->expiryDate?->getTimestamp());
    }

    public static function unparsableDateDataProvider(): array
    {
        return [
            'expiry date' => ['expiryDate', 'bogus'],
            'expiry date that wasn’t set' => ['expiryDate', 'bogus', false],
            'post date' => ['postDate', 'bogus'],
            'post date from the date picker' => ['postDate', ['date' => 'bogus', 'time' => '10:00 AM', 'timezone' => 'UTC']],
        ];
    }

    public function testUnparsableDatesOnlyFailValidationForThoseDates(): void
    {
        $entry = $this->_createEntry();
        $entry->setAttributesFromRequest(['expiryDate' => 'bogus']);

        self::assertTrue($entry->validate(['title']), implode(', ', $entry->getFirstErrors()));
        self::assertFalse($entry->validate(['expiryDate']));
        self::assertSame(['Expiry Date must be a date.'], $entry->getErrors('expiryDate'));
    }

    #[DataProvider('nonNumericValueDataProvider')]
    public function testSaveEntryRejectsNumberFieldValuesThatArentNumbers(string|array $value): void
    {
        $entry = $this->_createEntry();
        $entry->setFieldValue('testWeight', 5.5);
        self::assertTrue(Craft::$app->getElements()->saveElement($entry), implode(', ', $entry->getFirstErrors()));

        $response = $this->_saveEntry([
            'entryId' => $entry->id,
            'fields' => ['testWeight' => $value],
        ]);

        self::assertSame(400, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertArrayHasKey('testWeight', $response->data['errors']);

        $entry = Entry::find()->id($entry->id)->status(null)->one();
        self::assertSame(5.5, $entry->getFieldValue('testWeight'));
    }

    public function testMoveToSectionRejectsGetRequests(): void
    {
        $entry = $this->_createEntry();
        $targetSection = $this->_createTargetSection();

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setQueryParams([
            'sectionId' => $targetSection->id,
            'entryIds' => [$entry->id],
        ]);
        $request->setBodyParams([]);

        $controller = new EntriesController('entries', Craft::$app);

        try {
            $controller->actionMoveToSection();
            self::fail('EntriesController::actionMoveToSection() accepted a GET request.');
        } catch (MethodNotAllowedHttpException) {
        }

        self::assertSame($this->section->id, Entry::find()->id($entry->id)->status(null)->one()->sectionId);
    }

    public function testMoveToSectionAcceptsPostRequests(): void
    {
        $entry = $this->_createEntry();
        $targetSection = $this->_createTargetSection();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setQueryParams([]);
        $request->setBodyParams([
            'sectionId' => $targetSection->id,
            'entryIds' => [$entry->id],
        ]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new EntriesController('entries', Craft::$app);
        $response = $controller->actionMoveToSection();

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertSame($targetSection->id, Entry::find()->id($entry->id)->status(null)->one()->sectionId);
    }

    public static function nonNumericValueDataProvider(): array
    {
        return [
            'letters' => ['abc'],
            'a number followed by a unit' => ['12.75kg'],
            'letters with a locale' => [['locale' => 'en-US', 'value' => 'abc']],
        ];
    }

    #[DataProvider('unparsableMoneyValueDataProvider')]
    public function testSaveEntryRejectsMoneyFieldValuesThatArentAmounts(array $value): void
    {
        $entry = $this->_createEntry();
        $entry->setFieldValue('testPrice', new MoneyLibrary(550, new Currency('USD')));
        self::assertTrue(Craft::$app->getElements()->saveElement($entry), implode(', ', $entry->getFirstErrors()));

        $response = $this->_saveEntry([
            'entryId' => $entry->id,
            'fields' => ['testPrice' => $value],
        ]);

        self::assertSame(400, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertArrayHasKey('testPrice', $response->data['errors']);

        $entry = Entry::find()->id($entry->id)->status(null)->one();
        self::assertSame('550', $entry->getFieldValue('testPrice')?->getAmount());
    }

    public static function unparsableMoneyValueDataProvider(): array
    {
        return [
            'letters' => [['value' => 'abc']],
            'a number followed by text' => [['value' => '12.75 USD']],
            'letters with a locale' => [['locale' => 'en-US', 'value' => 'abc']],
            'an array' => [['value' => ['foo' => 'abc']]],
            'an empty array' => [['value' => []]],
        ];
    }

    protected function _before(): void
    {
        parent::_before();

        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->originalIsCpRequest = Craft::$app->getRequest()->getIsCpRequest();
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());

        $this->numberField = new Number([
            'name' => 'Test Weight',
            'handle' => 'testWeight',
            'decimals' => 2,
        ]);
        if (!Craft::$app->getFields()->saveField($this->numberField)) {
            throw new RuntimeException('Could not save Number field.');
        }

        $this->moneyField = new Money([
            'name' => 'Test Price',
            'handle' => 'testPrice',
            'currency' => 'USD',
        ]);
        if (!Craft::$app->getFields()->saveField($this->moneyField)) {
            throw new RuntimeException('Could not save Money field.');
        }

        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new CustomField($this->numberField), new CustomField($this->moneyField)]);
        $fieldLayout->setTabs([$tab]);

        $this->entryType = new EntryType([
            'name' => 'Test Entries Controller',
            'handle' => 'testEntriesController',
        ]);
        $this->entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        $this->section = new Section([
            'name' => 'Test Entries Controller',
            'handle' => 'testEntriesController',
            'type' => Section::TYPE_CHANNEL,
        ]);
        $this->section->setEntryTypes([$this->entryType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'enabledByDefault' => true,
                'hasUrls' => false,
            ]),
        ]);
        if (!Craft::$app->getEntries()->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }
    }

    protected function _after(): void
    {
        if ($this->targetSection !== null) {
            Craft::$app->getEntries()->deleteSection($this->targetSection);
            $this->targetSection = null;
        }
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getFields()->deleteField($this->numberField);
        Craft::$app->getFields()->deleteField($this->moneyField);
        Craft::$app->getUser()->logout(false);
        Craft::$app->getRequest()->setIsCpRequest($this->originalIsCpRequest);

        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }

        parent::_after();
    }

    private function _createTargetSection(): Section
    {
        $this->targetSection = new Section([
            'name' => 'Test Entries Controller Target',
            'handle' => 'testEntriesControllerTarget',
            'type' => Section::TYPE_CHANNEL,
        ]);
        $this->targetSection->setEntryTypes([$this->entryType]);
        $this->targetSection->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'enabledByDefault' => true,
                'hasUrls' => false,
            ]),
        ]);
        if (!Craft::$app->getEntries()->saveSection($this->targetSection)) {
            throw new RuntimeException('Could not save target section.');
        }

        return $this->targetSection;
    }

    private function _createEntry(array $config = []): Entry
    {
        $entry = new Entry($config + [
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'title' => 'Test Entry',
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($entry), implode(', ', $entry->getFirstErrors()));

        return $entry;
    }

    private function _saveEntry(array $bodyParams): Response
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams($bodyParams);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new EntriesController('entries', Craft::$app);
        $controller->enableCsrfValidation = false;
        self::assertTrue($controller->beforeAction($controller->createAction('save-entry')));
        $response = $controller->actionSaveEntry();
        self::assertInstanceOf(Response::class, $response);

        return $response;
    }
}
