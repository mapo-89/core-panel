<?php

declare(strict_types=1);

use CorePanel\Domain\ActivityLog\DTOs\ActivityLogData;
use CorePanel\Models\AuthenticationLog;
use CorePanel\Support\ActivityLog\ActivityLogService;
use CorePanel\Support\Auth\AuthenticationLogRecorder;
use CorePanel\Support\Logs\LogEntryFilter;
use CorePanel\Support\Logs\LogEntryQuery;
use CorePanel\Support\Logs\LogFileData;
use CorePanel\Support\Logs\LogFileManager;
use CorePanel\Support\Logs\LogFileQuery;
use CorePanel\Tests\Fakes\ActivityLogStore;
use CorePanel\Tests\FakeUser;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('pdo_sqlite is not available in this environment.');
    }

    $this->migrateScaffoldDatabase();
    ActivityLogStore::reset();
});

it('records successful, failed, and logout authentication events', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        expect(true)->toBeTrue();

        return;
    }

    $session = app('session.store');
    $session->start();

    $user = FakeUser::query()->create([
        'email' => 'developer@example.test',
        'first_name' => 'Dev',
        'last_name' => 'User',
        'password' => bcrypt('password'),
    ]);

    $successRequest = Request::create('/login', 'POST', [
        'email' => 'developer@example.test',
    ]);
    $successRequest->headers->set('User-Agent', 'Mozilla/5.0 (Macintosh; Intel Mac OS X) Chrome/124.0');
    $successRequest->server->set('REMOTE_ADDR', '127.0.0.1');
    $successRequest->setLaravelSession($session);
    app()->instance('request', $successRequest);

    /** @var AuthenticationLogRecorder $recorder */
    $recorder = app(AuthenticationLogRecorder::class);
    $recorder->recordSuccessfulLogin(new Login('web', $user, false));

    $successfulLog = AuthenticationLog::query()->latest('login_at')->first();

    expect($successfulLog)->not->toBeNull()
        ->and($successfulLog?->getAttribute('login_successful'))->toBeTrue()
        ->and($successfulLog?->getAttribute('user_id'))->toBe((string) $user->getAuthIdentifier())
        ->and($successfulLog?->getAttribute('browser'))->toBe('Chrome')
        ->and($successfulLog?->getAttribute('properties'))->toMatchArray([
            'auth_method' => 'form',
        ]);

    $failedRequest = Request::create('/login', 'POST', [
        'email' => 'unknown@example.test',
    ]);
    $failedRequest->headers->set('User-Agent', 'Mozilla/5.0 (X11; Linux x86_64) Firefox/126.0');
    $failedRequest->server->set('REMOTE_ADDR', '127.0.0.2');
    $failedRequest->setLaravelSession($session);
    app()->instance('request', $failedRequest);

    $recorder->recordFailedLogin(new Failed('web', null, [
        'email' => 'unknown@example.test',
    ]));

    $failedLog = AuthenticationLog::query()
        ->where('login', 'unknown@example.test')
        ->latest('login_at')
        ->first();

    expect($failedLog)->not->toBeNull()
        ->and($failedLog?->getAttribute('login_successful'))->toBeFalse()
        ->and($failedLog?->getAttribute('browser'))->toBe('Firefox')
        ->and($failedLog?->getAttribute('properties'))->toMatchArray([
            'auth_method' => 'form',
        ]);

    $session->migrate(true);
    $rotatedSessionId = $session->getId();

    $logoutRequest = Request::create('/logout', 'POST');
    $logoutRequest->setLaravelSession($session);
    app()->instance('request', $logoutRequest);

    $recorder->recordLogout(new Logout('web', $user));

    $refreshedSuccessfulLog = $successfulLog?->fresh();

    expect($refreshedSuccessfulLog?->getAttribute('logout_at'))->not->toBeNull()
        ->and($refreshedSuccessfulLog?->getAttribute('session_id'))->toBe($rotatedSessionId);
});

