<?php

declare(strict_types=1);

namespace Zing\LaravelScout\OpenSearch\Engines;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Laravel\Scout\Builder;
use Laravel\Scout\Contracts\UpdatesIndexSettings;
use Laravel\Scout\Engines\Engine;
use Laravel\Scout\Jobs\RemoveableScoutCollection;
use OpenSearch\Client;

/**
 * @mixin \OpenSearch\Client
 */
class OpenSearchEngine extends Engine implements UpdatesIndexSettings
{
    /**
     * Create a new engine instance.
     */
    public function __construct(
        protected Client $client,
        protected bool $softDelete = false
    ) {
    }

    /**
     * Update the given model in the index.
     *
     * @param \Illuminate\Database\Eloquent\Collection<int, covariant \Illuminate\Database\Eloquent\Model> $models
     */
    public function update($models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        /** @var \Illuminate\Database\Eloquent\Model $model First model for search index */
        $model = $models->first();
        $index = $model->indexableAs();

        if ($this->usesSoftDelete($model) && $this->softDelete) {
            $models->each->pushSoftDeleteMetadata();
        }

        $objects = $models->map(static function ($model): array {
            /** @var array<string, mixed> $searchableData */
            $searchableData = $model->toSearchableArray();
            if (empty($searchableData)) {
                return [];
            }

            /** @var array<string, mixed> $scoutMetadata */
            $scoutMetadata = $model->scoutMetadata();

            /** @var string $scoutKeyName */
            $scoutKeyName = $model->getScoutKeyName();

            /** @var int|string $scoutKey */
            $scoutKey = $model->getScoutKey();

            return array_merge($searchableData, $scoutMetadata, [
                $scoutKeyName => $scoutKey,
            ]);
        })
            ->filter()
            ->values()
            ->all();

        if ($objects !== []) {
            $data = [];
            foreach ($objects as $object) {
                $data[] = [
                    'index' => [
                        '_index' => $index,
                        '_id' => $object[$model->getScoutKeyName()],
                    ],
                ];
                $data[] = $object;
            }

            $this->client->bulk([
                'index' => $index,
                'body' => $data,
            ]);
        }
    }

    /**
     * Remove the given model from the index.
     *
     * @param \Illuminate\Database\Eloquent\Collection<int, covariant \Illuminate\Database\Eloquent\Model> $models
     */
    public function delete($models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        $model = $models->first();
        $index = $model->indexableAs();

        $keys = $models instanceof RemoveableScoutCollection
            ? $models->pluck($model->getScoutKeyName())
            : $models->map->getScoutKey();

        $data = $keys->map(static fn ($object): array => [
            'delete' => [
                '_index' => $index,
                '_id' => $object,
            ],
        ])->all();

        $this->client->bulk([
            'index' => $index,
            'body' => $data,
        ]);
    }

    /**
     * Perform the given search on the engine.
     *
     * @param \Laravel\Scout\Builder<covariant \Illuminate\Database\Eloquent\Model> $builder
     */
    public function search(Builder $builder): mixed
    {
        return $this->performSearch($builder, $this->buildSearchOptions($builder, $builder->limit));
    }

    /**
     * Perform the given search on the engine.
     *
     * @param \Laravel\Scout\Builder<covariant \Illuminate\Database\Eloquent\Model> $builder
     * @param int $perPage
     * @param int $page
     */
    public function paginate(Builder $builder, $perPage, $page): mixed
    {
        return $this->performSearch($builder, $this->buildSearchOptions(
            $builder,
            $perPage,
            $perPage * ($page - 1)
        ));
    }

    /**
     * Build the options for a search request.
     *
     * @param \Laravel\Scout\Builder<covariant \Illuminate\Database\Eloquent\Model> $builder
     *
     * @return array<string, mixed>
     */
    protected function buildSearchOptions(Builder $builder, ?int $size = null, ?int $from = null): array
    {
        $options = [
            'query' => $this->buildQuery($builder),
        ];

        $sort = $this->buildSort($builder);

        if ($sort !== []) {
            $options['sort'] = $sort;
        }

        if ($size !== null) {
            $options['size'] = $size;
        }

        if ($from !== null) {
            $options['from'] = $from;
        }

        return $options;
    }

