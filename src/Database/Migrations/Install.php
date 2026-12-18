<?php

declare(strict_types=1);

/** @noinspection RepetitiveMethodCallsInspection */

namespace CraftCms\Cms\Database\Migrations;

use Closure;
use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Asset\Enums\FileKind;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Console\PromptTask;
use CraftCms\Cms\Console\TerminalCommands;
use CraftCms\Cms\Database\Expressions\JsonExtract;
use CraftCms\Cms\Database\LaravelMigrations;
use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Migrations\Event\TablesCreated;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Database\TrigramExtension;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Plugin\Exceptions\InvalidPluginException;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Section\Enums\DefaultPlacement;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Shared\Exceptions\OperationAbortedException;
use CraftCms\Cms\Shared\Models\Info;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Prompts\Support\Logger;
use RuntimeException;
use Throwable;

use function CraftCms\Cms\craftAuth;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\warning;

/**
 * @since 6.0.0
 */
class Install extends Migration
{
    public function __construct(
        public ?string $username = null,
        public ?string $password = null,
        public ?string $email = null,
        public ?Site $site = null,
        public ?string $timezone = null,
        public bool $applyProjectConfigYaml = true,
    ) {
        parent::__construct();
    }

    private function task(string $label, Closure $callback): void
    {
        if ($this->silent) {
            $callback();

            return;
        }

        PromptTask::run(
            label: str($label)->finish('...')->toString(),
            callback: function (Logger $logger) use ($callback, $label): void {
                $callback($logger);
                $logger->label($label);
            },
            keepSummary: true,
            output: $this->output,
        );
    }

    public function up(): void
    {
        if (! $this->_validateProjectConfig($error)) {
            $message = "Project config validation failed: $error Run `".app(TerminalCommands::class)->composer('install').'` or remove your `config/craft/project/` folder and try again.';

            error($message);
            error('Aborting install.');

            throw new OperationAbortedException($message);
        }

        $this->task('Set up database', function (?Logger $logger = null): void {
            $logger?->subLabel('Ensuring Laravel tables exist...');
            $this->createLaravelTables();
            $logger?->success('Laravel tables created.');

            $logger?->subLabel('Creating tables...');
            $this->createTables($logger);
            $logger?->success('Craft tables created.');

            $logger?->subLabel('Creating indexes...');
            $this->createIndexes();
            $logger?->success('Indexes created.');

            $logger?->subLabel('Adding foreign keys...');
            $this->addForeignKeys();
            $logger?->success('Foreign keys added.');

            // SQLite rebuilds tables for foreign keys without preserving expression indexes.
            if (DB::isSqlite()) {
                Schema::table(Table::ELEMENTS_SITES, fn (Blueprint $table) => $table->rawIndex('lower("uri"), "siteId"', 'sites_uri_siteid_index'));
            }
        });

        event(new TablesCreated);

        DB::afterCommit(function (): void {
            try {
                $this->insertDefaultData();
            } catch (Throwable $e) {
                error("Error inserting default data: {$e->getMessage()}");
                info($e->getTraceAsString());
            }
        });
    }

    /**
     * Creates Laravel tables we rely on
     * if they don't exist yet.
     */
    public function createLaravelTables(): void
    {
        app(LaravelMigrations::class)->ensureTables();
    }

    /**
     * Creates the tables.
     */
    public function createTables(?Logger $logger = null): void
    {
        $this->dropEmptyStarterTable(Table::USERS);

        $logger?->subLabel('activityevents');
        Schema::create(Table::ACTIVITYEVENTS, function (Blueprint $table): void {
            $table->id();
            $table->string('eventType');
            $table->string('source');
            $table->string('actorType');
            $table->unsignedBigInteger('actorId')->nullable();
            $table->string('subjectType')->nullable();
            $table->string('subjectId')->nullable();
            $table->unsignedBigInteger('siteId')->nullable();
            $table->unsignedBigInteger('rootEventId')->nullable();
            $table->string('operationId')->nullable();
            $table->jsonb('payload');
            $table->dateTime('occurredAt');
        });

        $logger?->subLabel('addresses');
        Schema::create(Table::ADDRESSES, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('primaryOwnerId')->nullable();
            $table->integer('fieldId')->nullable();
            $table->string('countryCode');
            $table->string('administrativeArea')->nullable();
            $table->string('locality')->nullable();
            $table->string('dependentLocality')->nullable();
            $table->string('postalCode')->nullable();
            $table->string('sortingCode')->nullable();
            $table->string('addressLine1')->nullable();
            $table->string('addressLine2')->nullable();
            $table->string('addressLine3')->nullable();
            $table->string('organization')->nullable();
            $table->string('organizationTaxId')->nullable();
            $table->string('fullName')->nullable();
            $table->string('firstName')->nullable();
            $table->string('lastName')->nullable();
            $table->string('latitude')->nullable();
            $table->string('longitude')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
        });

        $logger?->subLabel('agent_guidance');
        Schema::create(Table::AGENT_GUIDANCE, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('siteId')->nullable();
            $table->integer('userId')->nullable();
            $table->mediumText('body');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('agent_skills');
        Schema::create(Table::AGENT_SKILLS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('title');
            $table->string('description');
            $table->mediumText('body');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('assetindexdata');
        Schema::create(Table::ASSETINDEXDATA, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('sessionId');
            $table->integer('volumeId');
            $table->text('uri')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->dateTime('timestamp')->nullable();
            $table->boolean('isDir')->default(false)->nullable();
            $table->integer('recordId')->nullable();
            $table->string('status')->default('pending');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('assetindexingsessions');
        Schema::create(Table::ASSETINDEXINGSESSIONS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->text('indexedVolumes')->nullable();
            $table->integer('totalEntries')->nullable();
            $table->integer('processedEntries')->default(0);
            $table->boolean('listEmptyFolders')->default(false)->nullable();
            $table->boolean('analyzeImages')->default(false);
            $table->boolean('isCli')->default(false)->nullable();
            $table->boolean('actionRequired')->nullable()->default(false);
            $table->boolean('processIfRootEmpty')->default(false)->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('assets');
        Schema::create(Table::ASSETS, function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->integer('volumeId')->nullable();
            $table->integer('folderId');
            $table->integer('uploaderId')->nullable();
            $table->string('filename');
            $table->string('mimeType')->nullable();
            $table->string('kind', 50)->default(FileKind::Unknown->value);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->string('focalPoint', 13)->nullable()->default(null);
            $table->json('analysis')->nullable();
            // Generated from analysis, so images can be filtered by it. Postgres can only add stored generated columns.
            $imageType = $table->string('imageType', 20)->nullable();
            DB::getDriverName() === 'pgsql'
                ? $imageType->storedAs(new JsonExtract('analysis', 'type'))
                : $imageType->virtualAs(new JsonExtract('analysis', 'type'));
            $table->string('previewText', AssetsHelper::PREVIEW_TEXT_LENGTH)->nullable();
            $table->boolean('deletedWithVolume')->nullable();
            $table->boolean('trashedFileExists')->default(false);
            $table->dateTime('dateModified')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
        });

        $logger?->subLabel('upload_sessions');
        Schema::create(Table::UPLOADSESSIONS, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('owner');
            $table->string('handler');
            $table->string('uploader');
            $table->string('disk');
            $table->string('filename');
            $table->unsignedBigInteger('size');
            $table->unsignedBigInteger('chunkSize')->default(1);
            $table->jsonb('parameters');
            $table->jsonb('state');
            $table->jsonb('result')->nullable();
            $table->dateTime('expiresAt')->index();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
        });

        $logger?->subLabel('assets_sites');
        Schema::create(Table::ASSETS_SITES, function (Blueprint $table): void {
            $table->integer('assetId');
            $table->integer('siteId');
            $table->text('alt')->nullable();
            $table->primary(['assetId', 'siteId']);
        });

        $logger?->subLabel('imagehashes');
        Schema::create(Table::IMAGEHASHES, function (Blueprint $table): void {
            $table->integer('assetId');
            $table->tinyInteger('band');
            $table->char('value', 4);
            $table->primary(['assetId', 'band']);
        });

        $logger?->subLabel('imagetransformindex');
        Schema::create(Table::IMAGETRANSFORMINDEX, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('assetId');
            $table->string('filename')->nullable();
            $table->string('format')->nullable();
            $table->string('transformString');
            $table->boolean('fileExists')->default(false);
            $table->boolean('inProgress')->default(false);
            $table->boolean('error')->default(false);
            $table->dateTime('dateIndexed')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('imagetransforms');
        Schema::create(Table::IMAGETRANSFORMS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('name');
            $table->string('handle');
            $table->enum('mode', ['stretch', 'fit', 'crop', 'letterbox'])->default('crop');
            $table->enum('position', ['top-left', 'top-center', 'top-right', 'center-left', 'center-center', 'center-right', 'bottom-left', 'bottom-center', 'bottom-right'])->default('center-center');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('format')->nullable();
            $table->integer('quality')->nullable();
            $table->enum('interlace', ['none', 'line', 'plane', 'partition'])->default('none');
            $table->string('fill', 11)->nullable()->default(null);
            $table->boolean('upscale')->default(true);
            $table->json('parameters')->nullable();
            $table->dateTime('parameterChangeTime')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('authenticator');
        Schema::create(Table::AUTHENTICATOR, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('userId');
            $table->string('auth2faSecret')->default(null)->nullable();
            $table->unsignedInteger('oldTimestamp')->default(null)->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
        });

        $logger?->subLabel('bulkopevents');
        Schema::create(Table::BULKOPEVENTS, function (Blueprint $table): void {
            $table->char('key', 10);
            $table->string('senderClass');
            $table->string('eventName');
            $table->dateTime('timestamp');
            $table->primary(['key', 'senderClass', 'eventName']);
        });

        $logger?->subLabel('changedattributes');
        Schema::create(Table::CHANGEDATTRIBUTES, function (Blueprint $table): void {
            $table->integer('elementId');
            $table->integer('siteId');
            $table->string('attribute');
            $table->dateTime('dateUpdated');
            $table->boolean('propagated');
            $table->integer('userId')->nullable();
            $table->primary(['elementId', 'siteId', 'attribute']);
        });

        $logger?->subLabel('changedfields');
        Schema::create(Table::CHANGEDFIELDS, function (Blueprint $table): void {
            $table->integer('elementId');
            $table->integer('siteId');
            $table->integer('fieldId');
            $table->char('layoutElementUid', 36)->default('0');
            $table->dateTime('dateUpdated');
            $table->boolean('propagated');
            $table->integer('userId')->nullable();
            $table->primary(['elementId', 'siteId', 'fieldId', 'layoutElementUid']);
        });

        $logger?->subLabel('contentblocks');
        Schema::create(Table::CONTENTBLOCKS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('primaryOwnerId')->nullable();
            $table->integer('fieldId')->nullable();
        });

        $logger?->subLabel('releases');
        Schema::create(Table::RELEASES, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('name');
            $table->text('description')->nullable();
            $table->dateTime('targetDate')->nullable();
            $table->dateTime('publishedAt')->nullable();
            $table->string('status')->default('draft');
            $table->integer('createdById')->nullable();
            $table->integer('scheduledById')->nullable();
            $table->text('lastError')->nullable();
            $table->unsignedSmallInteger('publishAttempts')->default(0);
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->unique();
        });

        $logger?->subLabel('releaseitems');
        Schema::create(Table::RELEASE_ITEMS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('releaseId');
            $table->integer('draftId')->nullable();
            $table->integer('canonicalId');
            $table->integer('publishedElementId')->nullable();
            $table->dateTime('publishedAt')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
        });

