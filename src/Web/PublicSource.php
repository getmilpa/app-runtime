<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Web;

use Milpa\AppRuntime\Entity\EntityName;
use Milpa\AppRuntime\Entity\EntityNameIsAmbiguous;
use Milpa\Data\EntityInterface;
use Milpa\Data\PagesResults;
use Milpa\Data\RepositoryInterface;

/**
 * A declared screen BOUND to an entity: the runtime fills its rows on every request, and only with what
 * that entity already declared public (greenhouse decisions/0462).
 *
 * The binding is `{entity: <name>, columns: [<field>, …], limit?: <1..200>}`, the entity named by its short
 * name (`Post`), its plugin and name (`Blog/Post`), or its class — see {@see EntityName}. Three things make it safe
 * to hand to an agent, and none of them is the agent's to write:
 *
 * - **Only a public entity.** The entity must declare `PUBLIC_WHEN` — the same constant its generated
 *   controller reads. An entity with no declared visibility cannot be bound at all: `screen:declare`
 *   sits at the anonymous-read ceiling, and a binding that could read private rows would raise it.
 * - **Only through that visibility.** The criteria is `[PUBLIC_WHEN => true]`, fixed here. There is no
 *   filter input, so there is no filter to get wrong.
 * - **Only the named columns.** Each row is projected to the declared columns, each checked against the
 *   entity's constructor when declared — a column that is not a field is refused, never served empty.
 *
 * Everything that cannot be satisfied throws {@see InvalidScreenTree} with the failing path, so a
 * declaration is refused by name and a served page answers 422 — never a table of invented or leaked rows.
 */
final class PublicSource
{
    /** The rows a bound screen serves when the declaration names no limit. */
    public const DEFAULT_LIMIT = 50;

    /** The most rows a bound screen may serve — the page is a window, not an export. */
    public const MAX_LIMIT = 200;

    /**
     * The class an entity name stands for — the house's one resolver, {@see EntityName} (greenhouse
     * decisions/0471, 0472); an ambiguous short name is refused here by path.
     */
    public static function resolve(string $name): string
    {
        try {
            return EntityName::resolve($name);
        } catch (EntityNameIsAmbiguous $ambiguous) {
            throw new InvalidScreenTree('source.entity', $ambiguous->getMessage());
        }
    }

    /**
     * The binding, checked and normalised — or {@see InvalidScreenTree} naming what is wrong.
     *
     * Two shapes (greenhouse decisions/0478): `{entity, columns, limit?}` reads the public ROWS; `{entity,
     * count: true}` reads HOW MANY public rows there are. A count inherits the whole boundary of 0462: only
     * what the entity declared public is counted — counting drafts would tell a stranger they exist.
     *
     * @return array{entity: class-string<EntityInterface>, columns: list<string>, limit: int}|array{entity: class-string<EntityInterface>, count: true}
     */
    public static function validate(mixed $source): array
    {
        if (! \is_array($source) || array_is_list($source)) {
            throw new InvalidScreenTree('source', 'source must be an object: {entity, columns}');
        }
        $entity = $source['entity'] ?? null;
        if (! \is_string($entity) || trim($entity) === '') {
            throw new InvalidScreenTree('source.entity', 'source.entity must name the entity class');
        }
        $entity = self::resolve($entity);
        if (! class_exists($entity) || ! is_subclass_of($entity, EntityInterface::class)) {
            throw new InvalidScreenTree('source.entity', "{$entity} is not an entity this app can load");
        }
        $publicWhen = self::publicWhen($entity);
        if ($publicWhen === null) {
            throw new InvalidScreenTree(
                'source.entity',
                "{$entity} declares no PUBLIC_WHEN, so nothing about it is public; declare it with make:crud --public-when=<bool field>",
            );
        }

        if (\array_key_exists('count', $source)) {
            if ($source['count'] !== true) {
                throw new InvalidScreenTree('source.count', 'source.count is true, or absent for a binding of rows');
            }
            foreach (['columns', 'limit'] as $rowsOnly) {
                if (\array_key_exists($rowsOnly, $source)) {
                    throw new InvalidScreenTree("source.{$rowsOnly}", "a count reads no {$rowsOnly}: it is how many public rows there are");
                }
            }

            return ['entity' => $entity, 'count' => true];
        }

        $fields = self::fields($entity);
        $columns = $source['columns'] ?? null;
        if (! \is_array($columns) || $columns === [] || ! array_is_list($columns)) {
            throw new InvalidScreenTree('source.columns', 'source.columns must list the fields to show, e.g. ["<field>"]');
        }
        $named = [];
        foreach ($columns as $i => $column) {
            if (! \is_string($column) || ! \in_array($column, $fields, true)) {
                throw new InvalidScreenTree(
                    "source.columns.{$i}",
                    'not a field of ' . $entity . '; its fields are: ' . implode(', ', $fields),
                );
            }
            $named[] = $column;
        }

        $limit = $source['limit'] ?? self::DEFAULT_LIMIT;
        if (! \is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidScreenTree('source.limit', 'source.limit is a whole number from 1 to ' . self::MAX_LIMIT);
        }

        return ['entity' => $entity, 'columns' => array_values(array_unique($named)), 'limit' => $limit];
    }

