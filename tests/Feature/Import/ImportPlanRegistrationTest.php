<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Import\Data\ImportPlan as ImportPlanData;
use CraftCms\Cms\Import\ImportPlans;
use CraftCms\Cms\SystemMessage\Import\SystemMessageImporter;
use Illuminate\Support\Facades\DB;

it('doesn’t create a registered import plan until the import plans are loaded', function () {
    $calls = 0;

    app(ImportPlans::class)->register('lazyImport', function () use (&$calls) {
        $calls++;

        return new ImportPlanData()->name('Lazy Import');
    });

    expect($calls)->toBe(0);

    app(ImportPlans::class)->getAllImportPlans();

    expect($calls)->toBe(1);
});

it('rejects registering the same import plan handle twice', function () {
    $imports = app(ImportPlans::class);

    $imports->register('twice', fn () => new ImportPlanData);

    expect(fn () => $imports->register('twice', fn () => new ImportPlanData))
        ->toThrow(InvalidArgumentException::class);
});

it('won’t save an import plan with a handle that a registered one uses', function () {
    $originalRoot = Aliases::get('@root');
    Aliases::set('@root', dirname(__DIR__, 3));

    $importPlans = app(ImportPlans::class);
    $step = fn () => new SystemMessageImporter(['source' => 'tests/Fixtures/Import/system-messages.json']);

    $importPlans->register('guides', fn () => new ImportPlanData()->name('Registered guides')->steps([$step()]));

    $stored = new ImportPlanData(['editable' => true])->name('Stored guides')->handle('guides')->steps([$step()]);

    try {
        expect($importPlans->saveImportPlan($stored))->toBeFalse()
            ->and($stored->errors()->get('handle'))->toBe(['A plan registered in code already uses this handle.'])
            ->and(DB::table(Table::IMPORT_PLANS)->where('handle', 'guides')->exists())->toBeFalse()
            ->and($importPlans->getAllImportPlans()->get('guides')->name)->toBe('Registered guides');
    } finally {
        Aliases::set('@root', $originalRoot);
    }
});

it('excludes a registered import plan whose handle doesn’t match its registered one', function () {
    $imports = app(ImportPlans::class);

    $imports->register('registered', fn () => new ImportPlanData()->name('Mismatched')->handle('other'));

    expect($imports->getAllImportPlans()->has('registered'))->toBeFalse()
        ->and($imports->getAllImportPlans()->has('other'))->toBeFalse();
});
