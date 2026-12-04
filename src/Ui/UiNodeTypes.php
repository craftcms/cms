<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui;

use CraftCms\Cms\Component\TypeRegistry;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Nodes\Action;
use CraftCms\Cms\Ui\Nodes\ActionMenu;
use CraftCms\Cms\Ui\Nodes\AssetIndexingSessions;
use CraftCms\Cms\Ui\Nodes\Button;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Card;
use CraftCms\Cms\Ui\Nodes\CopyAttribute;
use CraftCms\Cms\Ui\Nodes\ElementIndex;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Form;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Nodes\LineBreak;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Nodes\Missing;
use CraftCms\Cms\Ui\Nodes\Outlet;
use CraftCms\Cms\Ui\Nodes\QueueTracker;
use CraftCms\Cms\Ui\Nodes\Scope;
use CraftCms\Cms\Ui\Nodes\Separator;
use CraftCms\Cms\Ui\Nodes\Tab;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Nodes\TemplateContent;
use CraftCms\Cms\Ui\Nodes\TextContent;
use Illuminate\Container\Attributes\Singleton;

/**
 * Registers Node type classes available to Control Panel UIs.
 *
 * @extends TypeRegistry<Node>
 *
 * @since 6.0.0
 */
#[Singleton]
class UiNodeTypes extends TypeRegistry
{
    protected const string CONTRACT = Node::class;

    protected const array DEFAULT_TYPES = [
        Action::class,
        ActionMenu::class,
        AssetIndexingSessions::class,
        Button::class,
        Callout::class,
        Card::class,
        Form::class,
        CopyAttribute::class,
        ElementIndex::class,
        Field::class,
        Group::class,
        Heading::class,
        HiddenField::class,
        LineBreak::class,
        MarkdownContent::class,
        Missing::class,
        Outlet::class,
        QueueTracker::class,
        Scope::class,
        Separator::class,
        Tab::class,
        Table::class,
        TemplateContent::class,
        TextContent::class,
    ];
}
