<?php

declare(strict_types=1);

use craft\queue\JobInterface;
use craft\queue\LegacyJobWrapper;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use function CraftCms\Cms\action_url;

uses(DatabaseTestCase::class);

it('logs what a legacy job logs when queue/run runs it', function(): void {
    config(['queue.default' => 'database']);
    Queue::push(new LegacyJobWrapper(new QueueRunLoggingTestJob()));

    $logged = [];
    Event::listen(function(MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message;
    });

    $this->get(action_url('queue/run'))->assertOk();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($logged)->toContain('Logged by the job');
});

class QueueRunLoggingTestJob implements JobInterface
{
    public function execute($queue): void
    {
        Craft::warning('Logged by the job', 'test-plugin');
    }

    public function getDescription(): ?string
    {
        return null;
    }

    public function getTtr(): int
    {
        return 300;
    }
}