it('deduplicates repeated successful events for the same session without hiding separate sessions', function (): void {
    $user = FakeUser::query()->create(['email' => 'separate-sessions@example.test', 'first_name' => 'Separate', 'last_name' => 'Sessions', 'password' => 'secret']);
    $session = app('session.store');
    $session->start();
    $recorder = app(AuthenticationLogRecorder::class);

    foreach (range(1, 2) as $attempt) {
        $request = Request::create('/login', 'POST');
        $request->setLaravelSession($session);
        app()->instance('request', $request);
        $recorder->recordSuccessfulLogin(new Login('web', $user, true));
    }
    expect(AuthenticationLog::count())->toBe(1);

    $session->migrate(true);
    $request = Request::create('/login', 'POST');
    $request->setLaravelSession($session);
    app()->instance('request', $request);
    $recorder->recordSuccessfulLogin(new Login('web', $user, true));

    expect(AuthenticationLog::count())->toBe(2)
        ->and(AuthenticationLog::query()->distinct()->count('session_id'))->toBe(2);
});

it('returns structured authentication log details for the detail modal', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        expect(true)->toBeTrue();

        return;
    }

    config()->set('core-panel.user_model', FakeUser::class);

    $user = FakeUser::query()->create([
        'email' => 'developer@example.test',
        'first_name' => 'Dev',
        'last_name' => 'User',
        'password' => bcrypt('password'),
    ]);

    Role::findOrCreate('super-admin', 'web');
    $user->assignRole('super-admin');

    $log = AuthenticationLog::query()->create([
        'browser' => 'Chrome',
        'device_name' => 'MacBook Pro',
        'device_type' => 'desktop',
        'guard' => 'web',
        'ip_address' => '127.0.0.1',
        'last_active_at' => now()->subMinute(),
        'login' => $user->getAttribute('email'),
        'login_at' => now()->subHour(),
        'login_successful' => true,
        'logout_at' => now(),
        'platform' => 'macOS',
        'properties' => [
            'auth_method' => 'socialite',
            'remember' => true,
            'social_provider' => 'github',
            'user_agent' => 'Mozilla/5.0',
        ],
        'user_id' => $user->getKey(),
    ]);

    $this->actingAs($user)
        ->getJson(route('core-panel.authentication-logs.show', $log))
        ->assertOk()
        ->assertJsonPath('data.authMethod', 'socialite')
        ->assertJsonPath('data.socialProvider', 'github')
        ->assertJsonPath('data.userAvatarUrl', null)
        ->assertJsonPath('data.userAgent', 'Mozilla/5.0')
        ->assertJsonPath('data.deviceName', 'MacBook Pro')
        ->assertJsonPath('data.deviceType', 'desktop')
        ->assertJsonPath('data.browser', 'Chrome')
        ->assertJsonPath('data.platform', 'macOS')
        ->assertJsonPath('data.properties.remember', true);

    $log->forceFill(['logout_at' => null, 'properties' => ['auth_method' => 'remember', 'remember' => true]])->save();
    $this->getJson(route('core-panel.authentication-logs.show', $log))
        ->assertOk()->assertJsonPath('data.authMethod', 'remember')->assertJsonPath('data.authenticationResult', 'restored');
});

it('lists log files and parses structured log entries', function (): void {
    $logsDirectory = storage_path('logs');
    File::ensureDirectoryExists($logsDirectory);
    $filename = 'laravel.log';
    $path = $logsDirectory.'/'.$filename;

    File::put($path, implode("\n", [
        '[2026-05-12 10:11:12] local.ERROR: First failure {"request_id":"abc"}',
        '#0 /var/www/html/app/Example.php(10): Demo->run()',
        '[2026-05-12 10:12:13] local.INFO: Follow-up message',
        '',
    ]));

    /** @var LogFileQuery $files */
    $files = app(LogFileQuery::class);
    /** @var LogEntryQuery $entries */
    $entries = app(LogEntryQuery::class);

    $file = $files->find($filename);
    $result = $entries->paginate($filename, LogEntryFilter::fromArray([
        'per_page' => 10,
    ]));

    expect($file)->not->toBeNull()
        ->and($file?->channelType)->toBe('single')
        ->and($result['eof'])->toBeTrue()
        ->and($result['entries'])->toHaveCount(2)
        ->and($result['entries'][0]['level'])->toBe('info')
        ->and($result['entries'][1]['level'])->toBe('error')
        ->and($result['entries'][1]['context'])->toMatchArray([
            'request_id' => 'abc',
        ])
        ->and($result['entries'][1]['stack'])->toContain('Demo->run')
        ->and($result['entries'][0]['message'])->toBe('Follow-up message');

    File::delete($path);
});

