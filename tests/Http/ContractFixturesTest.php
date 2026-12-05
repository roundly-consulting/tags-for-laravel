<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;
use RoundlyConsulting\Tags\Exceptions\TagsException;
use RoundlyConsulting\Tags\Facades\Tags;
use RoundlyConsulting\Tags\Support\TagAttributes;
use RoundlyConsulting\Tags\Support\TagName;
use RoundlyConsulting\Tags\Support\TagSlugs;
use RoundlyConsulting\Tags\Tests\Fixtures\Models\Article;
use RoundlyConsulting\Tags\Tests\Fixtures\Models\Team;

/*
 * The contract fixtures the Rust twin (tags-for-rust-laravel) copies byte-identical: the three
 * tables' SQLite schema, the name / slug / attribute normalisation over edge inputs, and the JSON
 * API's wire over a fixed scenario (catalog, tree, tagging, merge, errors). Run with
 * TAGS_WRITE_CONTRACT=1 to rewrite them. Only the default key types on SQLite produce them.
 */

function tagsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('TAGS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function tagsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/**
 * The outcome of a normaliser: its value, or the error code it throws.
 *
 * @return array{value: mixed}|array{error: string}
 */
function tagsOutcome(Closure $run): array
{
    try {
        return ['value' => $run()];
    } catch (TagsException $exception) {
        return ['error' => $exception->errorCode()];
    }
}

beforeEach(function (): void {
    $defaults = KeyType::fromConfig('tags.key_type') === KeyType::BigInt
        && KeyType::fromConfig('tags.primary_key_type') === KeyType::BigInt;

    if (Schema::getConnection()->getDriverName() !== 'sqlite' || ! $defaults) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['tags', 'taggables', 'tag_locks'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    tagsContract('schema.sqlite.json', tagsContractJson($tables));
});

it('matches the names contract fixture', function (): void {
    $names = [
        'Rock', '  Rock  ', "Rock\u{200B}n\u{00AD}Roll", "a\tb\nc", "a\u{0007}b", 'C++', 'C#', 'R&B', '@home',
        'Žáner hudby', 'Straße', 'Öl & Äpfel', 'Ελληνικά', 'Москва', '日本語', '   ', '', str_repeat('x', 64),
        str_repeat('x', 65), 'rock & roll', 'a--b', 'emoji 🎸 tag', 'İstanbul', 'Ærøskøbing', '-._~', "\u{00A0}nbsp\u{00A0}",
        'Ünïcödé', '100%', 'snake_case', 'dot.ted', "\u{FEFF}bom",
    ];

    $rows = [];

    foreach ($names as $name) {
        $normalised = tagsOutcome(static fn (): string => TagName::normalize($name));
        $rows[] = [
            'input' => $name,
            'normalized' => $normalised,
            'slugs' => [
                'en' => TagSlugs::slugify($name, 'en'),
                'sk' => TagSlugs::slugify($name, 'sk'),
                'de' => TagSlugs::slugify($name, 'de'),
            ],
            'map' => tagsOutcome(static fn (): array => TagName::map($name)),
        ];
    }

    $maps = [
        ['en' => 'Jazz', 'sk' => 'Džez'],
        ['sk' => 'Hudba', 'en' => 'Music'],
        ['en' => '  ', 'sk' => 'Len SK'],
        ['en' => 'Ok', 'fr' => 'Non'],
        ['en' => '+++'],
        ['en' => ''],
    ];

    $colors = ['#ABCDEF', '#abcdef', 'abcdef', '#abc', '#12345g', 'red', "#abcdef\n"];
    $icons = ['star', 'fa-solid', 'fa star', '<b>', str_repeat('i', 64), str_repeat('i', 65), "tab\t", '🎸', '', 'quo"te'];
    $descriptions = ['Plain', '<b>bold</b>', 'a < b', "line\nbreak\ttab", "bell\u{0007}", '<!-- c -->', '<?php', '   ', str_repeat('d', 501)];
    $slugs = [['en' => 'rock'], ['en' => 'Rock'], ['en' => 'rock-n-roll'], ['en' => 'rock--roll'], ['en' => ''], ['sk' => 'zaner'], ['xx' => 'nope'], 'plain'];

    tagsContract('names.json', tagsContractJson([
        'names' => $rows,
        'maps' => array_map(static fn (array $map): array => ['input' => $map, 'map' => tagsOutcome(static fn (): array => TagName::map($map))], $maps),
        'colors' => array_map(static fn (string $color): array => ['input' => $color, 'color' => tagsOutcome(static fn (): ?string => TagAttributes::color($color))], $colors),
        'icons' => array_map(static fn (string $icon): array => ['input' => $icon, 'icon' => tagsOutcome(static fn (): ?string => TagAttributes::icon($icon))], $icons),
        'descriptions' => array_map(static fn (string $text): array => ['input' => $text, 'description' => tagsOutcome(static fn (): array => TagAttributes::description($text))], $descriptions),
        'slugs' => array_map(static fn (array|string $slug): array => ['input' => $slug, 'slug' => tagsOutcome(static fn (): array => TagAttributes::slug($slug))], $slugs),
    ]));
});

it('matches the api contract fixture', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-01-02 03:04:05'));
    defineTagGates();
    Tags::define('genre')->hierarchical()->single()->label(['en' => 'Genre', 'sk' => 'Žáner']);
    Tags::define('label')->max(5)->freeForm();
    apiUser(admin: true);
    $team = Team::query()->create(['name' => 'Acme']);
    $article = Article::query()->create(['title' => 'First']);

    $music = Tags::type('genre')->make(['en' => 'Music', 'sk' => 'Hudba'])->create();
    $jazz = Tags::type('genre')->make('Jazz')->under($music)->color('#AA00FF')->icon('sax')->create();
    $rock = Tags::type('genre')->make(['en' => 'Rock'])->under($music)->create();
    $base = (int) $music->getKey();

    $steps = [];
    $record = function (string $label, string $method, string $uri, array $body = []) use (&$steps): mixed {
        $response = $this->json($method, $uri, $body);
        $steps[] = ['step' => $label, 'method' => $method, 'status' => $response->status(), 'body' => $response->json()];

        return $response->json();
    };

    $record('types', 'GET', '/api/tag-types');
    $record('type', 'GET', '/api/tag-types/genre');
    $record('type missing', 'GET', '/api/tag-types/nope');
    $record('index', 'GET', '/api/tags/genre');
    $record('index sorted', 'GET', '/api/tags/genre?sort=-name&per_page=2');
    $record('index filtered', 'GET', '/api/tags/genre?filter[parent]='.$base.'&include=translations');
    $record('tree', 'GET', '/api/tags/genre?tree=1');
    $record('show by slug', 'GET', '/api/tags/genre/jazz');
    $record('show by key', 'GET', '/api/tags/genre/'.$rock->getKey().'?include=ancestors');
    $record('show missing', 'GET', '/api/tags/genre/nope');
    $created = $record('store', 'POST', '/api/tags/genre', [
        'name' => ['en' => 'Bebop', 'sk' => 'Bibap'],
        'description' => ['en' => 'Fast.'],
        'parent' => (string) $jazz->getKey(),
        'color' => '#00FF00',
    ]);
    $bebop = $created['data']['id'] ?? null;
    $record('store duplicate', 'POST', '/api/tags/genre', ['name' => ['en' => 'Jazz']]);
    $record('store bad color', 'POST', '/api/tags/genre', ['name' => ['en' => 'Ok'], 'color' => 'red']);
    $record('store too deep parent missing', 'POST', '/api/tags/genre', ['name' => ['en' => 'Deep'], 'parent' => '999999']);
    $record('update', 'PATCH', '/api/tags/genre/'.$bebop, ['name' => ['en' => 'Hard bop'], 'color' => null]);
    $record('move', 'POST', '/api/tags/genre/'.$bebop.'/move', ['parent' => null]);
    $record('move cycle', 'POST', '/api/tags/genre/music/move', ['parent' => (string) $jazz->getKey()]);
    $record('reorder', 'POST', '/api/tags/genre/reorder', ['parent' => null, 'order' => [(string) $bebop, (string) $base]]);
    $record('delete with children', 'DELETE', '/api/tags/genre/music');
    $record('delete reparent', 'DELETE', '/api/tags/genre/music?children=reparent');
    $record('restore', 'POST', '/api/tags/genre/music/restore');

    $article->attachTags(['Salt', 'Pepper', 'Salt & pepper'], 'label');
    $local = Tags::type('label')->within($team)->make('Local')->create();
    $record('suggest', 'GET', '/api/tags/label/suggest?q=sal');
    $record('popular', 'GET', '/api/tags/label/popular?limit=2');
    $record('scoped index', 'GET', '/api/tags/label?scope=team:'.$team->getKey());
    $record('scoped only', 'GET', '/api/tags/label?scope=team:'.$team->getKey().'&scope_only=1');

    $salt = Tags::type('label')->find('salt');
    $pepper = Tags::type('label')->find('pepper');
    $merge = Tags::type('label')->merge($salt, $pepper);
    $steps[] = ['step' => 'merge', 'merge' => [
        'into' => $merge->into->slug,
        'moved' => $merge->moved,
        'deduplicated' => $merge->deduplicated,
        'from_trashed' => $merge->from->trashed(),
    ], 'tags' => $article->fresh()?->tagsOf('label')->map(static fn ($tag): string => (string) $tag->slug)->all()];
    $record('popular after merge', 'GET', '/api/tags/label/popular');
    $record('local tag', 'GET', '/api/tags/label/'.$local->getKey().'?scope=team:'.$team->getKey());

    tagsContract('api.json', tagsContractJson([
        'base' => ['tag' => 1, 'team' => 1],
        'steps' => tagsNormaliseIds($steps, $base, (int) $team->getKey()),
    ]));
});

/**
 * Tag keys relative to the scenario's first tag, team keys relative to its team.
 *
 * @param  array<mixed>  $value
 * @return array<mixed>
 */
function tagsNormaliseIds(array $value, int $tagBase, int $teamBase, bool $scope = false): array
{
    foreach ($value as $key => $item) {
        if (is_array($item)) {
            $value[$key] = tagsNormaliseIds($item, $tagBase, $teamBase, $key === 'scope');
        } elseif (in_array($key, ['id', 'parent_id'], true) && is_int($item)) {
            $value[$key] = $item - ($scope ? $teamBase : $tagBase) + 1;
        }
    }

    return $value;
}
