<?php

declare(strict_types=1);

namespace CraftCms\Cms\Activity\EventTypes;

use CraftCms\Cms\Activity\ActivityEventType;
use CraftCms\Cms\Activity\Models\ActivityEvent;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Site\Data\Site;
use UnexpectedValueException;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class ElementMoved extends ActivityEventType
{
    protected const string LABEL = 'Moved';

    protected const string ICON = 'arrows-up-down-left-right';

    /**
     * @param  array{structure: string, parent: array{type: string, id: string, label: string}|null, previousSibling: array{type: string, id: string, label: string}|null}  $origin
     * @param  array{structure: string, parent: array{type: string, id: string, label: string}|null, previousSibling: array{type: string, id: string, label: string}|null}  $destination
     */
    public function __construct(
        ElementInterface $subject,
        ?Site $site,
        private readonly array $origin,
        private readonly array $destination,
    ) {
        parent::__construct(subject: $subject, site: $site);
    }

    public function data(): array
    {
        return [
            'origin' => $this->origin,
            'destination' => $this->destination,
        ];
    }

    public static function format(ActivityEvent $event): string
    {
        return t(
            'Moved this {type} from {origin} to {destination}',
            [
                'type' => self::subjectTypeName($event),
                'origin' => self::positionDescription($event->data['origin']),
                'destination' => self::positionDescription($event->data['destination']),
            ],
        );
    }

    private static function positionDescription(mixed $position): string
    {
        if (! is_array($position)) {
            throw new UnexpectedValueException('Activity movement positions must be arrays.');
        }

        $parent = $position['parent']['label'] ?? null;
        $previousSibling = $position['previousSibling']['label'] ?? null;

        return match (true) {
            $parent !== null && $previousSibling !== null => t(
                'the position after {previousSibling} in {parent}',
                ['parent' => $parent, 'previousSibling' => $previousSibling],
            ),
            $parent !== null => t(
                'the first position in {parent}',
                ['parent' => $parent],
            ),
            $previousSibling !== null => t(
                'the position after {previousSibling} at the top level',
                ['previousSibling' => $previousSibling],
            ),
            default => t('the first position at the top level'),
        };
    }
}