it('can read a bounded log snapshot from the start after new entries arrive', function (): void {
    $filename = 'bounded-snapshot.log';
    File::ensureDirectoryExists(storage_path('logs'));
    $file = storage_path('logs/'.$filename);
    $lines = array_map(fn (int $number): string => "[2026-05-12 10:11:12] local.ERROR: Entry $number", range(1, LogEntryFilter::MAX_PER_PAGE));

    File::put($file, implode("\n", $lines)."\n");

    try {
        $query = app(LogEntryQuery::class);
        $first = $query->paginate($filename, LogEntryFilter::fromArray(['per_page' => 100]));
        expect($first['eof'])->toBeFalse();

        $snapshotFilter = LogEntryFilter::fromArray(['per_page' => LogEntryFilter::MAX_PER_PAGE]);
        $snapshot = $query->paginate($filename, $snapshotFilter);
        expect($snapshot['entries'])->toHaveCount(LogEntryFilter::MAX_PER_PAGE)
            ->and($snapshot['eof'])->toBeTrue();

        File::append($file, "[2026-05-12 10:11:13] local.ERROR: New entry\n");
        $updated = $query->paginate($filename, $snapshotFilter);
        $messages = array_column($updated['entries'], 'message');
        expect($messages[0])->toBe('New entry')
            ->and($messages)->toHaveCount(LogEntryFilter::MAX_PER_PAGE)
            ->and(array_unique($messages))->toHaveCount(LogEntryFilter::MAX_PER_PAGE)
            ->and($updated['eof'])->toBeFalse();
    } finally {
        File::delete($file);
    }
});

it('paginates log entries without changing newest-first ordering', function (): void {
    $logsDirectory = storage_path('logs');
    File::ensureDirectoryExists($logsDirectory);
    $filename = 'pagination-test.log';
    $path = $logsDirectory.'/'.$filename;

    File::put($path, implode("\n", [
        '[2026-05-12 10:00:00] local.ERROR: First failure {"request_id":"first"}',
        '#0 /var/www/html/app/First.php(10): Demo->run()',
        '[2026-05-12 10:05:00] local.WARNING: Second warning',
        '[2026-05-12 10:10:00] local.INFO: Third info',
        '',
    ]));

    /** @var LogEntryQuery $entries */
    $entries = app(LogEntryQuery::class);

    $firstPage = $entries->paginate($filename, LogEntryFilter::fromArray([
        'per_page' => 2,
    ]));
    $secondPage = $entries->paginate($filename, LogEntryFilter::fromArray([
        'cursor' => $firstPage['next_cursor'],
        'per_page' => 2,
    ]));

    expect($firstPage['eof'])->toBeFalse()
        ->and($firstPage['next_cursor'])->toBe(2)
        ->and($firstPage['entries'])->toHaveCount(2)
        ->and($firstPage['entries'][0]['level'])->toBe('info')
        ->and($firstPage['entries'][0]['message'])->toBe('Third info')
        ->and($firstPage['entries'][1]['level'])->toBe('warning')
        ->and($firstPage['entries'][1]['message'])->toBe('Second warning')
        ->and($secondPage['eof'])->toBeTrue()
        ->and($secondPage['next_cursor'])->toBeNull()
        ->and($secondPage['entries'])->toHaveCount(1)
        ->and($secondPage['entries'][0]['level'])->toBe('error')
        ->and($secondPage['entries'][0]['context'])->toMatchArray([
            'request_id' => 'first',
        ])
        ->and($secondPage['entries'][0]['stack'])->toContain('Demo->run');

    File::delete($path);
});

