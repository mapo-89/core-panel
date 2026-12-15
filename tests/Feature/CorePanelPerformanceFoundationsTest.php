<?php

declare(strict_types=1);

use CorePanel\CorePanelServiceProvider;
use CorePanel\Support\Horizon\FairQueuePopper;
use CorePanel\Support\Inertia\CorePanelSharedProps;
use CorePanel\Support\Scheduling\CorePanelSchedule;
use CorePanel\Support\Scheduling\SchedulePhase;
use CorePanel\Support\Settings\SettingsRepository;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\WorkerQueuePaused;
use Illuminate\Queue\Events\WorkerQueueResumed;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\Worker;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

it('rotates busy queues and preserves pause and resume events', function (): void {
    Event::fake([WorkerQueuePaused::class, WorkerQueueResumed::class]);
    $manager = Mockery::mock(QueueManager::class);
    $queues = ['default', 'mail', 'imports'];
    $paused = [];
    $manager->shouldReceive('getPausedQueues')->with('redis', $queues)->andReturnUsing(function () use (&$paused): array {
        return $paused;
    });
    $popper = new FairQueuePopper($manager, app(Dispatcher::class));
    $job = Mockery::mock(Job::class);
    $served = [];
    $pop = function (string $queue) use (&$served, $job): Job {
        $served[] = $queue;

        return $job;
    };
    for ($i = 0; $i < 6; $i++) {
        expect($popper($pop, implode(',', $queues)))->toBe($job);
    }
    expect($served)->toBe([...$queues, ...$queues]);

    $paused = ['default'];
    expect($popper($pop, implode(',', $queues)))->toBe($job)->and(end($served))->toBe('mail');
    Event::assertDispatched(WorkerQueuePaused::class, fn (WorkerQueuePaused $event): bool => $event->queue === 'default');
    $paused = $queues;
    expect($popper($pop, implode(',', $queues)))->toBeNull();
    $paused = [];
    expect($popper($pop, implode(',', $queues)))->toBe($job)->and(end($served))->toBe('imports');
    Event::assertDispatched(WorkerQueueResumed::class, fn (WorkerQueueResumed $event): bool => $event->queue === 'default');
});

it('falls back to standard polling for blocking redis without breaking application boot or scheduled maintenance', function (): void {
    config(['core-panel.horizon.enabled' => true, 'core-panel.horizon.fair_worker' => true,
        'queue.connections.redis.driver' => 'redis', 'queue.connections.redis.block_for' => null]);
    $popper = app(FairQueuePopper::class);
    expect($popper->register())->toBeTrue();
    config(['queue.connections.redis.block_for' => 5]);
    expect($popper->register())->toBeFalse();

    $provider = app()->getProvider(CorePanelServiceProvider::class);
    $configure = new ReflectionMethod($provider, 'configureHorizon');
    Log::spy();
    $configure->invoke($provider);
    Log::shouldHaveReceived('warning')->once();

    $callbacks = new ReflectionProperty(Worker::class, 'popCallbacks');
    expect($callbacks->getValue())->not->toHaveKey(FairQueuePopper::WORKER_NAME);

    app()->instance('command.horizon.snapshot', new stdClass);
    $schedule = new Schedule('UTC');
    app(CorePanelSchedule::class)->register($schedule);
    $commands = collect($schedule->events())->pluck('command')->implode(';');
    expect($commands)->toContain('horizon:snapshot')
        ->toContain('database-backups:auto')->toContain('system-updates:auto');

    config(['queue.connections.redis.block_for' => null]);
    expect($popper->register())->toBeTrue();
    expect($callbacks->getValue())->toHaveKey(FairQueuePopper::WORKER_NAME);
    Worker::popUsing(FairQueuePopper::WORKER_NAME, null);
});

