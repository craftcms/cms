<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Ui\Nodes\Button;
use CraftCms\Cms\Ui\Nodes\Form;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Utility\Utilities\AssetIndexes;
use CraftCms\Cms\Utility\Utilities\DbBackup;
use CraftCms\Cms\Utility\Utilities\Migrations;
use CraftCms\Cms\Utility\Utilities\SystemMessages;
use CraftCms\Cms\Utility\Utility;
use CraftCms\Cms\Utility\UtilityForm;
use CraftCms\Cms\Utility\UtilityTypes;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->utilities = app(Utilities::class);
});

it('contains system messages when craft is pro', function (): void {
    Edition::set(Edition::Solo);

    expect($this->utilities->getAllUtilityTypes())->not()->toContain(SystemMessages::class);

    Edition::set(Edition::Pro);

    expect($this->utilities->getAllUtilityTypes())->toContain(SystemMessages::class);
});

it('does not contain the asset indexes utility when there are no volumes', function (): void {
    expect($this->utilities->getAllUtilityTypes())->not()->toContain(AssetIndexes::class);
});

it('filters unavailable registered utilities', function (): void {
    app(UtilityTypes::class)->register(DummyUtility::class, UnselectableUtility::class);

    Cms::config()->backups->command = false;
    Cms::config()->cp->disabledUtilities[] = DummyUtility::id();

    expect($this->utilities->getAllUtilityTypes())
        ->not()->toContain(DbBackup::class)
        ->not()->toContain(DummyUtility::class)
        ->not()->toContain(UnselectableUtility::class);
});

it('can get authorized utility types', function (): void {
    expect($this->utilities->getAuthorizedUtilityTypes())->toBeEmpty();

    actingAs(User::find()->one());

    expect($this->utilities->getAuthorizedUtilityTypes())->not()->toBeEmpty();
});

it('lists pending content migrations under the names they are recorded with', function (): void {
    $name = '2026_01_01_000000_utility_content_migration';
    $databasePath = app()->databasePath();
    $temporaryPath = storage_path('runtime/utility-migrations-'.uniqid());
    app()->useDatabasePath($temporaryPath);
    File::ensureDirectoryExists(database_path('migrations'));
    File::put(database_path("migrations/$name.php"), '<?php return new class extends Illuminate\Database\Migrations\Migration {};');

    $statuses = fn () => collect(app(UiResolver::class)->resolve(Migrations::ui(), new UiContext)->jsonSerialize()['nodes'])
        ->firstWhere('uid', 'migrations')['props']['rows'];

    try {
        expect($statuses())->toContain(['name' => $name, 'status' => 'New', 'batch' => null]);

        app(Migrator::class)->track('content')->run();

        expect(DB::table(Table::MIGRATIONS)->whereNull('track')->pluck('migration'))->toContain($name)
            ->and(collect($statuses())->firstWhere('name', $name)['status'])->toBe('Applied');
    } finally {
        app()->useDatabasePath($databasePath);
        File::deleteDirectory($temporaryPath);
    }
});

it('refuses to render a UI with both a form and a Form node as nested HTML forms', function (): void {
    FormInFormUtility::contentHtml();
})->throws(LogicException::class);

class DummyUtility extends Utility
{
    #[Override]
    public static function displayName(): string
    {
        return 'Dummy';
    }

    #[Override]
    public static function id(): string
    {
        return 'dummy';
    }

    #[Override]
    public static function contentHtml(): string
    {
        return '';
    }
}

class UnselectableUtility extends DummyUtility
{
    #[Override]
    public static function id(): string
    {
        return 'unselectable';
    }

    #[Override]
    public static function isSelectable(): bool
    {
        return false;
    }
}

class FormInFormUtility extends Utility
{
    #[Override]
    public static function displayName(): string
    {
        return 'Form in form';
    }

    #[Override]
    public static function id(): string
    {
        return 'form-in-form';
    }

    #[Override]
    public static function ui(): Ui
    {
        return Ui::make([
            Group::make('section', [
                Form::make('inner', [Button::make('inner-submit', 'Go')->submit()])->action('/admin/inner'),
            ]),
        ]);
    }

    #[Override]
    public static function form(): UtilityForm
    {
        return UtilityForm::make('/admin/outer');
    }
}