it('renders the log file detail page for super admins', function (): void {
    $logsDirectory = storage_path('logs');
    File::ensureDirectoryExists($logsDirectory);
    $filename = 'laravel-2026-05-13.log';
    $olderFilename = 'laravel-2026-05-12.log';
    $path = $logsDirectory.'/'.$filename;
    $olderPath = $logsDirectory.'/'.$olderFilename;

    File::put($path, implode("\n", [
        '[2026-05-13 10:11:12] local.ERROR: First failure {"request_id":"abc"}',
        '#0 /var/www/html/app/Example.php(10): Demo->run()',
        '[2026-05-13 10:12:13] local.INFO: Second message',
        '',
    ]));
    File::put($olderPath, "[2026-05-12 09:00:00] local.INFO: Older file\n");
    touch($olderPath, now()->subDay()->timestamp);

    $user = FakeUser::query()->create([
        'email' => 'super-admin@example.test',
        'first_name' => 'Super',
        'last_name' => 'Admin',
        'password' => bcrypt('password'),
    ]);

    Role::findOrCreate('super-admin', 'web');
    $user->assignRole('super-admin');

    $response = $this->actingAs($user)
        ->withHeaders([
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
        ])
        ->get(route('core-panel.log-files.show', ['filename' => $filename]))
        ->assertOk()
        ->assertJsonPath('component', 'Logs/File')
        ->assertJsonPath('props.file.name', $filename)
        ->assertJsonPath('props.file.channelType', 'daily')
        ->assertJsonCount(2, 'props.initialEntries')
        ->assertJsonPath('props.initialEntries.0.message', 'Second message')
        ->assertJsonPath('props.initialEntries.1.message', 'First failure')
        ->assertJsonPath('props.files.0.name', $filename);

    /** @var array<int, array{name:string}> $files */
    $files = $response->json('props.files');

    expect(collect($files)->pluck('name')->all())->toContain($filename, $olderFilename);

    File::delete([$path, $olderPath]);
});

it('applies table pagination to the default logs tab when the URL contains no tab', function (): void {
    config()->set('core-panel.user_model', FakeUser::class);
    $user = FakeUser::query()->create([
        'email' => 'default-logs-tab@example.test',
        'first_name' => 'Super',
        'last_name' => 'Admin',
        'password' => bcrypt('password'),
    ]);
    Role::findOrCreate('super-admin', 'web');
    $user->assignRole('super-admin');

    foreach (range(1, 13) as $number) {
        app(ActivityLogService::class)
            ->withCauser($user)->log($user, 'updated', ['number' => $number]);
    }

    $this->actingAs($user)->get(route('core-panel.logs.index', ['per_page' => 'all', 'page' => 3]), [
        'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest',
    ])->assertOk()
        ->assertJsonPath('props.activeTab', 'activity')
        ->assertJsonPath('props.activityTab.logs.showAll', true)
        ->assertJsonPath('props.activityTab.logs.currentPage', 1)
        ->assertJsonCount(13, 'props.activityTab.logs.data')
        ->assertJsonPath('props.authenticationTab.logs.showAll', false)
        ->assertJsonPath('props.logsTab.files.showAll', false);

    $this->actingAs($user)->get(route('core-panel.logs.index', ['per_page' => 10, 'page' => 2]), [
        'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest',
    ])->assertOk()
        ->assertJsonPath('props.activityTab.logs.showAll', false)
        ->assertJsonPath('props.activityTab.logs.currentPage', 2)
        ->assertJsonCount(3, 'props.activityTab.logs.data');
});

