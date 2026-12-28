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
use craft\queue\Queue as DatabaseQueue;
use craft\queue\QueueInterface;
use RuntimeException;
use yii\db\Transaction;
use yii\queue\Queue;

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

    private ?DatabaseQueue $queue = null;

    private ?Transaction $transaction = null;

    /** @var array<string, ElementInterface> */
    private array $pendingOwners = [];

    /** @var array<string, ElementInterface> */
    private array $affected = [];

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
        $this->queue = $queue instanceof DatabaseQueue ? $queue : null;

        try {
            parent::execute($queue);
        } finally {
            $this->queue = null;
            $this->transaction?->rollBack();
            $this->transaction = null;
            $this->pendingOwners = [];
            $this->affected = [];
        }
    }

    protected function setProgress(Queue|QueueInterface $queue, float $progress, ?string $label = null): void
    {
        // Updating progress inside the transaction would hold the queue mutex until commit.
        if (!$this->transaction) {
            parent::setProgress($queue, $progress, $label);
        }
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

        if (!$this->transaction) {
            // MySQL's default snapshot would hide a reservation released by another worker.
            $db = Craft::$app->getDb();
            $this->transaction = $db->beginTransaction($db->getIsMysql() && !$db->getTransaction() ? Transaction::READ_COMMITTED : null);
        }

        Db::update(Table::ELEMENTS_SITES, [
            'title' => $title,
            'content' => $content,
        ], ['id' => $item['id']], updateTimestamp: false);

        $element = Craft::$app->getElements()->getElementById($item['elementId'], $item['type'], $item['siteId'], [
            'archived' => (bool)$item['archived'],
            'trashed' => null,
        ]);
        $owners = [];
        if ($element) {
            $this->indexElement($element);
            unset($this->pendingOwners["$element->id:$element->siteId"]);
            $this->collectOwners($element, $owners);
        }

        // Consecutive siblings share a single refresh of their owners' Matrix fields.
        foreach (array_diff_key($this->pendingOwners, $owners) as $owner) {
            $this->indexElement($owner);
        }
        $this->pendingOwners = $owners;
    }

    protected function afterBatch(): void
    {
        if (!$this->transaction) {
            return;
        }

        foreach ($this->pendingOwners as $owner) {
            $this->indexElement($owner);
        }
        $this->pendingOwners = [];

        if ($this->queue && !$this->queue->isReserved($this->queue->getJobId())) {
            // Stop BaseBatchedJob from queuing another batch. execute() rolls this one back.
            $this->itemOffset = $this->totalItems();
            return;
        }

        $this->transaction->commit();
        $this->transaction = null;
        foreach ($this->affected as $element) {
            Craft::$app->getElements()->invalidateCachesForElement($element);
        }
        $this->affected = [];
    }

    private function indexElement(ElementInterface $element): void
    {
        $key = "searchindex:$element->id:$element->siteId";
        $this->affected[$key] = $element;

        if (!ElementHelper::isRevision($element)) {
            // Craft holds released locks until commit, so Search can reclaim this one without contention.
            $mutex = Craft::$app->getMutex();
            if (!$mutex->acquire($key)) {
                throw new RuntimeException("Could not acquire the search index lock: $key");
            }
            $mutex->release($key);
            Craft::$app->getSearch()->indexElementAttributes($element);
        }
    }

    /** @param array<string, ElementInterface> $owners */
    private function collectOwners(ElementInterface $element, array &$owners): void
    {
        if ($element instanceof NestedElementInterface && $element->getField()?->searchable) {
            foreach ($element->getOwners(['site' => $element->getSite(), 'revisions' => false]) as $owner) {
                $key = "$owner->id:$owner->siteId";
                if (!isset($owners[$key])) {
                    $owners[$key] = $owner;
                    $this->collectOwners($owner, $owners);
                }
            }
        }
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
