<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Entries;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use RuntimeException;

/**
 * Tests that variables within list arguments reach eager-loaded relation fields and directives in GraphQL requests.
 *
 * @see https://github.com/craftcms/cms/issues/21641
 */
class ListArgumentVariablesTest extends TestCase
{
    private Entries $field;
    private EntryType $entryType;
    private Section $section;
    private Entry $source;
    /** @var Entry[] */
    private array $targets = [];

    protected function _before(): void
    {
        parent::_before();

        Craft::$app->getGql()->flushCaches();
        Craft::$app->getConfig()->getGeneral()->enableGraphqlCaching = false;

        $siteId = Craft::$app->getSites()->getPrimarySite()->id;

        $this->field = new Entries([
            'name' => 'List Variables Related',
            'handle' => 'listVariablesRelated',
        ]);
        if (!Craft::$app->getFields()->saveField($this->field)) {
            throw new RuntimeException('Could not save field.');
        }

        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new EntryTitleField(), new CustomField($this->field)]);
        $fieldLayout->setTabs([$tab]);

        $this->entryType = new EntryType();
        $this->entryType->name = 'List Variables Type';
        $this->entryType->handle = 'listVariablesType';
        $this->entryType->hasTitleField = true;
        $this->entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        $this->section = new Section();
        $this->section->name = 'List Variables Section';
        $this->section->handle = 'listVariablesSection';
        $this->section->type = Section::TYPE_CHANNEL;
        $this->section->enableVersioning = false;
        $this->section->propagationMethod = PropagationMethod::All;
        $this->section->setEntryTypes([$this->entryType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $siteId,
                'enabledByDefault' => true,
                'hasUrls' => false,
            ]),
        ]);
        if (!Craft::$app->getEntries()->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }

        $this->targets = [];
        for ($i = 0; $i < 3; $i++) {
            $this->targets[] = $this->_makeEntry("Target $i", $siteId);
        }

        $this->source = $this->_makeEntry('<b>Source</b> <i>entry</i>', $siteId, array_map(fn (Entry $entry): ?int => $entry->id, $this->targets));
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getFields()->deleteField($this->field);

        parent::_after();
    }

    /**
     * @param string $definitions The query’s variable definitions
     * @param string $arguments The relation field’s arguments, with `{0}`–`{2}` standing in for the targets’ IDs
     * @param array $variables The query variables, with `{0}`–`{2}` standing in for the targets’ IDs and `{language}` for the primary site’s language
     * @param int[] $expectedTargets The indexes of the targets the relation field should return
     */
    #[DataProvider('relationFieldDataProvider')]
    public function testRelationFieldArguments(string $definitions, string $arguments, array $variables, array $expectedTargets): void
    {
        $ids = array_map(fn (Entry $entry): string => (string)$entry->id, $this->targets);
        $placeholders = ['{0}', '{1}', '{2}', '{language}'];
        $replacements = [...$ids, Craft::$app->getSites()->getPrimarySite()->language];
        $arguments = str_replace($placeholders, $replacements, $arguments);
        $variables = array_map(fn ($value) => is_string($value) ? str_replace($placeholders, $replacements, $value) : $value, $variables);

        $data = $this->_executeQuery(
            sprintf('query (%s) { entry(id: %d) { ... on listVariablesType_Entry { listVariablesRelated(%s) { id } } } }', $definitions, $this->source->id, $arguments),
            $variables,
        );

        self::assertSame(
            array_map(fn (int $i): array => ['id' => $ids[$i]], $expectedTargets),
            $data['entry']['listVariablesRelated'],
        );
    }

    public static function relationFieldDataProvider(): array
    {
        $twoVariables = '$first: QueryArgument, $second: QueryArgument';

        return [
            'variable and literal' => ['$first: QueryArgument', 'id: [$first, {2}]', ['first' => '{0}'], [0, 2]],
            'multiple variables' => [$twoVariables, 'id: [$first, $second]', ['first' => '{1}', 'second' => '{2}'], [1, 2]],
            'null and unset variables' => [$twoVariables, 'id: [$first, $second, {1}]', ['first' => null], [1]],
            'language' => ['$language: String', 'language: [$language]', ['language' => '{language}'], [0, 1, 2]],
        ];
    }

    public function testDirectiveArguments(): void
    {
        $data = $this->_executeQuery(
            sprintf('query ($tag: String) { entry(id: %d) { title @stripTags(allowed: [$tag, "u"]) } }', $this->source->id),
            ['tag' => 'i'],
        );

        self::assertSame('Source <i>entry</i>', $data['entry']['title']);
    }

    private function _executeQuery(string $query, array $variables): array
    {
        $gql = Craft::$app->getGql();
        $schema = $gql->getPublicSchema() ?? throw new RuntimeException('No public schema.');
        $schema->scope = [
            "sections.{$this->section->uid}:read",
            sprintf('sites.%s:read', Craft::$app->getSites()->getPrimarySite()->uid),
        ];
        $gql->setActiveSchema($schema);

        $response = $gql->executeQuery($schema, $query, $variables);
        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));

        return $response['data'];
    }

    /**
     * @param int[] $relatedIds
     */
    private function _makeEntry(string $title, int $siteId, array $relatedIds = []): Entry
    {
        $entry = new Entry();
        $entry->sectionId = $this->section->id;
        $entry->typeId = $this->entryType->id;
        $entry->title = $title;
        $entry->siteId = $siteId;

        if ($relatedIds !== []) {
            $entry->setFieldValue('listVariablesRelated', $relatedIds);
        }

        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException("Could not save entry \"$title\".");
        }

        return $entry;
    }
}