it('filters log files on the consolidated logs index', function (): void {
    config()->set('core-panel.user_model', FakeUser::class);

    $logsDirectory = storage_path('logs');
    File::ensureDirectoryExists($logsDirectory);
    $activeFilename = 'laravel.log';
    $archivedFilename = 'worker.log';

    File::put($logsDirectory.'/'.$activeFilename, "[2026-05-13 10:11:12] local.INFO: Active\n");
    File::put($logsDirectory.'/'.$archivedFilename, "[2026-05-13 10:11:12] local.INFO: Archived\n");
    touch($logsDirectory.'/'.$archivedFilename, now()->subHour()->timestamp);

    $user = FakeUser::query()->create([
        'email' => 'super-admin@example.test',
        'first_name' => 'Super',
        'last_name' => 'Admin',
        'password' => bcrypt('password'),
    ]);

    Role::findOrCreate('super-admin', 'web');
    $user->assignRole('super-admin');

    $response = $this->actingAs($user)
        ->withHeaders([
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
        ])
        ->get(route('core-panel.logs.index', [
            'tab' => 'logs',
            'filter' => [
                'channel' => 'single',
                'state' => 'active',
            ],
            'search' => 'laravel',
        ]));

    $response->assertOk()
        ->assertJsonPath('component', 'Logs/Index')
        ->assertJsonCount(1, 'props.logsTab.files.data')
        ->assertJsonPath('props.logsTab.filters.channel', 'single')
        ->assertJsonPath('props.logsTab.filters.state', 'active')
        ->assertJsonPath('props.logsTab.files.data.0.name', $activeFilename)
        ->assertJsonPath('props.logsTab.files.data.0.canClear', true)
        ->assertJsonPath('props.logsTab.files.data.0.canDelete', false);

    $this->actingAs($user)->get(route('core-panel.logs.index', ['tab' => 'logs', 'sort' => 'modifiedAt']), [
        'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest',
    ])->assertOk()
        ->assertJsonPath('props.logsTab.filters.direction', 'asc')
        ->assertJsonPath('props.logsTab.files.data.0.name', $archivedFilename);

    $this->actingAs($user)->get(route('core-panel.logs.index', ['tab' => 'logs', 'per_page' => 'all', 'page' => 3]), [
        'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest',
    ])->assertOk()
        ->assertJsonPath('props.logsTab.files.currentPage', 1)
        ->assertJsonPath('props.logsTab.files.showAll', true)
        ->assertJsonPath('props.logsTab.files.lastPage', 1);

    File::delete([$logsDirectory.'/'.$activeFilename, $logsDirectory.'/'.$archivedFilename]);
});

it('deletes inactive log files for super admins', function (): void {
    $logsDirectory = storage_path('logs');
    File::ensureDirectoryExists($logsDirectory);
    $filename = 'laravel-2026-05-12.log';
    $path = $logsDirectory.'/'.$filename;

    File::put($path, "[2026-05-12 10:11:12] local.INFO: Archived\n");
    touch($path, now()->subHour()->timestamp);

    $user = FakeUser::query()->create([
        'email' => 'super-admin@example.test',
        'first_name' => 'Super',
        'last_name' => 'Admin',
        'password' => bcrypt('password'),
    ]);

    Role::findOrCreate('super-admin', 'web');
    $user->assignRole('super-admin');

    $this->from(route('core-panel.logs.index', ['tab' => 'logs']))
        ->actingAs($user)
        ->delete(route('core-panel.log-files.destroy', ['filename' => $filename]))
        ->assertStatus(303)
        ->assertRedirect(route('core-panel.logs.index', ['tab' => 'logs']))
        ->assertSessionHas('success', __('page-log-files.file_deleted', ['name' => $filename]));

    expect(file_exists($path))->toBeFalse();
});