    /**
     * The public rows of the bound entity, projected to the declared columns.
     *
     * @param \Closure(string): ?object $service resolves a container service by id, or null when absent
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(mixed $source, \Closure $service): array
    {
        $binding = self::validate($source);
        if (isset($binding['count'])) {
            throw new InvalidScreenTree('source.count', 'a count binding fills a value, not rows');
        }
        $repository = self::repository($binding['entity'], $service);

        $criteria = [(string) self::publicWhen($binding['entity']) => true];
        $entities = $repository instanceof PagesResults
            ? $repository->page($criteria, $binding['limit'])
            : \array_slice($repository->query($criteria), 0, $binding['limit']);

        $rows = [];
        foreach ($entities as $entity) {
            $row = $entity->toArray();
            $rows[] = array_combine(
                $binding['columns'],
                array_map(static fn (string $column): mixed => $row[$column] ?? null, $binding['columns']),
            );
        }

        return $rows;
    }

    /**
     * How many rows of the bound entity are public, read now (greenhouse decisions/0478). The repository
     * contract has no count, so the public query is counted; never a number the house did not read.
     *
     * @param \Closure(string): ?object $service resolves a container service by id, or null when absent
     */
    public static function count(mixed $source, \Closure $service): int
    {
        $binding = self::validate($source);
        if (! isset($binding['count'])) {
            throw new InvalidScreenTree('source.count', 'a binding of rows fills rows, not a value');
        }

        return \count(self::repository($binding['entity'], $service)->query([(string) self::publicWhen($binding['entity']) => true]));
    }

    /**
     * @param \Closure(string): ?object $service
     *
     * @return RepositoryInterface<EntityInterface>
     */
    private static function repository(string $entity, \Closure $service): RepositoryInterface
    {
        $id = $entity . 'Repository';
        $repository = $service($id);
        if (! $repository instanceof RepositoryInterface) {
            throw new InvalidScreenTree('source.entity', "no repository is registered as {$id}; is the plugin that owns it enabled?");
        }

        return $repository;
    }

    /** The declared visibility field, or null when the entity declares none (or declares it badly). */
    private static function publicWhen(string $entity): ?string
    {
        $constant = $entity . '::PUBLIC_WHEN';
        if (! \defined($constant)) {
            return null;
        }
        $field = \constant($constant);

        return \is_string($field) && $field !== '' ? $field : null;
    }

    /**
     * The entity's fields, read from its constructor — the shape `make` writes and `fromArray()` fills.
     *
     * @param class-string<EntityInterface> $entity
     *
     * @return list<string>
     */
    private static function fields(string $entity): array
    {
        $constructor = (new \ReflectionClass($entity))->getConstructor();

        return $constructor === null ? [] : array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            $constructor->getParameters(),
        );
    }
}
