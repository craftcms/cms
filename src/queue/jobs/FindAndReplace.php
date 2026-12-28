<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\queue\jobs;

use Craft;
use craft\base\Batchable;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\db\Query;
use craft\db\QueryBatcher;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
use craft\i18n\Translation;
use craft\queue\BaseBatchedJob;

/**
 * FindAndReplace job
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class FindAndReplace extends BaseBatchedJob
{
    /**
     * @var string|null The search text
     */
    public ?string $find = null;

    /**
     * @var string|null The replacement text
     */
    public ?string $replace = null;

    protected function loadData(): Batchable
    {
        $where = [
            'or',
            ['like', 'title', $this->find],
        ];

        if (Craft::$app->getDb()->getIsPgsql()) {
            $where[] = ['like', 'CAST("content" AS TEXT)', $this->find];
        } else {
            $where[] = ['like', "content", $this->find];
        }

        return new QueryBatcher(
            (new Query())
                ->select(['es.id', 'es.elementId', 'es.siteId', 'es.title', 'es.content', 'e.type', 'e.archived'])
                ->from(['es' => Table::ELEMENTS_SITES])
                ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[es.elementId]]')
                ->orderBy(['es.id' => SORT_ASC])
                ->where($where),
        );
    }

    public function execute($queue): void
    {
        // for this job, we need to ensure the offset is zero for each batch;
        // that's because the items from previous batch will no longer match the query when we start the second one,
        // so setting offset at e.g. 100 after the first batch, would mean doing find and replace on the first 100 records,
        // skipping next 100, running it on the 3rd set of records and so on
        $this->itemOffset = 0;

        parent::execute($queue);
    }

    protected function processItem(mixed $item): void
    {
        if (is_string($item['content'])) {
            $item['content'] = Json::decode($item['content']);
        }

        $title = $item['title'];
        $content = $item['content'];
        $this->replaceRecursive($title);
        $this->replaceRecursive($content);

        if ($title === $item['title'] && $content === $item['content']) {
            return;
        }

        $affected = Craft::$app->getDb()->transaction(function () use ($item, $title, $content): array {
            Db::update(Table::ELEMENTS_SITES, [
                'title' => $title,
                'content' => $content,
            ], [
                'id' => $item['id'],
            ], updateTimestamp: false);

            $element = Craft::$app->getElements()->getElementById($item['elementId'], $item['type'], $item['siteId'], [
                'archived' => (bool)$item['archived'],
            ]);
            return $element ? $this->indexElement($element, $content === $item['content'] ? [] : null) : [];
        });

        foreach ($affected as $element) {
            Craft::$app->getElements()->invalidateCachesForElement($element);
        }
    }

    /**
     * @param string[]|null $fieldHandles
     * @return ElementInterface[] Elements whose caches should be invalidated after commit.
     */
    private function indexElement(ElementInterface $element, ?array $fieldHandles): array
    {
        if (!ElementHelper::isRevision($element)) {
            Craft::$app->getSearch()->indexElementAttributes($element, $fieldHandles);
        }

        $affected = [$element];
        $field = $element instanceof NestedElementInterface ? $element->getField() : null;
        if ($field?->searchable) {
            foreach ($element->getOwners(['site' => $element->getSite(), 'revisions' => false]) as $owner) {
                array_push($affected, ...$this->indexElement($owner, [$field->handle]));
            }
        }
        return $affected;
    }

    private function replaceRecursive(string|array|null &$value): void
    {
        if ($value === null) {
            return;
        }

        if (is_string($value)) {
            $value = str_replace($this->find, $this->replace, $value);
            return;
        }

        foreach ($value as &$v) {
            if (is_string($v) || is_array($v)) {
                $this->replaceRecursive($v);
            }
        }
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('app', 'Replacing “{find}” with “{replace}”', [
            'find' => $this->find,
            'replace' => $this->replace,
        ]);
    }
}