it('does not delete the active log file', function (): void {
    $logsDirectory = storage_path('logs');
    File::ensureDirectoryExists($logsDirectory);
    $filename = 'laravel.log';
    $path = $logsDirectory.'/'.$filename;

    File::put($path, "[2026-05-12 10:11:12] local.INFO: Active\n");

    $user = FakeUser::query()->create([
        'email' => 'super-admin@example.test',
        'first_name' => 'Super',
        'last_name' => 'Admin',
        'password' => bcrypt('password'),
    ]);

    Role::findOrCreate('super-admin', 'web');
    $user->assignRole('super-admin');

    $this->actingAs($user)
        ->delete(route('core-panel.log-files.destroy', ['filename' => $filename]))
        ->assertStatus(422)
        ->assertSessionMissing('success');

    expect(file_exists($path))->toBeTrue();

    File::delete($path);
});

it('does not delete an idle single-channel log file', function (): void {
    $logsDirectory = storage_path('logs');
    File::ensureDirectoryExists($logsDirectory);
    $filename = 'laravel.log';
    $path = $logsDirectory.'/'.$filename;

    File::put($path, "[2026-05-12 10:11:12] local.INFO: Idle single log\n");
    touch($path, now()->subHour()->timestamp);

    $user = FakeUser::query()->create([
        'email' => 'super-admin@example.test',
        'first_name' => 'Super',
        'last_name' => 'Admin',
        'password' => bcrypt('password'),
    ]);

    Role::findOrCreate('super-admin', 'web');
    $user->assignRole('super-admin');

    /** @var LogFileQuery $files */
    $files = app(LogFileQuery::class);
    $file = $files->find($filename);

    expect($file)->not->toBeNull()
        ->and($file?->isActive)->toBeTrue()
        ->and($file?->canDelete)->toBeFalse()
        ->and($file?->canClear)->toBeTrue();

    $this->actingAs($user)
        ->delete(route('core-panel.log-files.destroy', ['filename' => $filename]))
        ->assertStatus(422)
        ->assertSessionMissing('success');

    expect(file_exists($path))->toBeTrue();

    File::delete($path);
});

it('clears single log files for super admins', function (): void {
    $logsDirectory = storage_path('logs');
    File::ensureDirectoryExists($logsDirectory);
    $filename = 'laravel.log';
    $path = $logsDirectory.'/'.$filename;

    File::put($path, "[2026-05-12 10:11:12] local.INFO: Active\n");

    $user = FakeUser::query()->create([
        'email' => 'super-admin@example.test',
        'first_name' => 'Super',
        'last_name' => 'Admin',
        'password' => bcrypt('password'),
    ]);

    Role::findOrCreate('super-admin', 'web');
    $user->assignRole('super-admin');

    $this->from(route('core-panel.logs.index', ['tab' => 'logs']))
        ->actingAs($user)
        ->delete(route('core-panel.log-files.clear', ['filename' => $filename]))
        ->assertStatus(303)
        ->assertRedirect(route('core-panel.logs.index', ['tab' => 'logs']))
        ->assertSessionHas('success', __('page-log-files.file_cleared', ['name' => $filename]));

    expect(file_get_contents($path))->toBe('');

    File::delete($path);
});

it('does not report log file operations as successful when the filesystem operation fails', function (string $operation, string $message): void {
    $file = new LogFileData(
        name: 'test.log',
        path: storage_path('logs/test.log'),
        sizeBytes: 10,
        modifiedAt: now(),
        channelType: 'other',
        isActive: false,
        canDelete: true,
        canClear: true,
    );

    $filesystem = File::partialMock();
    $filesystem->shouldReceive('exists')->with($file->path)->once()->andReturnTrue();

    if ($operation === 'clear') {
        $filesystem->shouldReceive('put')->with($file->path, '')->once()->andReturnFalse();
    } else {
        $filesystem->shouldReceive('delete')->with($file->path)->once()->andReturnFalse();
    }

    expect(fn () => app(LogFileManager::class)->{$operation}($file))
        ->toThrow(RuntimeException::class, $message);
})->with([
    'clear' => ['clear', 'The requested log file could not be cleared.'],
    'delete' => ['delete', 'The requested log file could not be deleted.'],
]);