        /** @todo change back to Table::DEPRECATIONERRORS once larastan is updated */
        $logger?->subLabel('deprecationerrors');
        Schema::create(Table::DEPRECATIONERRORS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('key');
            $table->string('fingerprint');
            $table->dateTime('lastOccurrence');
            $table->string('file');
            $table->unsignedSmallInteger('line')->nullable();
            $table->text('message')->nullable();
            $table->jsonb('traces')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('drafts');
        Schema::create(Table::DRAFTS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('canonicalId')->nullable();
            $table->integer('creatorId')->nullable();
            $table->boolean('provisional')->default(false);
            $table->string('name');
            $table->text('notes')->nullable();
            $table->boolean('trackChanges')->default(false);
            $table->dateTime('dateLastMerged')->nullable();
            $table->boolean('saved')->default(true);
        });

        $logger?->subLabel('elementactivity');
        Schema::create(Table::ELEMENTACTIVITY, function (Blueprint $table): void {
            $table->integer('elementId');
            $table->integer('userId');
            $table->integer('siteId');
            $table->integer('draftId')->nullable();
            $table->string('type');
            $table->dateTime('timestamp')->nullable();
            $table->primary(['elementId', 'userId', 'type']);
        });

        $logger?->subLabel('elements');
        Schema::create(Table::ELEMENTS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('canonicalId')->nullable();
            $table->integer('draftId')->nullable();
            $table->integer('revisionId')->nullable();
            $table->integer('fieldLayoutId')->nullable();
            $table->string('type');
            $table->boolean('enabled')->default(true);
            $table->boolean('archived')->default(false);
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->dateTime('dateLastMerged')->nullable();
            $table->dateTime('dateDeleted')->nullable()->default(null);
            $table->boolean('deletedWithOwner')->nullable();
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('elements_bulkops');
        Schema::create(Table::ELEMENTS_BULKOPS, function (Blueprint $table): void {
            $table->integer('elementId');
            $table->char('key', 10);
            $table->dateTime('timestamp');
            $table->primary(['elementId', 'key']);
        });

        $logger?->subLabel('elements_resaves');
        Schema::create(Table::ELEMENTS_RESAVES, function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->char('key', 36);
            $table->integer('siteSettingsId')->nullable();
            $table->integer('ownerId')->nullable();
            $table->dateTime('timestamp');
            $table->index(['key', 'id']);
            $table->index(['key', 'siteSettingsId']);
            $table->index('timestamp');
        });

        $logger?->subLabel('elements_models');
        Schema::create(Table::ELEMENTS_MODELS, function (Blueprint $table): void {
            $table->integer('elementId')->primary();
            $table->string('modelType');
            $table->string('modelKey');
            $table->unique(['modelType', 'modelKey']);
        });

        $logger?->subLabel('elements_owners');
        Schema::create(Table::ELEMENTS_OWNERS, function (Blueprint $table): void {
            $table->integer('elementId');
            $table->integer('ownerId');
            $table->unsignedSmallInteger('sortOrder');
            $table->primary(['elementId', 'ownerId']);
        });

        $logger?->subLabel('elements_sites');
        Schema::create(Table::ELEMENTS_SITES, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('elementId');
            $table->integer('siteId');
            $table->string('title')->nullable();
            $table->string('slug')->nullable();
            $table->string('uri')->nullable();
            $table->jsonb('content')->nullable();
            $table->boolean('enabled')->default(true);
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('resourcepaths');
        Schema::create(Table::RESOURCEPATHS, function (Blueprint $table): void {
            $table->string('hash');
            $table->string('path');
            $table->primary('hash');
        });

        $logger?->subLabel('revisions');
        Schema::create(Table::REVISIONS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('canonicalId');
            $table->integer('creatorId')->nullable();
            $table->integer('num');
            $table->text('notes')->nullable();
        });

        $logger?->subLabel('sequences');
        Schema::create(Table::SEQUENCES, function (Blueprint $table): void {
            $table->string('name');
            $table->unsignedInteger('next')->default(1);
            $table->primary('name');
        });

