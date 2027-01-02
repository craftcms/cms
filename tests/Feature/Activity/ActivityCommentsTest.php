<?php

declare(strict_types=1);

use CraftCms\Cms\Activity\ActivityComments;
use CraftCms\Cms\Activity\EventTypes\CommentCreated;
use CraftCms\Cms\Activity\EventTypes\CommentDeleted;
use CraftCms\Cms\Activity\EventTypes\CommentEdited;
use CraftCms\Cms\Activity\Models\ActivityEvent;
use CraftCms\Cms\Cp\Notifications\CpNotification;
use CraftCms\Cms\Cp\Notifications\NotificationCenter;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Http\Controllers\Elements\ActivityCommentsController;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Notifications\ActivityMentionNotification;
use CraftCms\Cms\User\Notifications\SendQueuedUserNotifications;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Edition::set(Edition::Pro);
    Site::factory()->create();
    Sites::refreshSites();
    Notification::fake();

    $this->comments = app(ActivityComments::class);
    $this->author = User::findOne();
    $this->entry = Entry::factory()->createElement(['title' => 'Release notes']);
    $this->site = Sites::getSiteById($this->entry->siteId);
    $this->mentionPermissions = [
        'accessCp',
        "editSite:{$this->site->uid}",
        "viewEntries:{$this->entry->getSection()->uid}",
        "viewPeerEntries:{$this->entry->getSection()->uid}",
    ];
    $this->mentioned = UserModel::factory()
        ->withPermissions($this->mentionPermissions)
        ->createElement(['admin' => false, 'username' => 'grace']);

    $this->actingAs($this->author);
    DB::table(Table::ACTIVITYEVENTS)->delete();
});

it('records immutable comment lifecycle versions', function (): void {
    $created = $this->comments->create($this->entry, $this->author, null, 'First version');
    $edited = $this->comments->edit($created, $this->author, 'Second version', $this->entry);
    $deleted = $this->comments->delete($created, $this->author);

    expect($created->eventType)->toBe(CommentCreated::class)
        ->and($created->rootEventId)->toBeNull()
        ->and($created->siteId)->toBeNull()
        ->and($edited->eventType)->toBe(CommentEdited::class)
        ->and($edited->rootEventId)->toBe($created->id)
        ->and($deleted->eventType)->toBe(CommentDeleted::class)
        ->and($deleted->rootEventId)->toBe($created->id)
        ->and($deleted->data['markdown'])->toBe('Second version');

    expect(fn () => $this->comments->edit($created, $this->author, 'Resurrected', $this->entry))
        ->toThrow(ValidationException::class);
});

it('stores and renders eligible mentions and ignores invalid mentions', function (): void {
    $comment = $this->comments->create(
        $this->entry,
        $this->author,
        $this->site,
        "Hello [@grace](craft-user:{$this->mentioned->id}) and @plain.",
    );
    $document = new DOMDocument;
    $document->loadHTML(
        $this->comments->render($comment, $this->author)->toHtml(),
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
    );

    expect($comment->data['mentions'])->toBe([[
        'id' => $this->mentioned->id,
        'username' => 'grace',
    ]])
        ->and($document->textContent)->toBe('Hello @grace and @plain.');

    UserModel::query()->whereKey($this->mentioned->id)->update(['username' => 'hopper']);
    $document->loadHTML(
        $this->comments->render($comment, $this->author)->toHtml(),
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
    );

    expect($document->textContent)->toBe('Hello @hopper and @plain.');

    $ineligible = UserModel::factory()
        ->withPermissions(['accessCp'])
        ->createElement(['admin' => false, 'username' => 'ineligible']);

    $ignored = $this->comments->create(
        $this->entry,
        $this->author,
        $this->site,
        "Hello [@ineligible](craft-user:{$ineligible->id}) and [@invalid](craft-user:not-a-number).",
    );
    $document->loadHTML(
        $this->comments->render($ignored, $this->author)->toHtml(),
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
    );

    expect($ignored->data['mentions'])->toBe([])
        ->and($document->textContent)->toBe('Hello @ineligible and @invalid.')
        ->and(fn () => $this->comments->create(
            $this->entry,
            $this->author,
            $this->site,
            " \n\t ",
        ))->toThrow(ValidationException::class);
});

it('normalizes CommonMark mention links in notification comments', function (Closure $mention): void {
    $comment = $this->comments->create(
        $this->entry,
        $this->author,
        $this->site,
        sprintf('Hello **A & B**, %s.', $mention($this->mentioned->id)),
    );
    $notifiable = UserModel::query()->findOrFail($this->mentioned->id);

    expect(new ActivityMentionNotification($comment)->toMail($notifiable)->variables['comment'])
        ->toBe('Hello A & B, @grace.');
})->with([
    'plain destination' => fn (int $id): string => "[@grace](craft-user:$id)",
    'angle destination' => fn (int $id): string => "[@grace](<craft-user:$id>)",
    'destination with title' => fn (int $id): string => "[@grace](craft-user:$id \"Grace Hopper\")",
]);

