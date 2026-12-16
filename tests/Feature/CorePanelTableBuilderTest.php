<?php

declare(strict_types=1);

use CorePanel\Support\Query\Filters\GlobalSearchFilter;
use CorePanel\Support\Query\QueryBuilderAdapter;
use CorePanel\Support\TableBuilder\Actions\BulkDeleteAction;
use CorePanel\Support\TableBuilder\Actions\DeleteAction;
use CorePanel\Support\TableBuilder\Actions\EditAction;
use CorePanel\Support\TableBuilder\Columns\BadgeColumn;
use CorePanel\Support\TableBuilder\Columns\BooleanColumn;
use CorePanel\Support\TableBuilder\Columns\DateColumn;
use CorePanel\Support\TableBuilder\Columns\TextColumn;
use CorePanel\Support\TableBuilder\Filters\DateRangeFilter;
use CorePanel\Support\TableBuilder\Filters\SelectFilter;
use CorePanel\Support\TableBuilder\Filters\TextFilter;
use CorePanel\Support\TableBuilder\Table;
use CorePanel\Tests\FakeUser;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

function tableBuilderDataset(): Collection
{
    return collect([
        [
            'id' => 1,
            'name' => 'Anna',
            'email' => 'anna@example.test',
            'status' => 'active',
            'is_active' => true,
            'created_at' => '2026-05-01 10:00:00',
        ],
        [
            'id' => 2,
            'name' => 'Berta',
            'email' => 'berta@example.test',
            'status' => 'inactive',
            'is_active' => false,
            'created_at' => '2026-05-03 10:00:00',
        ],
        [
            'id' => 3,
            'name' => 'Clara',
            'email' => 'clara@example.test',
            'status' => 'active',
            'is_active' => true,
            'created_at' => '2026-05-02 10:00:00',
        ],
    ]);
}

function tableBuilder(): Table
{
    return Table::make()
        ->query(tableBuilderDataset())
        ->queryBuilderAdapter(new QueryBuilderAdapter)
        ->columns([
            TextColumn::make('name')->label('Name')->searchable()->sortable(),
            TextColumn::make('email')->label('E-Mail')->searchable(),
            BadgeColumn::make('status')->label('Status')->sortable(),
            BooleanColumn::make('is_active')->label('Aktiv'),
            DateColumn::make('created_at')->label('Erstellt am')->sortable(),
        ])
        ->filters([
            TextFilter::make('name')->label('Name'),
            SelectFilter::make('status')->label('Status')->options([
                'active' => 'Active',
                'inactive' => 'Inactive',
            ]),
            DateRangeFilter::make('created_at')->label('Erstellt am'),
        ])
        ->actions([
            EditAction::make(),
            DeleteAction::make(),
            BulkDeleteAction::make(),
        ]);
}

it('sorts rows server-side', function (): void {
    $result = tableBuilder()
        ->request(Request::create('/users', 'GET', [
            'sort' => '-created_at',
        ]))
        ->result()
        ->toArray();

    expect($result['rows'][0]['name'])->toBe('Berta')
        ->and($result['rows'][1]['name'])->toBe('Clara')
        ->and($result['rows'][2]['name'])->toBe('Anna');
});

it('searches rows server-side across searchable columns', function (): void {
    $result = tableBuilder()
        ->request(Request::create('/users', 'GET', [
            'search' => 'clara@example',
        ]))
        ->result()
        ->toArray();

    expect($result['rows'])->toHaveCount(1)
        ->and($result['rows'][0]['name'])->toBe('Clara');
});

it('filters rows server-side', function (): void {
    $result = tableBuilder()
        ->request(Request::create('/users', 'GET', [
            'filter' => [
                'status' => 'active',
                'created_at' => [
                    'from' => '2026-05-02',
                    'to' => '2026-05-03',
                ],
            ],
        ]))
        ->result()
        ->toArray();

    expect($result['rows'])->toHaveCount(1)
        ->and($result['rows'][0]['name'])->toBe('Clara');
});

it('paginates rows', function (): void {
    $result = tableBuilder()
        ->request(Request::create('/users', 'GET', [
            'page' => 2,
            'per_page' => 1,
            'sort' => 'name',
        ]))
        ->result()
        ->toArray();

    expect($result['rows'])->toHaveCount(1)
        ->and($result['rows'][0]['name'])->toBe('Berta')
        ->and($result['pagination']['page'])->toBe(2)
        ->and($result['pagination']['perPage'])->toBe(1)
        ->and($result['pagination']['total'])->toBe(3)
        ->and($result['pagination']['lastPage'])->toBe(3);
});

it('validates allowed filter keys', function (): void {
    expect(fn () => tableBuilder()
        ->request(Request::create('/users', 'GET', [
            'filter' => [
                'secret' => 'blocked',
            ],
        ]))
        ->result())
        ->toThrow(InvalidArgumentException::class);
});