        /** @todo Change when Larastan is updated */
        $logger?->subLabel('systemmessages');
        Schema::create(Table::SYSTEMMESSAGES, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('language');
            $table->string('key');
            $table->text('subject');
            $table->text('body');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('entries');
        Schema::create(Table::ENTRIES, function (Blueprint $table): void {
            $table->integer('id');
            $table->integer('sectionId')->nullable();
            $table->integer('parentId')->nullable();
            $table->integer('primaryOwnerId')->nullable();
            $table->integer('fieldId')->nullable();
            $table->integer('typeId');
            $table->dateTime('postDate')->nullable();
            $table->dateTime('expiryDate')->nullable();
            $table->enum('status', [
                Entry::STATUS_LIVE,
                Entry::STATUS_PENDING,
                Entry::STATUS_EXPIRED,
            ])->default(Entry::STATUS_LIVE);
            $table->boolean('deletedWithEntryType')->nullable();
            $table->boolean('deletedWithSection')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->primary('id');
        });

        $logger?->subLabel('entries_authors');
        Schema::create(Table::ENTRIES_AUTHORS, function (Blueprint $table): void {
            $table->integer('entryId');
            $table->integer('authorId');
            $table->unsignedSmallInteger('sortOrder');
            $table->primary(['entryId', 'authorId']);
        });

        $logger?->subLabel('entrytypes');
        Schema::create(Table::ENTRYTYPES, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('fieldLayoutId')->nullable();
            $table->string('name');
            $table->string('handle');
            $table->text('description')->nullable();
            $table->string('icon')->nullable();
            $table->string('color')->nullable();
            $table->string('uiLabelFormat')->default('{title}');
            $table->boolean('hasTitleField')->default(true);
            $table->string('titleTranslationMethod')->default(TranslationMethod::Site->value);
            $table->text('titleTranslationKeyFormat')->nullable();
            $table->string('titleFormat')->nullable();
            $table->boolean('allowLineBreaksInTitles')->default(false);
            $table->boolean('showSlugField')->default(true)->nullable();
            $table->string('slugTranslationMethod')->default(TranslationMethod::Site->value);
            $table->text('slugTranslationKeyFormat')->nullable();
            $table->boolean('showStatusField')->default(true)->nullable();
            $table->boolean('showPostDateField')->default(true);
            $table->boolean('showExpiryDateField')->default(true);
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->dateTime('dateDeleted')->nullable()->default(null);
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('workflows');
        Schema::create(Table::WORKFLOWS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('name');
            $table->jsonb('stages');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->unique();
        });

        $logger?->subLabel('workflowruns');
        Schema::create(Table::WORKFLOWRUNS, function (Blueprint $table): void {
            $table->id();
            $table->integer('workflowId')->nullable();
            $table->integer('draftId');
            $table->integer('authorId')->nullable();
            $table->unsignedBigInteger('activityRootEventId');
            $table->unsignedSmallInteger('currentStage')->default(0);
            $table->string('currentStageResult')->nullable();
            $table->string('status');
            $table->jsonb('payload')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
        });

        $logger?->subLabel('fieldlayouts');
        Schema::create(Table::FIELDLAYOUTS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('type');
            $table->jsonb('config')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->dateTime('dateDeleted')->nullable()->default(null);
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('fields');
        Schema::create(Table::FIELDS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->text('name');
            $table->string('handle', 64);
            $table->string('context')->default('global');
            $table->text('instructions')->nullable();
            $table->text('tip')->nullable();
            $table->text('warning')->nullable();
            $table->boolean('searchable')->default(true);
            $table->string('translationMethod')->default(TranslationMethod::None->value);
            $table->text('translationKeyFormat')->nullable();
            $table->string('type');
            $table->text('settings')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->dateTime('dateDeleted')->nullable()->default(null);
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('fieldreferences');
        Schema::create(Table::FIELDREFERENCES, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('fieldId');
            $table->uuid('fieldInstanceUid');
            $table->integer('sourceId');
            $table->integer('sourceSiteId')->nullable();
            $table->integer('targetId');
        });

        $logger?->subLabel('gqltokens');
        Schema::create(Table::GQLTOKENS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('name');
            $table->string('accessToken');
            $table->boolean('enabled')->default(true);
            $table->dateTime('expiryDate')->nullable();
            $table->dateTime('lastUsed')->nullable();
            $table->integer('schemaId')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('gqlschemas');
        Schema::create(Table::GQLSCHEMAS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('name');
            $table->jsonb('scope')->nullable();
            $table->boolean('isPublic')->default(false);
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        Schema::create(Table::EXPORT_PLANS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('name');
            $table->string('handle');
            $table->text('description')->nullable();
            $table->string('format', 20);
            $table->text('formatSettings')->nullable();
            $table->mediumText('steps');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->dateTime('dateDeleted')->nullable()->default(null);
            $table->char('uid', 36)->default('0');
        });

        Schema::create(Table::EXPORT_RUNS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->char('planUid', 36)->nullable();
            $table->string('planHandle')->nullable();
            $table->string('name');
            $table->string('status', 20);
            $table->unsignedTinyInteger('progress')->default(0);
            $table->unsignedInteger('total')->nullable();
            $table->unsignedInteger('exported')->default(0);
            $table->integer('userId')->nullable();
            $table->string('trigger', 20)->nullable();
            $table->string('format', 20);
            $table->string('filename');
            $table->string('path')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->text('error')->nullable();
            $table->text('warnings')->nullable();
            $table->dateTime('dateStarted')->nullable();
            $table->dateTime('dateFinished')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->unique();
        });

        Schema::create(Table::IMPORT_PLANS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('name');
            $table->string('handle');
            $table->text('description')->nullable();
            $table->mediumText('steps');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->dateTime('dateDeleted')->nullable()->default(null);
            $table->char('uid', 36)->default('0');
        });

        Schema::create(Table::IMPORT_RUNS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->char('planUid', 36)->nullable();
            $table->string('planHandle');
            $table->string('status', 20);
            $table->unsignedTinyInteger('progress')->default(0);
            $table->integer('userId')->nullable();
            $table->string('trigger', 20)->nullable();
            $table->longText('steps');
            $table->dateTime('dateStarted')->nullable();
            $table->dateTime('dateFinished')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->unique();
        });