    /**
     * Perform the given search on the engine.
     *
     * @param \Laravel\Scout\Builder<covariant \Illuminate\Database\Eloquent\Model> $builder
     * @param array<string, mixed> $options
     */
    protected function performSearch(Builder $builder, array $options = []): mixed
    {
        $index = $builder->index ?: $builder->model->searchableAs();
        if (property_exists($builder, 'options')) {
            $options = array_merge($builder->options, $options);
        }

        if ($builder->callback instanceof \Closure) {
            $result = \call_user_func($builder->callback, $this->client, $builder->query, $options);

            return Arr::isAssoc($result['hits'] ?? []) ? $result['hits'] : $result;
        }

        $result = $this->client->search([
            'index' => $index,
            'body' => $options,
        ]);

        return $result['hits'] ?? null;
    }

    /**
     * @param \Laravel\Scout\Builder<covariant \Illuminate\Database\Eloquent\Model> $builder
     *
     * @return array<string, mixed>
     */
    protected function buildQuery(Builder $builder): array
    {
        $query = $builder->query;

        /** @var \Illuminate\Support\Collection<int, array{query_string?: array{query: string, term?: array<string, mixed>}}> $must */
        $must = collect();

        if (filled($query)) {
            $must->push([
                'query_string' => [
                    'query' => $query,
                ],
            ]);
        }

        $must = $must->merge(collect($builder->wheres)
            ->map(fn ($value, $key): array => $this->parseWhereFilter($value, $key))
            ->values())->values();

        if (property_exists($builder, 'whereIns')) {
            $must = $must->merge(collect($builder->whereIns)->map(fn ($values, $key): array => [
                'terms' => [
                    $key => $this->normalizeValue($values),
                ],
            ])->values())->values();
        }

        $mustNot = collect();
        if (property_exists($builder, 'whereNotIns')) {
            $mustNot = $mustNot->merge(collect($builder->whereNotIns)->map(fn ($values, $key): array => [
                'terms' => [
                    $key => $this->normalizeValue($values),
                ],
            ])->values())->values();
        }

        if ($must->isEmpty() && $mustNot->isEmpty()) {
            return [
                'match_all' => new \stdClass(),
            ];
        }

        return [
            'bool' => [
                'must' => $must->all(),
                'must_not' => $mustNot->all(),
            ],
        ];
    }

    /**
     * @param \Laravel\Scout\Builder<covariant \Illuminate\Database\Eloquent\Model> $builder
     *
     * @return array<array<array{order: mixed}>>
     */
    protected function buildSort(Builder $builder): array
    {
        return collect($builder->orders)
            ->map(static fn ($order): array => [
                $order['column'] => [
                    'order' => $order['direction'],
                ],
            ])->all();
    }

    /**
     * @param mixed $value
     * @param string $key
     *
     * @return array<string, array<string, mixed>>
     */
    protected function parseWhereFilter($value, $key): array
    {
        $operator = '=';
        if (is_numeric($key) && \is_array($value) && \count($value) === 3) {
            $key = $value['field'];
            $operator = $value['operator'];
            $value = $value['value'];
        }

        $value = $this->normalizeValue($value);

        if ($value === null) {
            return [
                'bool' => [
                    $operator === '=' ? 'must_not' : 'must' => [
                        'exists' => [
                            'field' => $key,
                        ],
                    ],
                ],
            ];
        }

        return match ($operator) {
            '=' => $this->parseEqualFilter($key, $value),
            '!=' => $this->parseNotEqualFilter($key, $value),
            '<', '>', '<=', '>=' => $this->parseRangeFilter($key, $operator, $value),
            default => throw new \InvalidArgumentException(\sprintf('Unsupported operator [%s].', $operator)),
        };
    }