it('generates valid configurable minute phases without changing frequency', function (int $interval, int $offset, string $expected): void {
    $expression = SchedulePhase::minutes($interval, $offset);
    expect($expression)->toBe($expected);
    $cron = new CronExpression($expression);
    $minutes = [];
    for ($minute = 0; $minute < 60; $minute++) {
        if ($cron->isDue(new DateTimeImmutable(sprintf('2026-12-06 10:%02d:00 UTC', $minute)))) {
            $minutes[] = $minute;
        }
    }
    $expectedMinutes = [];
    for ($minute = $offset; $minute < 60; $minute += $interval) {
        $expectedMinutes[] = $minute;
    }
    expect($minutes)->toBe($expectedMinutes);
})->with([[1, 0, '* * * * *'], [5, 0, '*/5 * * * *'], [5, 2, '2-57/5 * * * *'], [10, 5, '5-55/10 * * * *'], [60, 31, '31 * * * *']]);

it('validates scheduler offsets', function (): void {
    expect(fn () => SchedulePhase::minutes(7, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => SchedulePhase::minutes(5, 5))->toThrow(InvalidArgumentException::class)
        ->and(fn () => SchedulePhase::minutes(0))->toThrow(InvalidArgumentException::class);
});

it('configures horizon snapshot phase without delaying per-minute administration tasks', function (): void {
    config(['core-panel.horizon.snapshot_minute_offset' => 3, 'core-panel.horizon.enabled' => true]);
    app()->instance('command.horizon.snapshot', new stdClass);
    $schedule = new Schedule('UTC');
    app(CorePanelSchedule::class)->register($schedule);
    $events = collect($schedule->events());
    expect($events->first(fn ($event): bool => str_contains($event->command ?? '', 'horizon:snapshot'))?->expression)->toBe('3-58/5 * * * *')
        ->and($events->first(fn ($event): bool => str_contains($event->command ?? '', 'database-backups:auto'))?->expression)->toBe('* * * * *')
        ->and($events->first(fn ($event): bool => str_contains($event->command ?? '', 'system-updates:auto'))?->expression)->toBe('* * * * *');
});

it('does not load settings for unrelated inertia partial reloads and memoizes the requested shared props', function (): void {
    $settings = Mockery::mock(SettingsRepository::class);
    $settings->shouldReceive('public')->once()->andReturn(['general' => ['app_name' => 'Fixture']]);
    $this->app->instance(SettingsRepository::class, $settings);

    $request = Request::create('/fixture', 'GET', server: [
        'HTTP_X_INERTIA' => 'true',
        'HTTP_X_INERTIA_PARTIAL_COMPONENT' => 'Fixture',
        'HTTP_X_INERTIA_PARTIAL_DATA' => 'locale',
    ]);
    $props = app(CorePanelSharedProps::class)->forRequest($request, lazy: true);
    expect($props['appName'])->toBeInstanceOf(Closure::class)
        ->and($props['corePanel']['settings'])->toBeInstanceOf(Closure::class);
    $response = Inertia::render('Fixture', $props)->toResponse($request);
    $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($data['props'])->not->toHaveKey('appName');

    $request->headers->set('X-Inertia-Partial-Data', 'appName,corePanel.name,corePanel.settings');
    $response = Inertia::render('Fixture', $props)->toResponse($request);
    $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($data['props']['appName'])->toBe('Fixture')
        ->and($data['props']['corePanel']['name'])->toBe('Fixture')
        ->and($data['props']['corePanel']['settings']['general']['app_name'])->toBe('Fixture');
});

it('preserves the eager shared props API for existing hosts', function (): void {
    $settings = Mockery::mock(SettingsRepository::class);
    $settings->shouldReceive('public')->once()->andReturn(['general' => ['app_name' => 'Eager']]);
    $this->app->instance(SettingsRepository::class, $settings);
    $props = app(CorePanelSharedProps::class)->forRequest(Request::create('/fixture'));
    expect($props['appName'])->toBe('Eager')
        ->and($props['corePanel']['settings'])->toBe(['general' => ['app_name' => 'Eager']]);
});

it('keeps the horizon scaffold defaults and opts in to a single named fair worker', function (): void {
    $path = dirname(__DIR__, 2).'/stubs/config/horizon.php';
    $environment = Env::getRepository();
    $previous = $environment->get('HORIZON_FAIR_WORKER');
    try {
        $environment->set('HORIZON_FAIR_WORKER', 'false');
        $default = require $path;
        expect($default['defaults']['supervisor-1']['balance'])->toBe('auto')
            ->and($default['environments']['production']['supervisor-1']['maxProcesses'])->toBe(10);
        $environment->clear('HORIZON_FAIR_WORKER');
        $environment->set('HORIZON_FAIR_WORKER', 'true');
        $fair = require $path;
        expect($fair['defaults']['supervisor-1']['balance'])->toBeFalse()
            ->and($fair['defaults']['supervisor-1']['workersName'])->toBe(FairQueuePopper::WORKER_NAME)
            ->and($fair['environments']['production']['supervisor-1']['maxProcesses'])->toBe(1)
            ->and($fair['environments']['local']['supervisor-1']['maxProcesses'])->toBe(1);
    } finally {
        $environment->clear('HORIZON_FAIR_WORKER');
        if ($previous !== null) {
            $environment->set('HORIZON_FAIR_WORKER', $previous);
        }
    }
});

it('keeps nested host overrides and the package settings lazy on partial reloads', function (): void {
    $this->migrateScaffoldDatabase();
    $settings = Mockery::mock(SettingsRepository::class);
    $settings->shouldReceive('public')->once()->andReturn(['general' => ['timezone' => 'Europe/Berlin'], 'ui' => ['other' => 'blue']]);
    app()->instance(SettingsRepository::class, $settings);
    $request = Request::create('/fixture', 'GET', server: [
        'HTTP_X_INERTIA' => 'true',
        'HTTP_X_INERTIA_PARTIAL_COMPONENT' => 'Fixture',
        'HTTP_X_INERTIA_PARTIAL_DATA' => 'locale',
    ]);
    $request->setLaravelSession(app('session.store'));
    $shared = app(CorePanelSharedProps::class);
    $props = $shared->merge($shared->forRequest($request, lazy: true), ['corePanel' => ['settings' => ['ui' => ['primary_color_token' => 'purple']]]]);
    $response = Inertia::render('Fixture', $props)->toResponse($request);
    $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($data['props'])->not->toHaveKey('corePanel');

    $request->headers->remove('X-Inertia-Partial-Component');
    $request->headers->remove('X-Inertia-Partial-Data');
    $response = Inertia::render('Fixture', $props)->toResponse($request);
    $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($data['props']['corePanel']['settings'])->toBe([
        'general' => ['timezone' => 'Europe/Berlin'],
        'ui' => ['other' => 'blue', 'primary_color_token' => 'purple'],
    ]);
});

it('falls back to the default snapshot cadence without disabling essential maintenance jobs', function (mixed $offset): void {
    config(['core-panel.horizon.enabled' => true, 'core-panel.horizon.snapshot_minute_offset' => $offset]);
    app()->instance('command.horizon.snapshot', new stdClass);
    $schedule = new Schedule('UTC');
    app(CorePanelSchedule::class)->register($schedule);
    $events = collect($schedule->events());
    expect($events->first(fn ($event): bool => str_contains($event->command ?? '', 'horizon:snapshot'))?->expression)->toBe('*/5 * * * *')
        ->and($events->first(fn ($event): bool => str_contains($event->command ?? '', 'database-backups:auto'))?->expression)->toBe('* * * * *')
        ->and($events->first(fn ($event): bool => str_contains($event->command ?? '', 'system-updates:auto'))?->expression)->toBe('* * * * *');
})->with([5, -1, 'invalid', '2.5', true]);