it('rechecks complete mention eligibility before sending', function (): void {
    $comment = $this->comments->create(
        $this->entry,
        $this->author,
        $this->site,
        "Hello [@grace](craft-user:{$this->mentioned->id}).",
    );
    $notification = unserialize(serialize(new ActivityMentionNotification($comment)));
    $notifiable = UserModel::query()->findOrFail($this->mentioned->id);

    expect($notification)->toBeInstanceOf(CpNotification::class)
        ->and($notification->via($notifiable))->toBe([DatabaseChannel::class, MailChannel::class])
        ->and($notification->toDatabase($notifiable))->toMatchArray([
            'title' => 'comment_mention_subject',
            'message' => 'Hello @grace.',
            'byline' => $this->author->name,
            'icon' => 'comment',
            'url' => $this->entry->getCpEditUrl(),
        ])
        ->and($notification->shouldSend($notifiable, MailChannel::class))->toBeTrue();

    UserPermissions::saveUserPermissions(
        $this->mentioned->id,
        array_values(array_diff($this->mentionPermissions, ['accessCp'])),
    );
    UserPermissions::reset();

    expect($notification->shouldSend($notifiable, MailChannel::class))->toBeFalse();
});

it('notifies users added by comment edits', function (): void {
    $added = UserModel::factory()
        ->withPermissions($this->mentionPermissions)
        ->createElement(['admin' => false, 'username' => 'ada']);
    $markdown = "Hello [@grace](craft-user:{$this->mentioned->id}).";
    $comment = $this->comments->create($this->entry, $this->author, $this->site, $markdown);
    $editedMarkdown = "$markdown And [@ada](craft-user:{$added->id}).";

    $this->comments->edit($comment, $this->author, $editedMarkdown, $this->entry);
    $this->comments->edit($comment, $this->author, $editedMarkdown, $this->entry);

    Notification::assertSentTimes(ActivityMentionNotification::class, 2);
    Notification::assertSentTo($this->mentioned, ActivityMentionNotification::class);
    Notification::assertSentTo($added, ActivityMentionNotification::class);
});

it('delivers queued mention notifications through the configured auth model', function (): void {
    config()->set('auth.providers.users.model', ActivityCommentNotificationUser::class);
    Auth::forgetGuards();
    Notification::swap(new ChannelManager(app()));
    Queue::fake();

    $this->comments->create(
        $this->entry,
        $this->author,
        $this->site,
        "Hello [@grace](craft-user:{$this->mentioned->id}).",
    );

    $job = Queue::pushed(
        SendQueuedUserNotifications::class,
        fn (SendQueuedUserNotifications $job): bool => $job->channels === [DatabaseChannel::class],
    )->sole();
    unserialize(serialize($job))->handle(app(ChannelManager::class));

    $recipient = ActivityCommentNotificationUser::query()->findOrFail($this->mentioned->id);
    $this->actingAs($recipient);

    expect($recipient->notifications()->sole()->data['message'])->toBe('Hello @grace.')
        ->and(app(NotificationCenter::class)->get())->toHaveCount(1);
});

it('skips mention emails for subjects without a control panel edit URL', function (): void {
    Notification::swap(new ChannelManager(app()));
    Queue::fake();
    Mail::fake();
    $subject = ActivityCommentNoEditUrlEntry::find()->id($this->entry->id)->one();

    $this->comments->create(
        $subject,
        $this->author,
        $this->site,
        "Hello [@grace](craft-user:{$this->mentioned->id}).",
    );

    $jobs = Queue::pushed(SendQueuedUserNotifications::class);
    expect($subject->getCpEditUrl())->toBeNull()
        ->and($jobs)->toHaveCount(2);

    $failures = 0;

    foreach ($jobs as $job) {
        foreach (range(1, $job->tries) as $attempt) {
            try {
                unserialize(serialize($job))->handle(app(ChannelManager::class));

                break;
            } catch (Throwable) {
                $failures++;
            }
        }
    }

    expect($failures)->toBe(0)
        ->and(UserModel::query()->findOrFail($this->mentioned->id)->notifications()->count())->toBe(1);
    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});

it('returns accepted comments when notification dispatch fails after commit', function (bool $editing): void {
    $comment = $editing
        ? $this->comments->create($this->entry, $this->author, $this->site, 'First version')
        : null;
    $baselineDepth = DB::transactionLevel();
    $dispatchDepth = null;
    $failure = new RuntimeException('Notification queue unavailable.');
    Exceptions::fake();
    Notification::swap(new ChannelManager(app()));
    config()->set('queue.default', 'sync');
    Queue::before(function () use (&$dispatchDepth, $failure): never {
        $dispatchDepth = DB::transactionLevel();

        throw $failure;
    });

    $markdown = "Accepted comment [@grace](craft-user:{$this->mentioned->id}).";
    $data = [
        'elementType' => $this->entry::class,
        'elementId' => $this->entry->id,
        'siteId' => $this->site->id,
        'markdown' => $markdown,
    ];
    $response = $editing
        ? $this->patchJson(action([ActivityCommentsController::class, 'update']), [
            ...$data,
            'commentId' => $comment->id,
        ])
        : $this->postJson(action([ActivityCommentsController::class, 'store']), $data);

    $response->assertSuccessful()->assertJsonPath('event.comment.markdown', $markdown);
    $event = ActivityEvent::query()->eventTypes($editing ? CommentEdited::class : CommentCreated::class)->sole();

    expect($event->data['markdown'])->toBe($markdown)
        ->and($dispatchDepth)->toBe($baselineDepth);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception === $failure);
})->with([
    'creating' => false,
    'editing' => true,
]);

class ActivityCommentNotificationUser extends UserModel
{
    #[Override]
    protected $table = Table::USERS;
}

class ActivityCommentNoEditUrlEntry extends EntryElement
{
    #[Override]
    public static function find(): EntryQuery
    {
        $query = parent::find();
        $query->elementType = static::class;

        return $query;
    }

    #[Override]
    protected function cpEditUrl(): string
    {
        return '';
    }
}