it('returns row and bulk action metadata', function (): void {
    $result = tableBuilder()
        ->request(Request::create('/users', 'GET'))
        ->result()
        ->toArray();

    expect($result['actions'])->toHaveCount(2)
        ->and($result['bulkActions'])->toHaveCount(1)
        ->and($result['bulkActions'][0]['type'])->toBe('bulk-delete');
});

it('caps requested page size while preserving a host configured larger default', function (): void {
    $request = Request::create('/users', 'GET', ['per_page' => 500]);

    expect(tableBuilder()->request($request)->result()->toArray()['pagination']['perPage'])->toBe(100)
        ->and(tableBuilder()->perPage(150)->request($request)->result()->toArray()['pagination']['perPage'])->toBe(150);
});

it('uses case insensitive search operators for postgres builders', function (): void {
    $user = new FakeUser;
    $user->setConnection('pgsql');
    $global = new GlobalSearchFilter(['first_name']);
    expect($global->apply($user->newQuery(), 'Anna')->toSql())->toContain('ilike')
        ->and(TextFilter::make('first_name')->applyToBuilder($user->newQuery(), 'Anna')->toSql())->toContain('ilike');
});

it('shows all filtered rows only inside the server page size cap', function (): void {
    $items = collect(range(1, 121))->map(fn (int $id): array => ['id' => $id, 'name' => $id > 100 ? 'Other' : 'Match']);
    $table = Table::make()->query($items)->columns([TextColumn::make('name')->searchable()]);

    $default = $table->request(Request::create('/users'))->result()->toArray();
    expect($default['rows'])->toHaveCount(10)
        ->and($default['pagination']['perPage'])->toBe(10)
        ->and($default['pagination']['canShowAll'])->toBeFalse();

    $tooMany = $table->request(Request::create('/users', 'GET', ['per_page' => 'all', 'page' => 3]))->result()->toArray();
    expect($tooMany['rows'])->toHaveCount(10)
        ->and($tooMany['pagination'])->toMatchArray(['page' => 1, 'showAll' => false, 'canShowAll' => false]);

    $all = $table->request(Request::create('/users', 'GET', ['per_page' => 'all', 'page' => 3, 'search' => 'Match']))->result()->toArray();
    expect($all['rows'])->toHaveCount(100)
        ->and($all['pagination'])->toMatchArray(['page' => 1, 'perPage' => 100, 'lastPage' => 1, 'total' => 100, 'from' => 1, 'to' => 100, 'showAll' => true, 'canShowAll' => true]);

    $empty = $table->request(Request::create('/users', 'GET', ['per_page' => 'all', 'search' => 'Missing']))->result()->toArray();
    expect($empty['rows'])->toBeEmpty()
        ->and($empty['pagination'])->toMatchArray(['page' => 1, 'perPage' => 1, 'lastPage' => 1, 'total' => 0, 'from' => null, 'to' => null, 'showAll' => true]);
});

it('supports all filtered database rows only for opted-in query adapter callers', function (): void {
    if (! corePanelTestbenchDatabaseAvailable()) {
        $this->markTestSkipped('pdo_sqlite is not available.');
    }
    $this->migrateScaffoldDatabase();
    $entries = collect(range(1, 105))->map(fn (int $id): array => [
        'id' => (string) Str::uuid(),
        'first_name' => $id > 100 ? 'Other' : 'Match',
        'last_name' => 'User',
        'email' => "all-{$id}@example.test",
        'password' => 'unused',
    ]);
    FakeUser::query()->insert($entries->all());
    $request = Request::create('/users', 'GET', ['per_page' => 'all', 'page' => 3]);
    $query = FakeUser::query()->where('first_name', 'Match');
    $all = (new QueryBuilderAdapter)->perPage(10)->paginate(clone $query, $request, allowAll: true);
    expect($all->count())->toBe(100)->and($all->currentPage())->toBe(1)->and($all->lastPage())->toBe(1);
    $normal = (new QueryBuilderAdapter)->perPage(10)->paginate(clone $query, $request);
    expect($normal->perPage())->toBeLessThanOrEqual(100);
    $table = Table::make()->query(clone $query)->columns([TextColumn::make('first_name')->searchable()]);
    $result = $table->request($request)->result()->toArray();
    expect($result['rows'])->toHaveCount(100)->and($result['pagination']['showAll'])->toBeTrue();

    $tooMany = (new QueryBuilderAdapter)->perPage(10)->paginate(FakeUser::query(), $request, allowAll: true);
    expect($tooMany->count())->toBe(10)->and($tooMany->lastPage())->toBeGreaterThan(1);

    $customCap = (new QueryBuilderAdapter)->perPage(10, 25)->paginate(clone $query, $request, allowAll: true);
    expect($customCap->count())->toBe(10)->and($customCap->total())->toBe(100);

    $largeTable = Table::make()->query(FakeUser::query())->columns([TextColumn::make('first_name')]);
    $large = $largeTable->request($request)->result()->toArray();
    expect($large['rows'])->toHaveCount(10)
        ->and($large['pagination'])->toMatchArray(['page' => 1, 'showAll' => false, 'canShowAll' => false]);
});
