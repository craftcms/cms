<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Support\Facades\Drafts;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Http\Request;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(User::findOne());
    Cms::config()->routing->cpTrigger = 'admin';
    app()->instance('request', Request::create('/admin/content'));
});

it('broadcasts a provisional draft’s save as its canonical element’s', function (): void {
    $entry = Entry::factory()->createElement();
    $draft = Drafts::createDraft($entry, auth()->id(), provisional: true);
    session()->getBroadcasts();

    Elements::saveElement($draft);

    expect(session()->getBroadcasts())->toBe([['event' => 'saveElement', 'id' => $entry->id]]);
});

it('broadcasts a derivative’s save as its own, as nested elements in an owner’s draft are drawn with their own IDs', function (): void {
    $entry = Entry::factory()->createElement();
    $derivative = Elements::duplicateElement($entry, ['canonicalId' => $entry->id]);
    session()->getBroadcasts();

    Elements::saveElement($derivative);

    expect($derivative->getIsDraft())->toBeFalse()
        ->and($derivative->getCanonicalId())->toBe($entry->id)
        ->and(session()->getBroadcasts())->toBe([['event' => 'saveElement', 'id' => $derivative->id]]);
});
