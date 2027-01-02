<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Conditions\AssetCondition;
use CraftCms\Cms\Asset\Conditions\DateModifiedConditionRule;
use CraftCms\Cms\Asset\Conditions\FilenameConditionRule;
use CraftCms\Cms\Asset\Conditions\FileSizeConditionRule;
use CraftCms\Cms\Asset\Conditions\FileTypeConditionRule;
use CraftCms\Cms\Asset\Conditions\HasAltConditionRule;
use CraftCms\Cms\Asset\Conditions\HeightConditionRule;
use CraftCms\Cms\Asset\Conditions\ImageTypeConditionRule;
use CraftCms\Cms\Asset\Conditions\SavableConditionRule;
use CraftCms\Cms\Asset\Conditions\UploaderConditionRule;
use CraftCms\Cms\Asset\Conditions\ViewableConditionRule;
use CraftCms\Cms\Asset\Conditions\VolumeConditionRule;
use CraftCms\Cms\Asset\Conditions\WidthConditionRule;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(User::findOne());
});

describe('SavableConditionRule', function (): void {
    it('matchElement returns true when value matches the acting user’s save permission', function (): void {
        $asset = AssetModel::factory()->createElement();

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(SavableConditionRule::class);
        $rule->value = true;

        expect($rule->matchElement($asset))->toBeTrue();
    });

    it('matchElement returns false when value does not match the acting user’s save permission', function (): void {
        $asset = AssetModel::factory()->createElement();

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(SavableConditionRule::class);
        $rule->value = false;

        expect($rule->matchElement($asset))->toBeFalse();
    });

    it('modifyQuery returns savable assets for the acting user', function (): void {
        AssetModel::factory()->createElement();

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(SavableConditionRule::class);
        $rule->value = true;

        $query = Asset::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->count())->toBeGreaterThanOrEqual(1);
    });
});

describe('FileTypeConditionRule', function (): void {
    it('matchElement returns true when the kind is in the selected values', function (): void {
        $asset = AssetModel::factory()->createElement(['kind' => 'image', 'filename' => 'photo.jpg']);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(FileTypeConditionRule::class);
        $rule->operator = 'in';
        $rule->values = ['image'];

        expect($rule->matchElement($asset))->toBeTrue();
    });

    it('matchElement returns false when the kind is not in the selected values', function (): void {
        $asset = AssetModel::factory()->createElement(['kind' => 'video', 'filename' => 'clip.mov']);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(FileTypeConditionRule::class);
        $rule->operator = 'in';
        $rule->values = ['image'];

        expect($rule->matchElement($asset))->toBeFalse();
    });

    it('modifyQuery filters assets by file type', function (): void {
        AssetModel::factory()->create(['kind' => 'image', 'filename' => 'photo.jpg']);
        AssetModel::factory()->create(['kind' => 'video', 'filename' => 'clip.mov']);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(FileTypeConditionRule::class);
        $rule->operator = 'in';
        $rule->values = ['image'];

        $query = Asset::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->count())->toBe(1)
            ->and($query->one()->kind)->toBe('image');
    });
});

describe('ImageTypeConditionRule', function (): void {
    beforeEach(function (): void {
        $this->logo = AssetModel::factory()->createElement(['kind' => 'image', 'filename' => 'logo.png']);
        $this->photo = AssetModel::factory()->createElement(['kind' => 'image', 'filename' => 'photo.jpg']);
        AssetModel::whereKey($this->logo->id)->update(['analysis' => json_encode(['type' => 'logo'])]);
        AssetModel::whereKey($this->photo->id)->update(['analysis' => json_encode(['type' => 'photo'])]);

        $condition = new AssetCondition(Asset::class);
        $this->rule = $condition->createConditionRule(ImageTypeConditionRule::class);
        $this->rule->operator = 'in';
        $this->rule->values = ['logo'];
    });

    it('matchElement returns whether the image type is in the selected values', function (): void {
        expect($this->rule->matchElement(Asset::find()->id($this->logo->id)->one()))->toBeTrue()
            ->and($this->rule->matchElement(Asset::find()->id($this->photo->id)->one()))->toBeFalse();
    });

    it('modifyQuery filters assets by image type', function (): void {
        $query = Asset::find();
        $query->where(fn (Builder $builder) => $this->rule->modifyQuery($builder, $query));

        expect($query->ids())->toBe([$this->logo->id]);
    });
});