    /**
     * @param string $field
     * @param mixed $value
     *
     * @return array<string, array<string, mixed>>
     */
    protected function parseEqualFilter($field, $value = null): array
    {
        if ($value === null) {
            return [
                'exists' => [
                    'field' => $field,
                ],
            ];
        }

        return [
            'term' => [
                $field => $value,
            ],
        ];
    }

    /**
     * @param string $field
     * @param mixed $value
     *
     * @return array<string, array<string, mixed>>
     */
    protected function parseNotEqualFilter($field, $value = null): array
    {
        return [
            'bool' => [
                'must_not' => $this->parseEqualFilter($field, $value),
            ],
        ];
    }

    /**
     * @param string $field
     * @param string $operator
     * @param mixed $value
     *
     * @return array<string, array<string, mixed>>
     */
    protected function parseRangeFilter($field, $operator, $value = null): array
    {
        $operator = match ($operator) {
            '<' => 'lt',
            '>' => 'gt',
            '<=' => 'lte',
            '>=' => 'gte',
            default => throw new \InvalidArgumentException(\sprintf('Unsupported operator [%s].', $operator)),
        };

        return [
            'range' => [
                $field => [
                    $operator => $value,
                ],
            ],
        ];
    }

    /**
     * Normalize a value for an OpenSearch query.
     */
    protected function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if (\is_array($value)) {
            return array_map($this->normalizeValue(...), $value);
        }

