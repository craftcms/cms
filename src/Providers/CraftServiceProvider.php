<?php

declare(strict_types=1);

namespace CraftCms\Cms\Providers;

use CraftCms\Cms\Ai\AiServiceProvider;
use CraftCms\Cms\Asset\AssetServiceProvider;
use CraftCms\Cms\Auth\AuthServiceProvider;
use CraftCms\Cms\Canary\CanaryServiceProvider;
use CraftCms\Cms\Config\ConfigServiceProvider;
use CraftCms\Cms\Console\ConsoleServiceProvider;
use CraftCms\Cms\Database\DatabaseServiceProvider;
use CraftCms\Cms\Debug\DebugServiceProvider;
use CraftCms\Cms\Deprecator\DeprecatorServiceProvider;
use CraftCms\Cms\Element\ElementServiceProvider;
use CraftCms\Cms\Email\EmailServiceProvider;
use CraftCms\Cms\Entry\EntryServiceProvider;
use CraftCms\Cms\Experiment\ExperimentsServiceProvider;
use CraftCms\Cms\Field\FieldsServiceProvider;
use CraftCms\Cms\FieldLayout\FieldLayoutServiceProvider;
use CraftCms\Cms\Gql\GqlServiceProvider;
use CraftCms\Cms\Import\ImportServiceProvider;
use CraftCms\Cms\JsonLd\JsonLdServiceProvider;
use CraftCms\Cms\Mcp\McpServiceProvider;
use CraftCms\Cms\OpenGraph\OpenGraphServiceProvider;
use CraftCms\Cms\Plugin\PluginServiceProvider;
use CraftCms\Cms\ProjectConfig\ProjectConfigServiceProvider;
use CraftCms\Cms\Queue\QueueServiceProvider;
use CraftCms\Cms\Release\ReleaseServiceProvider;
use CraftCms\Cms\Route\RouteServiceProvider;
use CraftCms\Cms\Section\SectionServiceProvider;
use CraftCms\Cms\Structure\StructureServiceProvider;
use CraftCms\Cms\Translation\TranslationServiceProvider;
use CraftCms\Cms\Twig\TwigServiceProvider;
use CraftCms\Cms\Update\UpdatesServiceProvider;
use CraftCms\Cms\User\UserServiceProvider;
use CraftCms\Cms\View\ViewServiceProvider;
use CraftCms\Cms\Workflow\UserReview\UserReviewServiceProvider;
use CraftCms\Cms\Workflow\WorkflowServiceProvider;
use Illuminate\Support\AggregateServiceProvider;
use Laravel\Passport\PassportServiceProvider;
use Override;

/**
 * @since 6.0.0
 */
class CraftServiceProvider extends AggregateServiceProvider
{
    #[Override]
    protected $providers = [
        ConfigServiceProvider::class,
        AuthServiceProvider::class,
        FilesystemServiceProvider::class,
        TranslationServiceProvider::class,
        DatabaseServiceProvider::class,
        ViewServiceProvider::class,
        TwigServiceProvider::class,
        ProjectConfigServiceProvider::class,
        DeprecatorServiceProvider::class,
        DebugServiceProvider::class,
        RouteServiceProvider::class,
        PassportServiceProvider::class,
        McpServiceProvider::class,
        AiServiceProvider::class,
        AppServiceProvider::class,
        ConsoleServiceProvider::class,
        ElementServiceProvider::class,
        ReleaseServiceProvider::class,
        EmailServiceProvider::class,
        GqlServiceProvider::class,
        PluginServiceProvider::class,
        AssetServiceProvider::class,
        UpdatesServiceProvider::class,
        CanaryServiceProvider::class,
        ExperimentsServiceProvider::class,
        UserServiceProvider::class,
        FieldsServiceProvider::class,
        FieldLayoutServiceProvider::class,
        SectionServiceProvider::class,
        JsonLdServiceProvider::class,
        OpenGraphServiceProvider::class,
        EntryServiceProvider::class,
        WorkflowServiceProvider::class,
        UserReviewServiceProvider::class,
        StructureServiceProvider::class,
        QueueServiceProvider::class,
        ImportServiceProvider::class,
    ];
}