describe('UploaderConditionRule', function (): void {
    it('matchElement returns true when the uploader is in the selected values', function (): void {
        $uploader = UserModel::factory()->create();
        $asset = AssetModel::factory()->createElement(['uploaderId' => $uploader->id]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(UploaderConditionRule::class);
        $rule->setElementIds([$uploader->id]);

        expect($rule->matchElement($asset))->toBeTrue();
    });

    it('matchElement returns false when the uploader is not in the selected values', function (): void {
        $uploader = UserModel::factory()->create();
        $otherUploader = UserModel::factory()->create();
        $asset = AssetModel::factory()->createElement(['uploaderId' => $uploader->id]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(UploaderConditionRule::class);
        $rule->setElementIds([$otherUploader->id]);

        expect($rule->matchElement($asset))->toBeFalse();
    });

    it('modifyQuery filters assets by uploader', function (): void {
        $uploader1 = UserModel::factory()->create();
        $uploader2 = UserModel::factory()->create();
        AssetModel::factory()->create(['uploaderId' => $uploader1->id]);
        AssetModel::factory()->create(['uploaderId' => $uploader2->id]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(UploaderConditionRule::class);
        $rule->setElementIds([$uploader1->id]);

        $query = Asset::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->count())->toBe(1)
            ->and($query->one()->uploaderId)->toBe($uploader1->id);
    });

    it('only matches the first uploader when its template outputs several IDs', function (): void {
        $uploader1 = UserModel::factory()->create();
        $uploader2 = UserModel::factory()->create();
        $asset1 = AssetModel::factory()->createElement(['uploaderId' => $uploader1->id]);
        $asset2 = AssetModel::factory()->createElement(['uploaderId' => $uploader2->id]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(UploaderConditionRule::class);
        $rule->setElementIds("{$uploader1->id},{$uploader2->id}");

        $query = Asset::find()->id([$asset1->id, $asset2->id]);
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->ids())->toBe([$asset1->id])
            ->and($rule->matchElement($asset1))->toBeTrue()
            ->and($rule->matchElement($asset2))->toBeFalse();
    });
});

describe('FileSizeConditionRule', function (): void {
    it('matchElement returns true when the asset has a size', function (): void {
        $asset = AssetModel::factory()->createElement(['size' => 1024]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(FileSizeConditionRule::class);
        $rule->unit = FileSizeConditionRule::UNIT_B;
        $rule->operator = '=';
        $rule->value = '1024';

        expect($rule->matchElement($asset))->toBeTrue();
    });

    it('matchElement returns false when the asset has no size', function (): void {
        $asset = AssetModel::factory()->createElement(['size' => 0]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(FileSizeConditionRule::class);
        $rule->unit = FileSizeConditionRule::UNIT_B;
        $rule->operator = '=';
        $rule->value = '1024';

        expect($rule->matchElement($asset))->toBeFalse();
    });

    it('matchElement returns false when the asset’s size does not match', function (): void {
        $asset = AssetModel::factory()->createElement(['size' => 2048]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(FileSizeConditionRule::class);
        $rule->unit = FileSizeConditionRule::UNIT_B;
        $rule->operator = '=';
        $rule->value = '1024';

        expect($rule->matchElement($asset))->toBeFalse();
    });

    it('modifyQuery filters assets by file size', function (): void {
        AssetModel::factory()->create(['size' => 1024]);
        AssetModel::factory()->create(['size' => 2048]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(FileSizeConditionRule::class);
        $rule->unit = FileSizeConditionRule::UNIT_B;
        $rule->operator = '=';
        $rule->value = '1024';

        $query = Asset::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->count())->toBe(1)
            ->and($query->one()->size)->toBe(1024);
    });

    it('modifyQuery and matchElement agree', function (string $unit, string $operator, string|array $value, string $maxValue, array $expected): void {
        $asset = AssetModel::factory()->createElement();

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(FileSizeConditionRule::class);
        $rule->unit = $unit;
        $rule->operator = $operator;
        $rule->value = $value;
        $rule->maxValue = $maxValue;

        $queried = [];
        $matched = [];

        foreach (array_keys($expected) as $size) {
            DB::table(Table::ASSETS)->where('id', $asset->id)->update(['size' => $size === 'null' ? null : $size]);

            $query = Asset::find()->id($asset->id);
            $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));
            $queried[$size] = $query->exists();
            $matched[$size] = $rule->matchElement(Asset::find()->id($asset->id)->one());
        }

        expect($queried)->toBe($expected)
            ->and($matched)->toBe($expected);
    })->with([
        '= 2 MB' => ['MB', '=', '2', '', [1_499_999 => false, 1_500_000 => true, 2_499_999 => true, 2_500_000 => false, 'null' => false]],
        '!= 2 MB' => ['MB', '!=', '2', '', [1_499_999 => true, 1_500_000 => false, 2_499_999 => false, 2_500_000 => true, 'null' => false]],
        '< 2 MB' => ['MB', '<', '2', '', [1_499_999 => true, 1_500_000 => false, 2_499_999 => false, 2_500_000 => false, 'null' => false]],
        '<= 2 MB' => ['MB', '<=', '2', '', [1_499_999 => true, 1_500_000 => true, 2_499_999 => true, 2_500_000 => false, 'null' => false]],
        '> 2 MB' => ['MB', '>', '2', '', [1_499_999 => false, 1_500_000 => false, 2_499_999 => false, 2_500_000 => true, 'null' => false]],
        '>= 2 MB' => ['MB', '>=', '2', '', [1_499_999 => false, 1_500_000 => true, 2_499_999 => true, 2_500_000 => true, 'null' => false]],
        '< 1 KB' => ['KB', '<', '1', '', [0 => true, 499 => true, 500 => false, 'null' => false]],
        'between 2 and 3 MB' => ['MB', 'between', '2', '3', [1_499_999 => false, 1_500_000 => true, 3_499_999 => true, 3_500_000 => false, 'null' => false]],
        'between 2 MB and no max' => ['MB', 'between', '2', '', [1_499_999 => false, 1_500_000 => true, 9_000_000 => true, 'null' => false]],
        'between no min and 3 MB' => ['MB', 'between', '', '3', [1 => true, 3_499_999 => true, 3_500_000 => false, 'null' => false]],
        'in 1 KB or 3 KB' => ['KB', 'in', ['1', '3'], '', [499 => false, 500 => true, 1_499 => true, 1_500 => false, 2_499 => false, 2_500 => true, 3_499 => true, 3_500 => false, 'null' => false]],
        'not in 1 KB or 3 KB' => ['KB', 'ni', ['1', '3'], '', [499 => true, 500 => false, 1_499 => false, 1_500 => true, 2_499 => true, 2_500 => false, 3_499 => false, 3_500 => true, 'null' => false]],
        'empty KB' => ['KB', 'empty', '', '', [0 => false, 1_000 => false, 'null' => true]],
        'not empty KB' => ['KB', 'notempty', '', '', [0 => true, 1_000 => true, 'null' => false]],
        '= 1024 B' => ['B', '=', '1024', '', [1_023 => false, 1_024 => true, 1_025 => false, 'null' => false]],
        '<= 1024 B' => ['B', '<=', '1024', '', [1_024 => true, 1_025 => false, 'null' => false]],
        'between no min and 1024 B' => ['B', 'between', '', '1024', [1_024 => true, 1_025 => false, 'null' => false]],
        'in 1024 B or 2048 B' => ['B', 'in', ['1024', '2048'], '', [1_023 => false, 1_024 => true, 2_048 => true, 'null' => false]],
        'in 1024 B or a nonnumeric value' => ['B', 'in', ['1024 bytes', '2048'], '', [1_024 => false, 2_048 => true, 'null' => false]],
        'not in 1024 B or a nonnumeric value' => ['B', 'ni', ['1024 bytes', '2048'], '', [1_024 => true, 2_048 => false, 'null' => false]],
        'in only nonnumeric values' => ['KB', 'in', ['1 KB'], '', [500 => false, 1_000 => false, 'null' => false]],
        'not in only nonnumeric values' => ['KB', 'ni', ['1 KB'], '', [500 => true, 1_000 => true, 'null' => false]],
        'in 1.5 B or 2048 B' => ['B', 'in', ['1.5', '2048'], '', [1 => false, 2 => false, 2_048 => true, 'null' => false]],
        '= 1.5 KB' => ['KB', '=', '1.5', '', [999 => false, 1_000 => true, 1_999 => true, 2_000 => false, 'null' => false]],
        '= 2.007 KB' => ['KB', '=', '2.007', '', [1_506 => false, 1_507 => true, 2_506 => true, 2_507 => false, 'null' => false]],
        '> the largest integer B' => ['B', '>', (string) PHP_INT_MAX, '', [1 => false, PHP_INT_MAX => false, 'null' => false]],
        '<= more GB than an integer holds' => ['GB', '<=', '99999999999999', '', [1 => true, PHP_INT_MAX => true, 'null' => false]],
        '>= more GB than an integer holds' => ['GB', '>=', '99999999999999', '', [1 => false, PHP_INT_MAX => false, 'null' => false]],
        '>= 1e19 B' => ['B', '>=', '1e19', '', [1 => false, PHP_INT_MAX => false, 'null' => false]],
        'empty B' => ['B', 'empty', '', '', [0 => false, 1_024 => false, 'null' => true]],
        'not empty B' => ['B', 'notempty', '', '', [0 => true, 1_024 => true, 'null' => false]],
    ]);
});

describe('DateModifiedConditionRule', function (): void {
    it('matchElement returns true with not-empty when the asset has a dateModified', function (): void {
        $asset = AssetModel::factory()->createElement(['dateModified' => new DateTime('2025-06-15')]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(DateModifiedConditionRule::class);
        $rule->rangeType = 'notempty';

        expect($rule->matchElement($asset))->toBeTrue();
    });

    it('matchElement returns false with empty when the asset has a dateModified', function (): void {
        $asset = AssetModel::factory()->createElement(['dateModified' => new DateTime('2025-06-15')]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(DateModifiedConditionRule::class);
        $rule->rangeType = 'empty';

        expect($rule->matchElement($asset))->toBeFalse();
    });

    it('modifyQuery with not-empty only returns assets with a dateModified', function (): void {
        AssetModel::factory()->createElement(['dateModified' => new DateTime('2025-06-15')]);
        AssetModel::factory()->createElement();

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(DateModifiedConditionRule::class);
        $rule->rangeType = 'notempty';

        $query = Asset::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->count())->toBe(1);
    });
});

describe('FilenameConditionRule', function (): void {
    it('matchElement returns true when the filename matches', function (): void {
        $asset = AssetModel::factory()->createElement(['filename' => 'photo.jpg']);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(FilenameConditionRule::class);
        $rule->operator = '=';
        $rule->value = 'photo.jpg';

        expect($rule->matchElement($asset))->toBeTrue();
    });

    it('matchElement returns false when the filename does not match', function (): void {
        $asset = AssetModel::factory()->createElement(['filename' => 'other.jpg']);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(FilenameConditionRule::class);
        $rule->operator = '=';
        $rule->value = 'photo.jpg';

        expect($rule->matchElement($asset))->toBeFalse();
    });

    it('modifyQuery filters assets by filename', function (): void {
        AssetModel::factory()->create(['filename' => 'photo.jpg']);
        AssetModel::factory()->create(['filename' => 'other.jpg']);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(FilenameConditionRule::class);
        $rule->operator = '=';
        $rule->value = 'photo.jpg';

        $query = Asset::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->count())->toBe(1)
            ->and($query->one()->filename)->toBe('photo.jpg');
    });
});

describe('HeightConditionRule', function (): void {
    it('matchElement returns true when the height matches', function (): void {
        $asset = AssetModel::factory()->createElement(['height' => 800, 'width' => 600]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(HeightConditionRule::class);
        $rule->operator = '=';
        $rule->value = '800';

        expect($rule->matchElement($asset))->toBeTrue();
    });

    it('matchElement returns false when the height does not match', function (): void {
        $asset = AssetModel::factory()->createElement(['height' => 400, 'width' => 600]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(HeightConditionRule::class);
        $rule->operator = '=';
        $rule->value = '800';

        expect($rule->matchElement($asset))->toBeFalse();
    });

    it('modifyQuery filters assets by height', function (): void {
        AssetModel::factory()->create(['height' => 800, 'width' => 600]);
        AssetModel::factory()->create(['height' => 400, 'width' => 600]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(HeightConditionRule::class);
        $rule->operator = '=';
        $rule->value = '800';

        $query = Asset::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->count())->toBe(1)
            ->and($query->one()->height)->toBe(800);
    });
});

describe('VolumeConditionRule', function (): void {
    it('matchElement returns true when the asset’s volume is in the selected values', function (): void {
        $volume1 = Volume::factory()->create(['disk' => 'test-disk']);
        $folder1 = VolumeFolderModel::factory()->create(['volumeId' => $volume1->id]);
        $asset = AssetModel::factory()->createElement(['volumeId' => $volume1->id, 'folderId' => $folder1->id]);

        app()->forgetInstance(Volumes::class);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(VolumeConditionRule::class);
        $rule->operator = 'in';
        $rule->values = [$volume1->uid];

        expect($rule->matchElement($asset))->toBeTrue();
    });

    it('matchElement returns false when the asset’s volume is not in the selected values', function (): void {
        $volume1 = Volume::factory()->create(['disk' => 'test-disk']);
        $volume2 = Volume::factory()->create(['disk' => 'test-disk']);
        $folder2 = VolumeFolderModel::factory()->create(['volumeId' => $volume2->id]);
        $asset = AssetModel::factory()->createElement(['volumeId' => $volume2->id, 'folderId' => $folder2->id]);

        app()->forgetInstance(Volumes::class);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(VolumeConditionRule::class);
        $rule->operator = 'in';
        $rule->values = [$volume1->uid];

        expect($rule->matchElement($asset))->toBeFalse();
    });

    it('modifyQuery filters assets by volume', function (): void {
        $volume1 = Volume::factory()->create(['disk' => 'test-disk']);
        $volume2 = Volume::factory()->create(['disk' => 'test-disk']);
        $folder1 = VolumeFolderModel::factory()->create(['volumeId' => $volume1->id]);
        $folder2 = VolumeFolderModel::factory()->create(['volumeId' => $volume2->id]);
        AssetModel::factory()->create(['volumeId' => $volume1->id, 'folderId' => $folder1->id]);
        AssetModel::factory()->create(['volumeId' => $volume2->id, 'folderId' => $folder2->id]);

        app()->forgetInstance(Volumes::class);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(VolumeConditionRule::class);
        $rule->operator = 'in';
        $rule->values = [$volume1->uid];

        $query = Asset::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->count())->toBe(1)
            ->and($query->one()->volumeId)->toBe($volume1->id);
    });

    it('modifyQuery excludes assets in the selected volumes', function (): void {
        $volume1 = Volume::factory()->create(['disk' => 'test-disk']);
        $volume2 = Volume::factory()->create(['disk' => 'test-disk']);
        $folder1 = VolumeFolderModel::factory()->create(['volumeId' => $volume1->id]);
        $folder2 = VolumeFolderModel::factory()->create(['volumeId' => $volume2->id]);
        AssetModel::factory()->create(['volumeId' => $volume1->id, 'folderId' => $folder1->id]);
        AssetModel::factory()->create(['volumeId' => $volume2->id, 'folderId' => $folder2->id]);

        app()->forgetInstance(Volumes::class);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(VolumeConditionRule::class);
        $rule->operator = 'ni';
        $rule->values = [$volume1->uid];

        $query = Asset::find()->volumeId([$volume1->id, $volume2->id]);
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->count())->toBe(1)
            ->and($query->one()->volumeId)->toBe($volume2->id);

        $rule->values = app(Volumes::class)->getAllVolumes()->pluck('uid')->all();

        $query = Asset::find()->volumeId([$volume1->id, $volume2->id]);
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->count())->toBe(0);
    });
});

describe('WidthConditionRule', function (): void {
    it('matchElement returns true when the width matches', function (): void {
        $asset = AssetModel::factory()->createElement(['width' => 600, 'height' => 800]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(WidthConditionRule::class);
        $rule->operator = '=';
        $rule->value = '600';

        expect($rule->matchElement($asset))->toBeTrue();
    });

    it('matchElement returns false when the width does not match', function (): void {
        $asset = AssetModel::factory()->createElement(['width' => 300, 'height' => 800]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(WidthConditionRule::class);
        $rule->operator = '=';
        $rule->value = '600';

        expect($rule->matchElement($asset))->toBeFalse();
    });

    it('modifyQuery filters assets by width', function (): void {
        AssetModel::factory()->create(['width' => 600, 'height' => 800]);
        AssetModel::factory()->create(['width' => 300, 'height' => 800]);

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(WidthConditionRule::class);
        $rule->operator = '=';
        $rule->value = '600';

        $query = Asset::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->count())->toBe(1)
            ->and($query->one()->width)->toBe(600);
    });
});

describe('HasAltConditionRule', function (): void {
    it('matchElement returns true when the asset has alternative text', function (): void {
        $model = AssetModel::factory()->create();
        $model->sites()->attach(Site::all(), ['alt' => 'Some description']);
        $asset = Asset::find()->id($model->id)->one();

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(HasAltConditionRule::class);
        $rule->value = true;

        expect($rule->matchElement($asset))->toBeTrue();
    });

    it('matchElement returns false when the asset has no alternative text', function (): void {
        $asset = AssetModel::factory()->createElement();

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(HasAltConditionRule::class);
        $rule->value = true;

        expect($rule->matchElement($asset))->toBeFalse();
    });

    it('modifyQuery filters assets by whether they have alternative text', function (): void {
        $model = AssetModel::factory()->create();
        $model->sites()->attach(Site::all(), ['alt' => 'Some description']);
        AssetModel::factory()->create();

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(HasAltConditionRule::class);
        $rule->value = true;

        $query = Asset::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->count())->toBe(1);
    });
});

describe('ViewableConditionRule', function (): void {
    it('matchElement returns true when value matches the acting user’s view permission', function (): void {
        $asset = AssetModel::factory()->createElement();

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(ViewableConditionRule::class);
        $rule->value = true;

        expect($rule->matchElement($asset))->toBeTrue();
    });

    it('matchElement returns false when value does not match the acting user’s view permission', function (): void {
        $asset = AssetModel::factory()->createElement();

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(ViewableConditionRule::class);
        $rule->value = false;

        expect($rule->matchElement($asset))->toBeFalse();
    });

    it('modifyQuery returns viewable assets for the acting user', function (): void {
        AssetModel::factory()->createElement();

        $condition = new AssetCondition(Asset::class);
        $rule = $condition->createConditionRule(ViewableConditionRule::class);
        $rule->value = true;

        $query = Asset::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->count())->toBeGreaterThanOrEqual(1);
    });
});