        return $value;
    }

    /**
     * Pluck and return the primary keys of the given results.
     *
     * @param array{hits: mixed[]|null}|null $results
     *
     * @return \Illuminate\Support\Collection<int, int|string>
     */
    public function mapIds($results): Collection
    {
        if ($results === null) {
            return collect();
        }

        return collect($results['hits'])->pluck('_id')->values();
    }

    /**
     * Map the given results to instances of the given model.
     *
     * @param \Laravel\Scout\Builder<covariant \Illuminate\Database\Eloquent\Model> $builder
     * @param array{hits: mixed[]|null}|null $results
     * @param \Illuminate\Database\Eloquent\Model $model
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, \Illuminate\Database\Eloquent\Model>
     */
    public function map(Builder $builder, $results, $model): mixed
    {
        if ($results === null) {
            return $model->newCollection();
        }

        if (! isset($results['hits'])) {
            return $model->newCollection();
        }

        if ($results['hits'] === []) {
            return $model->newCollection();
        }

        $objectIds = collect($results['hits'])->pluck('_id')->values()->all();

        $objectIdPositions = array_flip($objectIds);

        return $model->getScoutModelsByIds($builder, $objectIds)
            ->filter(static fn ($model): bool => \in_array($model->getScoutKey(), $objectIds, false))
            ->map(static function ($model) use ($results, $objectIdPositions) {
                $result = $results['hits'][$objectIdPositions[$model->getScoutKey()]] ?? [];

                foreach ($result as $key => $value) {
                    if (str_starts_with($key, '_')) {
                        $model->withScoutMetadata($key, $value);
                    }
                }

                return $model;
            })
            ->sortBy(static fn ($model): int => $objectIdPositions[$model->getScoutKey()])->values();
    }

    /**
     * Map the given results to instances of the given model via a lazy collection.
     *
     * @param \Laravel\Scout\Builder<covariant \Illuminate\Database\Eloquent\Model> $builder
     * @param array{hits: mixed[]|null}|null $results
     * @param \Illuminate\Database\Eloquent\Model $model
     *
     * @return \Illuminate\Support\LazyCollection<int, \Illuminate\Database\Eloquent\Model>
     */
    public function lazyMap(Builder $builder, $results, $model): LazyCollection
    {
        if ($results === null) {
            return LazyCollection::make($model->newCollection());
        }

        if (! isset($results['hits'])) {
            return LazyCollection::make($model->newCollection());
        }

        if ($results['hits'] === []) {
            return LazyCollection::make($model->newCollection());
        }

        $objectIds = collect($results['hits'])->pluck('_id')->values()->all();
        $objectIdPositions = array_flip($objectIds);

        return $model->queryScoutModelsByIds($builder, $objectIds)
            ->cursor()
            ->filter(static fn ($model): bool => \in_array($model->getScoutKey(), $objectIds, false))
            ->map(static function ($model) use ($results, $objectIdPositions) {
                $result = $results['hits'][$objectIdPositions[$model->getScoutKey()]] ?? [];

                foreach ($result as $key => $value) {
                    if (str_starts_with($key, '_')) {
                        $model->withScoutMetadata($key, $value);
                    }
                }

                return $model;
            })
            ->sortBy(static fn ($model): int => $objectIdPositions[$model->getScoutKey()])->values();
    }

    /**
     * Get the total count from a raw result returned by the engine.
     *
     * @param mixed $results
     */
    public function getTotalCount($results): int
    {
        return $results['total']['value'] ?? 0;
    }

    /**
     * Flush all of the model's records from the engine.
     *
     * @param \Illuminate\Database\Eloquent\Model $model
     */
    public function flush($model): void
    {
        $this->client->deleteByQuery([
            'index' => $model->indexableAs(),
            'body' => [
                'query' => [
                    'match_all' => new \stdClass(),
                ],
            ],
        ]);
    }

    /**
     * Create a search index.
     *
     * @param string $name
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function createIndex($name, array $options = []): array
    {
        try {
            return $this->client->indices()
                ->create([
                    'index' => $name,
                    'body' => $options,
                ]);
        } catch (\Throwable $throwable) {
            if (! $this->isIndexAlreadyExistsException($throwable)) {
                throw $throwable;
            }

            return [];
        }
    }

    /**
     * Determine if the given exception means the index already exists.
     */
    protected function isIndexAlreadyExistsException(\Throwable $throwable): bool
    {
        return str_contains($throwable->getMessage(), 'resource_already_exists_exception')
            || str_contains($throwable->getMessage(), 'index_already_exists_exception');
    }

    /**
     * Update the index settings for the given index.
     *
     * @param array<string, mixed> $settings
     */
    public function updateIndexSettings(string $name, array $settings = []): void
    {
        $indexSettings = array_merge(
            Arr::except($settings, ['settings', 'mappings']),
            (array) ($settings['settings'] ?? [])
        );

        if ($indexSettings !== []) {
            $this->client->indices()->putSettings([
                'index' => $name,
                'body' => [
                    'index' => $indexSettings,
                ],
            ]);
        }

        if (isset($settings['mappings']) && $settings['mappings'] !== []) {
            $this->client->indices()->putMapping([
                'index' => $name,
                'body' => $settings['mappings'],
            ]);
        }
    }

    /**
     * Configure the soft delete filter within the given settings.
     *
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    public function configureSoftDeleteFilter(array $settings = []): array
    {
        $settings['mappings']['properties']['__soft_deleted'] ??= [
            'type' => 'integer',
        ];

        return $settings;
    }

    /**
     * Delete a search index.
     *
     * @param string $name
     *
     * @return array<string, mixed>
     */
    public function deleteIndex($name): array
    {
        return $this->client->indices()
            ->delete([
                'index' => $name,
            ]);
    }

    /**
     * Delete all search indexes.
     *
     * @return array<string, mixed>
     */
    public function deleteAllIndexes(): array
    {
        $prefix = (string) config('scout.prefix', '');

        $indexes = collect($this->client->cat()->indices([
            'format' => 'json',
            'h' => 'index',
        ]))
            ->pluck('index')
            ->filter(static fn ($index): bool => \is_string($index) && str_starts_with($index, $prefix))
            ->values()
            ->all();

        if ($indexes === []) {
            return [];
        }

        return $this->client->indices()->delete([
            'index' => implode(',', $indexes),
        ]);
    }

    /**
     * Determine if the given model uses soft deletes.
     */
    protected function usesSoftDelete(Model $model): bool
    {
        return \in_array(SoftDeletes::class, class_uses_recursive($model), true);
    }

    /**
     * Dynamically call the OpenSearch client instance.
     *
     * @param array<int, mixed> $parameters
     *
     * @return mixed
     */
    public function __call(string $method, array $parameters)
    {
        return $this->client->{$method}(...$parameters);
    }
}