        Schema::create(Table::IMPORT_RUN_ITEMS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('runId');
            $table->char('stepUid', 36);
            $table->unsignedInteger('item');
            $table->string('outcome', 20);
            // not a foreign key, as a failed new item's element was never saved
            $table->integer('elementId')->nullable();
        });

        /** @todo Change when Larastan is updated */
        $logger?->subLabel('info');
        Schema::create(Table::INFO, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('version', 50);
            $table->string('migrationsHash', 40)->nullable();
            $table->string('newestMigration')->nullable();
            $table->char('configVersion', 12)->default('000000000000');
            $table->dateTime('schedulerLastRanAt')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        if (! Schema::hasTable(Table::MIGRATIONS)) {
            app(Migrator::class)
                ->getRepository()
                ->createRepository();
        } elseif (! Schema::hasColumn(Table::MIGRATIONS, 'track')) {
            Schema::table(Table::MIGRATIONS, function (Blueprint $table): void {
                $table->string('track')->nullable()->after('id');
            });
        }

        $logger?->subLabel('plugins');
        Schema::create(Table::PLUGINS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('handle');
            $table->string('version');
            $table->string('schemaVersion');
            $table->string('migrationsHash', 40)->nullable();
            $table->dateTime('installDate');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('projectconfig');
        Schema::create(Table::PROJECTCONFIG, function (Blueprint $table): void {
            $table->string('path')->primary();
            $table->text('value');
        });

        $logger?->subLabel('jobprogress');
        Schema::create(Table::JOBPROGRESS, function (Blueprint $table): void {
            $table->string('uid')->primary();
            $table->string('description')->nullable();
            $table->unsignedTinyInteger('status')->default(1); // JobStatus::Pending
            $table->unsignedTinyInteger('progress')->default(0);
            $table->unsignedInteger('delay')->nullable();
            $table->string('progressLabel')->nullable();
            $table->text('error')->nullable();
            $table->dateTime('dateCompleted')->nullable();
            $table->dateTime('dateFailed')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
        });

        $logger?->subLabel('recoverycodes');
        Schema::create(Table::RECOVERYCODES, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('userId');
            $table->text('recoveryCodes')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
        });

        $logger?->subLabel('relations');
        Schema::create(Table::RELATIONS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('fieldId');
            $table->integer('sourceId');
            $table->integer('sourceSiteId')->nullable();
            $table->integer('targetId');
            $table->unsignedSmallInteger('sortOrder')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('routetokens');
        Schema::create(Table::ROUTETOKENS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->char('token', 32);
            $table->text('route')->nullable();
            $table->unsignedTinyInteger('usageLimit')->nullable();
            $table->unsignedTinyInteger('usageCount')->nullable();
            $table->dateTime('expiryDate');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('searchindexqueue');
        Schema::create(Table::SEARCHINDEXQUEUE, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('elementId');
            $table->integer('siteId');
            $table->boolean('reserved')->default(false);
            $table->dateTime('dateReserved')->nullable();
        });

        $logger?->subLabel('searchindexqueue_fields');
        Schema::create(Table::SEARCHINDEXQUEUE_FIELDS, function (Blueprint $table): void {
            $table->integer('jobId');
            $table->string('fieldHandle');

            $table->primary(['jobId', 'fieldHandle']);
        });

        $logger?->subLabel('sections');
        Schema::create(Table::SECTIONS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('structureId')->nullable();
            $table->integer('workflowId')->nullable();
            $table->string('name');
            $table->string('handle');
            $table->enum('type', [
                SectionType::Single->value,
                SectionType::Channel->value,
                SectionType::Structure->value,
            ])->default(SectionType::Channel->value);
            $table->boolean('enableVersioning')->default(false);
            $table->unsignedSmallInteger('minAuthors')->default(1);
            $table->unsignedSmallInteger('maxAuthors')->nullable();
            $table->string('propagationMethod')->default(PropagationMethod::All->value);
            $table->enum('defaultPlacement', [
                DefaultPlacement::Beginning->value,
                DefaultPlacement::End->value,
            ])->default(DefaultPlacement::End->value);
            $table->jsonb('previewTargets')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->dateTime('dateDeleted')->nullable()->default(null);
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('sections_entrytypes');
        Schema::create(Table::SECTIONS_ENTRYTYPES, function (Blueprint $table): void {
            $table->integer('sectionId');
            $table->integer('typeId');
            $table->unsignedSmallInteger('sortOrder');
            $table->string('name')->nullable();
            $table->string('handle')->nullable();
            $table->text('description')->nullable();

            $table->primary(['sectionId', 'typeId']);
        });

        $logger?->subLabel('sections_sites');
        Schema::create(Table::SECTIONS_SITES, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('sectionId');
            $table->integer('siteId');
            $table->boolean('hasUrls')->default(true);
            $table->text('uriFormat')->nullable();
            $table->string('template', 500)->nullable();
            $table->string('route', 500)->nullable();
            $table->boolean('enabledByDefault')->default(true);
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('shunnedmessages');
        Schema::create(Table::SHUNNEDMESSAGES, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('userId');
            $table->string('message');
            $table->dateTime('expiryDate')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('sites');
        Schema::create(Table::SITES, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('groupId');
            $table->boolean('primary');
            $table->string('enabled')->default('true');
            $table->string('name');
            $table->string('handle');
            $table->string('language');
            $table->boolean('hasUrls')->default(false);
            $table->string('baseUrl')->nullable();
            $table->unsignedSmallInteger('sortOrder')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->dateTime('dateDeleted')->nullable()->default(null);
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('sitegroups');
        Schema::create(Table::SITEGROUPS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('name');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->dateTime('dateDeleted')->nullable()->default(null);
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('sso_identities');
        Schema::create(Table::SSO_IDENTITIES, function (Blueprint $table): void {
            $table->string('provider');
            $table->string('identityId');
            $table->integer('userId');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');

            $table->primary(['provider', 'identityId', 'userId']);
        });

        $logger?->subLabel('structureelements');
        Schema::create(Table::STRUCTUREELEMENTS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('structureId');
            $table->integer('elementId')->nullable();
            $table->unsignedInteger('root')->nullable();
            $table->integer('lft');
            $table->integer('rgt');
            $table->unsignedSmallInteger('level');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('structures');
        Schema::create(Table::STRUCTURES, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->unsignedSmallInteger('maxLevels')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->dateTime('dateDeleted')->nullable()->default(null);
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('usergroups');
        Schema::create(Table::USERGROUPS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('name');
            $table->string('handle');
            $table->text('description')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('usergroups_users');
        Schema::create(Table::USERGROUPS_USERS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('groupId');
            $table->integer('userId');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('userpermissions');
        Schema::create(Table::USERPERMISSIONS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->string('name');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('userpermissions_usergroups');
        Schema::create(Table::USERPERMISSIONS_USERGROUPS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('permissionId');
            $table->integer('groupId');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('userpermissions_users');
        Schema::create(Table::USERPERMISSIONS_USERS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('permissionId');
            $table->integer('userId');
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('userpreferences');
        Schema::create(Table::USERPREFERENCES, function (Blueprint $table): void {
            $table->integer('userId')->primary();
            $table->jsonb('preferences')->nullable();
        });

        $logger?->subLabel('users');
        Schema::create(Table::USERS, function (Blueprint $table): void {
            $table->integer('id');
            $table->integer('photoId')->nullable();
            $table->integer('affiliatedSiteId')->nullable();
            $table->boolean('active')->default(false);
            $table->boolean('pending')->default(false);
            $table->boolean('locked')->default(false);
            $table->boolean('suspended')->default(false);
            $table->boolean('admin')->default(false);
            $table->string('username')->nullable();
            $table->string('fullName')->nullable();
            $table->string('firstName')->nullable();
            $table->string('lastName')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->dateTime('lastLoginDate')->nullable();
            $table->string('lastLoginAttemptIp', 45)->nullable();
            $table->dateTime('invalidLoginWindowStart')->nullable();
            $table->unsignedTinyInteger('invalidLoginCount')->nullable();
            $table->dateTime('lastInvalidLoginDate')->nullable();
            $table->dateTime('lockoutDate')->nullable();
            $table->boolean('hasDashboard')->default(false);
            $table->string('unverifiedEmail')->nullable();
            $table->boolean('passwordResetRequired')->default(false);
            $table->dateTime('lastPasswordChangeDate')->nullable();
            $table->string('rememberToken', 100)->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');

            $table->primary('id');
        });

        $logger?->subLabel('volumefolders');
        Schema::create(Table::VOLUMEFOLDERS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('parentId')->nullable();
            $table->integer('volumeId')->nullable();
            $table->string('name');
            $table->string('path')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('volumes');
        Schema::create(Table::VOLUMES, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('fieldLayoutId')->nullable();
            $table->string('name');
            $table->string('handle');
            $table->string('disk');
            $table->boolean('hasUrls')->default(false);
            $table->string('subpath')->nullable();
            $table->string('assetTransformer')->nullable();
            $table->string('titleTranslationMethod')->default(TranslationMethod::Site->value);
            $table->text('titleTranslationKeyFormat')->nullable();
            $table->string('altTranslationMethod')->default(TranslationMethod::Site->value);
            $table->text('altTranslationKeyFormat')->nullable();
            $table->string('propagationMethod')->default(PropagationMethod::Custom->value);
            $table->unsignedSmallInteger('sortOrder')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->dateTime('dateDeleted')->nullable()->default(null);
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('webauthn');
        Schema::create(Table::WEBAUTHN, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('userId');
            $table->string('credentialId')->default(null)->nullable();
            $table->text('credential')->nullable();
            $table->string('credentialName')->default(null)->nullable();
            $table->dateTime('dateLastUsed')->nullable();
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('dashboardtabs');
        Schema::create(Table::DASHBOARD_TABS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('userId');
            $table->string('key');
            $table->string('name')->nullable();
            $table->unsignedSmallInteger('sortOrder')->nullable();
            $table->boolean('hidden')->default(false);
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });

        $logger?->subLabel('widgets');
        Schema::create(Table::WIDGETS, function (Blueprint $table): void {
            $table->integer('id', true);
            $table->integer('userId');
            $table->string('inheritedKey')->nullable();
            $table->string('tab')->nullable();
            $table->string('type');
            $table->unsignedSmallInteger('sortOrder')->nullable();
            $table->tinyInteger('colspan')->nullable();
            $table->string('color')->nullable()->default('gray');
            $table->jsonb('settings')->nullable();
            $table->boolean('hidden')->default(false);
            $table->dateTime('dateCreated');
            $table->dateTime('dateUpdated');
            $table->char('uid', 36)->default('0');
        });
    }

    private function dropEmptyStarterTable(string $table): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        if (DB::table($table)->exists()) {
            throw new RuntimeException("Craft cannot be installed because the existing [$table] table contains rows.");
        }

        Schema::drop($table);
    }

    public function createIndexes(): void
    {
        Schema::createIndex(Table::ADDRESSES, ['primaryOwnerId']);
        Schema::createIndex(Table::ACTIVITYEVENTS, ['actorType', 'actorId']);
        Schema::createIndex(Table::ACTIVITYEVENTS, ['subjectType', 'subjectId', 'siteId', 'occurredAt', 'id']);
        Schema::createIndex(Table::ACTIVITYEVENTS, ['occurredAt', 'id']);
        Schema::createIndex(Table::ACTIVITYEVENTS, ['rootEventId', 'occurredAt', 'id']);
        Schema::createIndex(Table::ACTIVITYEVENTS, ['operationId', 'occurredAt', 'id']);
        Schema::createIndex(Table::ASSETINDEXDATA, ['sessionId', 'volumeId']);
        Schema::createIndex(Table::ASSETINDEXDATA, ['sessionId', 'status', 'id']);
        Schema::createIndex(Table::ASSETINDEXDATA, ['volumeId']);
        Schema::createIndex(Table::ASSETS, ['filename', 'folderId']);
        Schema::createIndex(Table::ASSETS, ['folderId']);
        Schema::createIndex(Table::ASSETS, ['volumeId']);
        Schema::createIndex(Table::ASSETS, ['imageType']);
        Schema::createIndex(Table::BULKOPEVENTS, ['timestamp']);
        Schema::createIndex(Table::CHANGEDATTRIBUTES, ['elementId', 'siteId', 'dateUpdated']);
        Schema::createIndex(Table::CHANGEDFIELDS, ['elementId', 'siteId', 'dateUpdated']);
        Schema::createIndex(Table::CONTENTBLOCKS, ['primaryOwnerId']);
        Schema::createIndex(Table::CONTENTBLOCKS, ['fieldId']);
        Schema::createIndex(Table::AGENT_GUIDANCE, ['siteId', 'userId']);
        Schema::createIndex(Table::AGENT_GUIDANCE, ['userId']);
        Schema::createIndex(Table::AGENT_SKILLS, ['title'], unique: true);
        Schema::createIndex(Table::EXPORT_RUNS, ['planUid', 'planHandle', 'dateCreated']);
        Schema::createIndex(Table::IMPORT_RUNS, ['planUid', 'planHandle', 'dateCreated']);
        Schema::createIndex(Table::IMPORT_RUN_ITEMS, ['runId', 'stepUid', 'outcome', 'item']);
        Schema::createIndex(Table::RELEASES, ['status', 'publishedAt']);
        Schema::createIndex(Table::RELEASE_ITEMS, ['draftId'], unique: true);
        Schema::createIndex(Table::RELEASE_ITEMS, ['releaseId', 'canonicalId'], unique: true);
        Schema::createIndex(Table::RELEASE_ITEMS, ['canonicalId']);
        Schema::createIndex(Table::DEPRECATIONERRORS, ['key', 'fingerprint'], unique: true);
        Schema::createIndex(Table::DRAFTS, ['creatorId', 'provisional']);
        Schema::createIndex(Table::DRAFTS, ['saved']);
        Schema::createIndex(Table::ELEMENTACTIVITY, ['elementId', 'timestamp', 'userId']);
        Schema::createIndex(Table::ELEMENTS, ['dateDeleted']);
        Schema::createIndex(Table::ELEMENTS, ['fieldLayoutId']);
        Schema::createIndex(Table::ELEMENTS, ['type']);
        Schema::createIndex(Table::ELEMENTS, ['enabled']);
        Schema::createIndex(Table::ELEMENTS, ['canonicalId', 'dateCreated']);
        Schema::createIndex(Table::ELEMENTS, ['archived', 'dateCreated']);
        Schema::createIndex(Table::ELEMENTS, ['archived', 'dateDeleted', 'draftId', 'revisionId', 'canonicalId']);
        Schema::createIndex(Table::ELEMENTS, ['archived', 'dateDeleted', 'draftId', 'revisionId', 'canonicalId', 'enabled']);
        Schema::createIndex(Table::ELEMENTS_BULKOPS, ['timestamp']);
        Schema::createIndex(Table::ELEMENTS_OWNERS, ['ownerId']);
        Schema::createIndex(Table::ELEMENTS_OWNERS, ['sortOrder']);
        Schema::createIndex(Table::ELEMENTS_SITES, ['elementId', 'siteId'], unique: true);
        Schema::createIndex(Table::ELEMENTS_SITES, ['siteId']);
        Schema::createIndex(Table::ELEMENTS_SITES, ['title', 'siteId']);
        Schema::createIndex(Table::ELEMENTS_SITES, ['slug', 'siteId']);
        Schema::createIndex(Table::ELEMENTS_SITES, ['enabled']);
        Schema::createIndex(Table::SYSTEMMESSAGES, ['key', 'language'], unique: true);
        Schema::createIndex(Table::SYSTEMMESSAGES, ['language']);
        Schema::createIndex(Table::ENTRIES, ['postDate']);
        Schema::createIndex(Table::ENTRIES, ['expiryDate']);
        Schema::createIndex(Table::ENTRIES, ['status']);
        Schema::createIndex(Table::ENTRIES, ['status', 'postDate']);
        Schema::createIndex(Table::ENTRIES, ['status', 'expiryDate']);
        Schema::createIndex(Table::ENTRIES, ['sectionId', 'postDate']);
        Schema::createIndex(Table::ENTRIES, ['typeId']);
        Schema::createIndex(Table::ENTRIES_AUTHORS, ['authorId']);
        Schema::createIndex(Table::ENTRIES_AUTHORS, ['entryId', 'sortOrder']);
        Schema::createIndex(Table::ENTRIES, ['primaryOwnerId']);
        Schema::createIndex(Table::ENTRIES, ['fieldId']);
        Schema::createIndex(Table::ENTRYTYPES, ['fieldLayoutId']);
        Schema::createIndex(Table::ENTRYTYPES, ['dateDeleted']);
        Schema::createIndex(Table::WORKFLOWRUNS, ['activityRootEventId'], unique: true);
        Schema::createIndex(Table::WORKFLOWRUNS, ['draftId', 'dateCreated']);
        Schema::createIndex(Table::WORKFLOWRUNS, ['draftId', 'status']);
        Schema::createIndex(Table::FIELDLAYOUTS, ['dateDeleted']);
        Schema::createIndex(Table::FIELDLAYOUTS, ['type']);
        Schema::createIndex(Table::FIELDREFERENCES, ['fieldId', 'fieldInstanceUid', 'sourceId', 'sourceSiteId', 'targetId'], unique: true);
        Schema::createIndex(Table::FIELDREFERENCES, ['sourceId']);
        Schema::createIndex(Table::FIELDREFERENCES, ['targetId']);
        Schema::createIndex(Table::FIELDS, ['handle', 'context']);
        Schema::createIndex(Table::FIELDS, ['context']);
        Schema::createIndex(Table::FIELDS, ['dateDeleted']);
        Schema::createIndex(Table::GQLTOKENS, ['accessToken'], unique: true);
        Schema::createIndex(Table::GQLTOKENS, ['name'], unique: true);
        Schema::createIndex(Table::IMAGEHASHES, ['band', 'value']);
        Schema::createIndex(Table::IMAGETRANSFORMINDEX, ['assetId', 'transformString']);
        Schema::createIndex(Table::IMAGETRANSFORMS, ['name']);
        Schema::createIndex(Table::IMAGETRANSFORMS, ['handle']);
        Schema::createIndex(Table::PLUGINS, ['handle'], unique: true);
        Schema::createIndex(Table::RELATIONS, ['fieldId', 'sourceId', 'sourceSiteId', 'targetId'], unique: true);
        Schema::createIndex(Table::RELATIONS, ['sourceId']);
        Schema::createIndex(Table::RELATIONS, ['targetId']);
        Schema::createIndex(Table::RELATIONS, ['sourceSiteId']);
        Schema::createIndex(Table::REVISIONS, ['canonicalId', 'num'], unique: true);
        Schema::createIndex(Table::SEARCHINDEXQUEUE, ['elementId', 'siteId', 'reserved']);
        Schema::createIndex(Table::SEARCHINDEXQUEUE_FIELDS, ['jobId', 'fieldHandle'], unique: true);
        Schema::createIndex(Table::SECTIONS, ['handle']);
        Schema::createIndex(Table::SECTIONS, ['name']);
        Schema::createIndex(Table::SECTIONS, ['structureId']);
        Schema::createIndex(Table::SECTIONS, ['dateDeleted']);
        Schema::createIndex(Table::SECTIONS_SITES, ['sectionId', 'siteId'], unique: true);
        Schema::createIndex(Table::SECTIONS_SITES, ['siteId']);
        Schema::createIndex(Table::SHUNNEDMESSAGES, ['userId', 'message'], unique: true);
        Schema::createIndex(Table::SITES, ['dateDeleted']);
        Schema::createIndex(Table::SITES, ['handle']);
        Schema::createIndex(Table::SITES, ['sortOrder']);
        Schema::createIndex(Table::SITEGROUPS, ['name']);
        Schema::createIndex(Table::STRUCTUREELEMENTS, ['structureId', 'elementId'], unique: true);
        Schema::createIndex(Table::STRUCTUREELEMENTS, ['root']);
        Schema::createIndex(Table::STRUCTUREELEMENTS, ['lft']);
        Schema::createIndex(Table::STRUCTUREELEMENTS, ['rgt']);
        Schema::createIndex(Table::STRUCTUREELEMENTS, ['level']);
        Schema::createIndex(Table::STRUCTUREELEMENTS, ['elementId']);
        Schema::createIndex(Table::STRUCTURES, ['dateDeleted']);
        Schema::createIndex(Table::ROUTETOKENS, ['token'], unique: true);
        Schema::createIndex(Table::ROUTETOKENS, ['expiryDate']);
        Schema::createIndex(Table::USERGROUPS, ['handle']);
        Schema::createIndex(Table::USERGROUPS, ['name']);
        Schema::createIndex(Table::USERGROUPS_USERS, ['groupId', 'userId'], unique: true);
        Schema::createIndex(Table::USERGROUPS_USERS, ['userId']);
        Schema::createIndex(Table::USERPERMISSIONS, ['name'], unique: true);
        Schema::createIndex(Table::USERPERMISSIONS_USERGROUPS, ['permissionId', 'groupId'], unique: true);
        Schema::createIndex(Table::USERPERMISSIONS_USERGROUPS, ['groupId']);
        Schema::createIndex(Table::USERPERMISSIONS_USERS, ['permissionId', 'userId'], unique: true);
        Schema::createIndex(Table::USERPERMISSIONS_USERS, ['userId']);
        Schema::createIndex(Table::USERS, ['active']);
        Schema::createIndex(Table::USERS, ['locked']);
        Schema::createIndex(Table::USERS, ['pending']);
        Schema::createIndex(Table::USERS, ['suspended']);
        Schema::createIndex(Table::VOLUMEFOLDERS, ['name', 'parentId', 'volumeId'], unique: true);
        Schema::createIndex(Table::VOLUMEFOLDERS, ['parentId']);
        Schema::createIndex(Table::VOLUMEFOLDERS, ['volumeId']);
        Schema::createIndex(Table::VOLUMES, ['name']);
        Schema::createIndex(Table::VOLUMES, ['handle']);
        Schema::createIndex(Table::VOLUMES, ['fieldLayoutId']);
        Schema::createIndex(Table::VOLUMES, ['dateDeleted']);
        Schema::createIndex(Table::WIDGETS, ['userId']);
        Schema::createIndex(Table::WIDGETS, ['userId', 'inheritedKey'], unique: true);
        Schema::createIndex(Table::DASHBOARD_TABS, ['userId', 'key'], unique: true);

        Schema::create(Table::SEARCHINDEX, function (Blueprint $table): void {
            $table->integer('elementId');
            $table->string('attribute', 25);
            $table->integer('fieldId');
            $table->char('layoutElementUid', 36)->default('0');
            $table->integer('siteId');
            $table->text('keywords');

            $table->primary(['elementId', 'attribute', 'fieldId', 'layoutElementUid', 'siteId']);
        });

        if (DB::isMysql()) {
            Schema::createIndex(Table::ELEMENTS_SITES, ['uri', 'siteId']);
            Schema::createIndex(Table::USERS, ['email']);
            Schema::createIndex(Table::USERS, ['username']);

            Schema::table(Table::SEARCHINDEX, function (Blueprint $table): void {
                $table->fullText('keywords');
            });
        } elseif (DB::isPgsql()) {
            // Postgres is case-sensitive
            DB::statement('CREATE INDEX sites_uri_siteid_index ON '.DB::getTablePrefix().Table::ELEMENTS_SITES.' (lower(uri), "siteId")');
            DB::statement('CREATE INDEX users_email_index ON '.DB::getTablePrefix().Table::USERS.' (lower(email))');
            DB::statement('CREATE INDEX users_username_index ON '.DB::getTablePrefix().Table::USERS.' (lower(username))');

            Schema::table(Table::SEARCHINDEX, function (Blueprint $table): void {
                $table->rawColumn('keywords_vector', 'tsvector');
            });

            DB::statement('CREATE INDEX keywords_gin ON '.DB::getTablePrefix().Table::SEARCHINDEX.' USING GIN(keywords_vector) WITH (FASTUPDATE=YES)');
            DB::statement('CREATE INDEX keywords_index ON '.DB::getTablePrefix().Table::SEARCHINDEX.' USING btree(keywords)');

            // Add a trigram index on searchindex.keywords for LIKE-based (wildcard) searches, if pg_trgm is available
            $trigramSchema = TrigramExtension::ensure(DB::connection());
            if ($trigramSchema !== null) {
                $grammar = DB::getQueryGrammar();
                DB::statement(sprintf(
                    'CREATE INDEX %s ON %s USING GIN(%s %s)',
                    $grammar->wrap(Schema::indexName(Table::SEARCHINDEX, ['keywords', 'trgm'])),
                    $grammar->wrapTable(Table::SEARCHINDEX),
                    $grammar->wrap('keywords'),
                    $grammar->wrap($trigramSchema).'.'.$grammar->wrap('gin_trgm_ops'),
                ));
            }
        } else {
            // SQLite: basic indexes only, no full-text or tsvector
            Schema::createIndex(Table::USERS, ['email']);
            Schema::createIndex(Table::USERS, ['username']);
        }
    }

    public function addForeignKeys(): void
    {
        Schema::table(Table::ACTIVITYEVENTS, fn (Blueprint $table) => $table->foreign('rootEventId')->references('id')->on(Table::ACTIVITYEVENTS)->cascadeOnDelete());
        Schema::table(Table::ADDRESSES, fn (Blueprint $table) => $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::ADDRESSES, fn (Blueprint $table) => $table->foreign('primaryOwnerId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::ASSETINDEXDATA, fn (Blueprint $table) => $table->foreign('volumeId')->references('id')->on(Table::VOLUMES)->cascadeOnDelete());
        Schema::table(Table::ASSETINDEXDATA, fn (Blueprint $table) => $table->foreign('sessionId')->references('id')->on(Table::ASSETINDEXINGSESSIONS)->cascadeOnDelete());
        Schema::table(Table::ASSETS, fn (Blueprint $table) => $table->foreign('folderId')->references('id')->on(Table::VOLUMEFOLDERS)->cascadeOnDelete());
        Schema::table(Table::ASSETS, fn (Blueprint $table) => $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::ASSETS, fn (Blueprint $table) => $table->foreign('uploaderId')->references('id')->on(Table::USERS)->nullOnDelete());
        Schema::table(Table::ASSETS, fn (Blueprint $table) => $table->foreign('volumeId')->references('id')->on(Table::VOLUMES)->cascadeOnDelete());
        Schema::table(Table::ASSETS_SITES, fn (Blueprint $table) => $table->foreign('assetId')->references('id')->on(Table::ASSETS)->cascadeOnDelete());
        Schema::table(Table::IMAGEHASHES, fn (Blueprint $table) => $table->foreign('assetId')->references('id')->on(Table::ASSETS)->cascadeOnDelete());
        Schema::table(Table::ASSETS_SITES, fn (Blueprint $table) => $table->foreign('siteId')->references('id')->on(Table::SITES)->cascadeOnDelete()->cascadeOnUpdate());
        Schema::table(Table::AUTHENTICATOR, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->cascadeOnDelete());
        Schema::table(Table::CHANGEDATTRIBUTES, fn (Blueprint $table) => $table->foreign('elementId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete()->cascadeOnUpdate());
        Schema::table(Table::CHANGEDATTRIBUTES, fn (Blueprint $table) => $table->foreign('siteId')->references('id')->on(Table::SITES)->cascadeOnDelete()->cascadeOnUpdate());
        Schema::table(Table::CHANGEDATTRIBUTES, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->nullOnDelete()->cascadeOnUpdate());
        Schema::table(Table::CHANGEDFIELDS, fn (Blueprint $table) => $table->foreign('elementId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete()->cascadeOnUpdate());
        Schema::table(Table::CONTENTBLOCKS, fn (Blueprint $table) => $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::CONTENTBLOCKS, fn (Blueprint $table) => $table->foreign('fieldId')->references('id')->on(Table::FIELDS)->cascadeOnDelete());
        Schema::table(Table::CONTENTBLOCKS, fn (Blueprint $table) => $table->foreign('primaryOwnerId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::AGENT_GUIDANCE, fn (Blueprint $table) => $table->foreign('siteId')->references('id')->on(Table::SITES)->cascadeOnDelete());
        Schema::table(Table::AGENT_GUIDANCE, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->cascadeOnDelete());
        Schema::table(Table::EXPORT_RUNS, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->nullOnDelete());
        Schema::table(Table::IMPORT_RUNS, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->nullOnDelete());
        Schema::table(Table::IMPORT_RUN_ITEMS, function (Blueprint $table): void {
            $table->foreign('runId')->references('id')->on(Table::IMPORT_RUNS)->cascadeOnDelete();
        });
        Schema::table(Table::RELEASES, fn (Blueprint $table) => $table->foreign('createdById')->references('id')->on(Table::USERS)->nullOnDelete());
        Schema::table(Table::RELEASES, fn (Blueprint $table) => $table->foreign('scheduledById')->references('id')->on(Table::USERS)->nullOnDelete());
        Schema::table(Table::RELEASE_ITEMS, fn (Blueprint $table) => $table->foreign('releaseId')->references('id')->on(Table::RELEASES)->cascadeOnDelete());
        Schema::table(Table::RELEASE_ITEMS, fn (Blueprint $table) => $table->foreign('draftId')->references('id')->on(Table::DRAFTS)->cascadeOnDelete());
        Schema::table(Table::CHANGEDFIELDS, fn (Blueprint $table) => $table->foreign('siteId')->references('id')->on(Table::SITES)->cascadeOnDelete()->cascadeOnUpdate());
        Schema::table(Table::CHANGEDFIELDS, fn (Blueprint $table) => $table->foreign('fieldId')->references('id')->on(Table::FIELDS)->cascadeOnDelete()->cascadeOnUpdate());
        Schema::table(Table::CHANGEDFIELDS, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->nullOnDelete()->cascadeOnUpdate());
        Schema::table(Table::DRAFTS, fn (Blueprint $table) => $table->foreign('creatorId')->references('id')->on(Table::USERS)->nullOnDelete());
        Schema::table(Table::DRAFTS, fn (Blueprint $table) => $table->foreign('canonicalId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::ELEMENTACTIVITY, fn (Blueprint $table) => $table->foreign('elementId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::ELEMENTACTIVITY, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->cascadeOnDelete());
        Schema::table(Table::ELEMENTACTIVITY, fn (Blueprint $table) => $table->foreign('siteId')->references('id')->on(Table::SITES)->cascadeOnDelete());
        Schema::table(Table::ELEMENTS, fn (Blueprint $table) => $table->foreign('canonicalId')->references('id')->on(Table::ELEMENTS)->nullOnDelete());
        Schema::table(Table::ELEMENTS, fn (Blueprint $table) => $table->foreign('draftId')->references('id')->on(Table::DRAFTS)->cascadeOnDelete());
        Schema::table(Table::ELEMENTS, fn (Blueprint $table) => $table->foreign('revisionId')->references('id')->on(Table::REVISIONS)->cascadeOnDelete());
        Schema::table(Table::ELEMENTS, fn (Blueprint $table) => $table->foreign('fieldLayoutId')->references('id')->on(Table::FIELDLAYOUTS)->nullOnDelete());
        Schema::table(Table::ELEMENTS_MODELS, fn (Blueprint $table) => $table->foreign('elementId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::ELEMENTS_OWNERS, fn (Blueprint $table) => $table->foreign('elementId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::ELEMENTS_OWNERS, fn (Blueprint $table) => $table->foreign('ownerId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::ELEMENTS_SITES, fn (Blueprint $table) => $table->foreign('elementId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::ELEMENTS_SITES, fn (Blueprint $table) => $table->foreign('siteId')->references('id')->on(Table::SITES)->cascadeOnDelete()->cascadeOnUpdate());
        Schema::table(Table::ENTRIES, fn (Blueprint $table) => $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::ENTRIES, fn (Blueprint $table) => $table->foreign('sectionId')->references('id')->on(Table::SECTIONS)->cascadeOnDelete());
        Schema::table(Table::ENTRIES, fn (Blueprint $table) => $table->foreign('parentId')->references('id')->on(Table::ENTRIES)->nullOnDelete());
        Schema::table(Table::ENTRIES, fn (Blueprint $table) => $table->foreign('typeId')->references('id')->on(Table::ENTRYTYPES)->cascadeOnDelete());
        Schema::table(Table::ENTRIES_AUTHORS, fn (Blueprint $table) => $table->foreign('entryId')->references('id')->on(Table::ENTRIES)->cascadeOnDelete());
        Schema::table(Table::ENTRIES_AUTHORS, fn (Blueprint $table) => $table->foreign('authorId')->references('id')->on(Table::USERS)->cascadeOnDelete());
        Schema::table(Table::ENTRIES, fn (Blueprint $table) => $table->foreign('fieldId')->references('id')->on(Table::FIELDS)->cascadeOnDelete());
        Schema::table(Table::ENTRIES, fn (Blueprint $table) => $table->foreign('primaryOwnerId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::ENTRYTYPES, fn (Blueprint $table) => $table->foreign('fieldLayoutId')->references('id')->on(Table::FIELDLAYOUTS)->nullOnDelete());
        Schema::table(Table::SECTIONS, fn (Blueprint $table) => $table->foreign('workflowId')->references('id')->on(Table::WORKFLOWS)->nullOnDelete());
        Schema::table(Table::WORKFLOWRUNS, fn (Blueprint $table) => $table->foreign('activityRootEventId')->references('id')->on(Table::ACTIVITYEVENTS)->cascadeOnDelete());
        Schema::table(Table::WORKFLOWRUNS, fn (Blueprint $table) => $table->foreign('workflowId')->references('id')->on(Table::WORKFLOWS)->nullOnDelete());
        Schema::table(Table::WORKFLOWRUNS, fn (Blueprint $table) => $table->foreign('authorId')->references('id')->on(Table::USERS)->nullOnDelete());
        Schema::table(Table::FIELDREFERENCES, fn (Blueprint $table) => $table->foreign('fieldId')->references('id')->on(Table::FIELDS)->cascadeOnDelete());
        Schema::table(Table::FIELDREFERENCES, fn (Blueprint $table) => $table->foreign('sourceId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::FIELDREFERENCES, fn (Blueprint $table) => $table->foreign('sourceSiteId')->references('id')->on(Table::SITES)->cascadeOnDelete()->cascadeOnUpdate());
        Schema::table(Table::GQLTOKENS, fn (Blueprint $table) => $table->foreign('schemaId')->references('id')->on(Table::GQLSCHEMAS)->nullOnDelete());
        Schema::table(Table::RELATIONS, fn (Blueprint $table) => $table->foreign('fieldId')->references('id')->on(Table::FIELDS)->cascadeOnDelete());
        Schema::table(Table::RELATIONS, fn (Blueprint $table) => $table->foreign('sourceId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::RELATIONS, fn (Blueprint $table) => $table->foreign('sourceSiteId')->references('id')->on(Table::SITES)->cascadeOnDelete()->cascadeOnUpdate());
        Schema::table(Table::REVISIONS, fn (Blueprint $table) => $table->foreign('creatorId')->references('id')->on(Table::USERS)->nullOnDelete());
        Schema::table(Table::REVISIONS, fn (Blueprint $table) => $table->foreign('canonicalId')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::SEARCHINDEXQUEUE_FIELDS, fn (Blueprint $table) => $table->foreign('jobId')->references('id')->on(Table::SEARCHINDEXQUEUE)->cascadeOnDelete());
        Schema::table(Table::SECTIONS, fn (Blueprint $table) => $table->foreign('structureId')->references('id')->on(Table::STRUCTURES)->nullOnDelete());
        Schema::table(Table::SECTIONS_ENTRYTYPES, fn (Blueprint $table) => $table->foreign('sectionId')->references('id')->on(Table::SECTIONS)->cascadeOnDelete());
        Schema::table(Table::SECTIONS_ENTRYTYPES, fn (Blueprint $table) => $table->foreign('typeId')->references('id')->on(Table::ENTRYTYPES)->cascadeOnDelete());
        Schema::table(Table::SECTIONS_SITES, fn (Blueprint $table) => $table->foreign('siteId')->references('id')->on(Table::SITES)->cascadeOnDelete()->cascadeOnUpdate());
        Schema::table(Table::SECTIONS_SITES, fn (Blueprint $table) => $table->foreign('sectionId')->references('id')->on(Table::SECTIONS)->cascadeOnDelete());
        Schema::table(Table::SHUNNEDMESSAGES, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->cascadeOnDelete());
        Schema::table(Table::SITES, fn (Blueprint $table) => $table->foreign('groupId')->references('id')->on(Table::SITEGROUPS)->cascadeOnDelete());
        Schema::table(Table::SSO_IDENTITIES, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->cascadeOnDelete());
        Schema::table(Table::STRUCTUREELEMENTS, fn (Blueprint $table) => $table->foreign('structureId')->references('id')->on(Table::STRUCTURES)->cascadeOnDelete());
        Schema::table(Table::USERGROUPS_USERS, fn (Blueprint $table) => $table->foreign('groupId')->references('id')->on(Table::USERGROUPS)->cascadeOnDelete());
        Schema::table(Table::USERGROUPS_USERS, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->cascadeOnDelete());
        Schema::table(Table::USERPERMISSIONS_USERGROUPS, fn (Blueprint $table) => $table->foreign('groupId')->references('id')->on(Table::USERGROUPS)->cascadeOnDelete());
        Schema::table(Table::USERPERMISSIONS_USERGROUPS, fn (Blueprint $table) => $table->foreign('permissionId')->references('id')->on(Table::USERPERMISSIONS)->cascadeOnDelete());
        Schema::table(Table::USERPERMISSIONS_USERS, fn (Blueprint $table) => $table->foreign('permissionId')->references('id')->on(Table::USERPERMISSIONS)->cascadeOnDelete());
        Schema::table(Table::USERPERMISSIONS_USERS, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->cascadeOnDelete());
        Schema::table(Table::USERPREFERENCES, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->cascadeOnDelete());
        Schema::table(Table::USERS, fn (Blueprint $table) => $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete());
        Schema::table(Table::USERS, fn (Blueprint $table) => $table->foreign('photoId')->references('id')->on(Table::ASSETS)->nullOnDelete());
        Schema::table(Table::USERS, fn (Blueprint $table) => $table->foreign('affiliatedSiteId')->references('id')->on(Table::SITES)->nullOnDelete());
        Schema::table(Table::VOLUMEFOLDERS, fn (Blueprint $table) => $table->foreign('parentId')->references('id')->on(Table::VOLUMEFOLDERS)->cascadeOnDelete());
        Schema::table(Table::VOLUMEFOLDERS, fn (Blueprint $table) => $table->foreign('volumeId')->references('id')->on(Table::VOLUMES)->cascadeOnDelete());
        Schema::table(Table::VOLUMES, fn (Blueprint $table) => $table->foreign('fieldLayoutId')->references('id')->on(Table::FIELDLAYOUTS)->nullOnDelete());
        Schema::table(Table::WEBAUTHN, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->cascadeOnDelete());
        Schema::table(Table::DASHBOARD_TABS, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->cascadeOnDelete());
        Schema::table(Table::WIDGETS, fn (Blueprint $table) => $table->foreign('userId')->references('id')->on(Table::USERS)->cascadeOnDelete());
    }

    public function insertDefaultData(): void
    {
        $this->task('Populating the info table', function (?Logger $logger = null): void {
            Info::create([
                'id' => 1,
                'version' => Cms::VERSION,
                'migrationsHash' => $this->craftMigrator()->getMigrationsHash(),
                'newestMigration' => $this->craftMigrator()->getNewestMigration(),
                'configVersion' => Str::random(12),
            ]);
            $logger?->success('Info table populated.');
        });

        $projectConfig = app(ProjectConfig::class);

        if ($this->applyProjectConfigYaml) {
            // Make sure at least sites are processed
            ProjectConfigHelper::ensureAllSitesProcessed(true);

            $this->task('Install plugins', function (?Logger $logger = null): void {
                $this->_installPlugins($logger);
            });

            $this->task('Applying the project config', function (?Logger $logger = null) use ($projectConfig): void {
                // Save the existing system settings
                $projectConfig->applyExternalChanges();
                $logger?->success('Project config applied.');
            });
        } else {
            $this->task('Saving default data', function (?Logger $logger = null) use ($projectConfig): void {
                $configData = $this->_generateInitialConfig();
                $projectConfig->applyConfigChanges($configData);
                $logger?->success('Default data saved.');
            });
        }

        $projectConfig->flush();

        // Craft, you are installed now.
        Cms::setIsInstalled();

        Sites::refreshSites();

        if ($this->applyProjectConfigYaml) {
            // Update the primary site with the installer settings
            $site = Sites::getPrimarySite();
            $site->setBaseUrl($this->site->getBaseUrl(false));
            $site->hasUrls = $this->site->hasUrls;
            $site->setLanguage($this->site->getLanguage(false));
            $site->setName($this->site->getName(false));
            Sites::saveSite($site);

            if ($this->timezone !== null) {
                $projectConfig->set('system.timeZone', $this->timezone);
            }
        }

        app()->setLocale($this->site->getLanguage());

        $this->task('Saving the first user', function (?Logger $logger = null): void {
            $user = new User([
                'active' => true,
                'admin' => true,
                'username' => $this->username,
                'newPassword' => $this->password,
                'email' => $this->email,
            ]);
            Elements::saveElement($user);

            Users::saveUserPreferences($user, [
                'language' => $this->site->getLanguage(),
            ]);

            if (! app()->runningInConsole()) {
                craftAuth()->login($user);
            }

            $logger?->success('Saved.');
        });
    }

    private function _validateProjectConfig(?string &$error = null): bool
    {
        if (! $this->applyProjectConfigYaml) {
            return true;
        }

        if (! app(ProjectConfig::class)->getDoesExternalConfigExist()) {
            $this->applyProjectConfigYaml = false;

            return true;
        }

        $pluginsService = app(Plugins::class);
        $pluginConfigs = app(ProjectConfig::class)->get(ProjectConfig::PATH_PLUGINS, true) ?? [];

        // Make sure that all to-be-installed plugins actually exist
        foreach (array_keys($pluginConfigs) as $handle) {
            try {
                $pluginsService->getPluginInfo($handle);
            } catch (InvalidPluginException) {
                $error = "The “{$handle}” plugin is not Composer-installed, but project.yaml expects it to be.";

                return false;
            }
        }

        // Make sure Craft and the plugins have the same migrations and schema versions as project.yaml
        $issues = [];

        if (! app(ProjectConfig::class)->getIsConfigCompatible($issues)) {
            $issue = $issues[0];
            $error = "{$issue['cause']} is Composer-installed with {$issue['existing']}, but project.yaml expects {$issue['incoming']}.";

            return false;
        }

        return true;
    }

    private function _installPlugins(?Logger $logger = null): void
    {
        $pluginsService = app(Plugins::class);
        $pluginConfigs = app(ProjectConfig::class)->get(ProjectConfig::PATH_PLUGINS, true) ?? [];

        foreach ($pluginConfigs as $handle => $pluginConfig) {
            $logger?->subLabel("Installing $handle...");
            $pluginsService->installPlugin($handle);
            $logger?->success("Installed $handle.");
        }
    }

    /** @return array<string, int|array<string, mixed>> */
    private function _generateInitialConfig(): array
    {
        $siteGroupUid = Str::uuid()->toString();

        return [
            'dateModified' => now()->getTimestamp(),
            'siteGroups' => [
                $siteGroupUid => [
                    'name' => $this->site->getName(),
                ],
            ],
            'sites' => [
                Str::uuid()->toString() => [
                    'baseUrl' => $this->site->getBaseUrl(false),
                    'handle' => $this->site->handle,
                    'hasUrls' => $this->site->hasUrls,
                    'language' => $this->site->getLanguage(false),
                    'name' => $this->site->getName(false),
                    'primary' => true,
                    'siteGroup' => $siteGroupUid,
                    'sortOrder' => 1,
                ],
            ],
            'system' => [
                'edition' => Edition::Solo->handle(),
                'name' => $this->site->getName(),
                'migrationsHash' => $this->craftMigrator()->getMigrationsHash(),
                'timeZone' => $this->timezone ?? 'America/Los_Angeles',
            ],
            'users' => [
                'requireEmailVerification' => true,
                'allowPublicRegistration' => false,
                'defaultGroup' => null,
                'photoVolumeUid' => null,
                'photoSubpath' => null,
                'require2fa' => false,
            ],
        ];
    }

    public function down(): void
    {
        warning('Install migration cannot be reverted.');
    }

    private function craftMigrator(): Migrator
    {
        return app(Migrator::class)->track('craft');
    }
}