it('maps activity models without calling an undefined changes method', function (): void {
    $activity = Activity::query()->create([
        'event' => 'updated',
        'description' => 'updated',
        'log_name' => 'default',
        'properties' => [
            'changes' => [
                'attributes' => [
                    'name' => 'Updated name',
                ],
            ],
        ],
        'created_at' => now(),
    ]);

    $data = ActivityLogData::fromModel($activity);

    expect($data->changes)->toMatchArray([
        'attributes' => [
            'name' => 'Updated name',
        ],
    ]);
});

it('treats system-triggered activity entries as system even when a user caused them', function (): void {
    $user = FakeUser::query()->create([
        'email' => 'admin@example.test',
        'first_name' => 'Admin',
        'last_name' => 'User',
        'password' => bcrypt('password'),
    ]);

    $activity = Activity::query()->create([
        'event' => 'updated',
        'description' => 'updated',
        'log_name' => 'default',
        'causer_type' => $user::class,
        'causer_id' => $user->getKey(),
        'properties' => [
            'causer_display' => 'system',
            'subject_type' => 'role_permissions',
        ],
        'created_at' => now(),
    ]);

    $data = ActivityLogData::fromModel($activity);

    expect($data->systemCauser)->toBeTrue()
        ->and($data->causerId)->toBeNull()
        ->and($data->causerName)->toBeNull()
        ->and($data->toArray())->toMatchArray([
            'systemCauser' => true,
            'causerId' => null,
            'causerName' => null,
        ]);
});

it('extracts activity old and new values from top-level properties for the detail table', function (): void {
    $activity = Activity::query()->create([
        'event' => 'updated',
        'description' => 'updated',
        'log_name' => 'default',
        'properties' => [
            'attributes' => [
                'name' => 'Updated name',
                'status' => 'active',
            ],
            'old' => [
                'name' => 'Original name',
                'status' => 'draft',
            ],
        ],
        'created_at' => now(),
    ]);

    $data = ActivityLogData::fromModel($activity);

    expect($data->changes)->toMatchArray([
        'attributes' => [
            'name' => 'Updated name',
            'status' => 'active',
        ],
        'old' => [
            'name' => 'Original name',
            'status' => 'draft',
        ],
    ]);
});

it('records changed user profile attributes when updating a user', function (): void {
    Gate::before(static fn (): bool => true);
    config()->set('core-panel.user_model', FakeUser::class);

    Permission::findOrCreate('users.update', 'web');

    $role = Role::findOrCreate('admin', 'web');

    $actor = FakeUser::query()->create([
        'email' => 'actor@example.test',
        'first_name' => 'Action',
        'last_name' => 'User',
        'password' => Hash::make('secret-password'),
        'status' => 'active',
    ]);
    $actor->givePermissionTo('users.update');

    $target = FakeUser::query()->create([
        'email' => 'target@example.test',
        'first_name' => 'Original',
        'last_name' => 'Name',
        'password' => Hash::make('secret-password'),
        'status' => 'active',
    ]);
    $target->assignRole($role);

    $response = $this
        ->actingAs($actor)
        ->put(route('core-panel.users.update', $target->getKey()), [
            'email' => 'target@example.test',
            'first_name' => 'Updated',
            'last_name' => 'Name',
            'password' => '',
            'password_confirmation' => '',
            'role_names' => [$role->getAttribute('name')],
            'status' => 'active',
            'user_group_ids' => [],
        ]);

    $response
        ->assertRedirect(route('core-panel.users.show', $target->getKey()))
        ->assertSessionHas('status', trans('page-users.users.updated'));

    $activity = collect(ActivityLogStore::$entries)->last();

    expect($activity)->not->toBeNull()
        ->and(data_get($activity, 'event'))->toBe('updated')
        ->and((array) data_get($activity, 'properties'))->toMatchArray([
            'attributes' => [
                'first_name' => 'Updated',
            ],
            'old' => [
                'first_name' => 'Original',
            ],
        ]);
});
