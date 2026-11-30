<?php

declare(strict_types=1);

namespace CraftCms\Cms\Tests\Feature\Queue\TestClasses;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Queue\BatchedElementJob;
use CraftCms\Cms\Queue\JobProgress;
use RuntimeException;

class TestBatchedElementJob extends BatchedElementJob
{
    protected ?string $description = 'Test Element Job';

    /**
     * @var array<int, int>
     */
    public array $processedElementIds = [];

    public ?int $cancelAfterElements = null;

    public ?int $failAfterElements = null;

    /**
     * @param  class-string<ElementInterface>  $elementType
     * @param  array<string, mixed>  $criteria
     */
    public function __construct(
        string $elementType,
        array $criteria = [],
    ) {
        parent::__construct();

        $this->elementType = $elementType;
        $this->criteria = $criteria;
    }

    protected function processElement(ElementInterface $element): void
    {
        if ($this->failAfterElements !== null && count($this->processedElementIds) >= $this->failAfterElements) {
            throw new RuntimeException('Element failed');
        }

        $this->processedElementIds[] = $element->id;

        if ($this->cancelAfterElements !== null && count($this->processedElementIds) >= $this->cancelAfterElements) {
            app(JobProgress::class)->cancel($this->job->uuid());
        }
    }
}
