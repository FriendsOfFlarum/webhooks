<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Snapshots;

use Flarum\Post\Post;
use Flarum\User\Guest;
use Flarum\User\User;
use FoF\Webhooks\Erasures;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use ReflectionClass;
use ReflectionProperty;
use SplObjectStorage;

class Restore
{
    /**
     * What admins are told something is called is what it was called at the time of the event. Not people: they may
     * have changed their name, or had it erased, for a reason.
     */
    protected const NAMES = ['title', 'name_singular', 'name_plural'];

    /** @var SplObjectStorage<ObjectSnapshot|ModelSnapshot, object> */
    protected SplObjectStorage $restored;

    /** @var array<class-string<Model>, array<int|string, Model>> */
    protected array $found = [];

    /**
     * @param ModelSnapshot[] $reloaded
     * @param bool            $currentNames For guests, who may no longer see the old ones.
     * @param bool            $marksErasure Whether what was deleted before the event was captured without names if it was erased.
     */
    public function __construct(array $reloaded, protected bool $currentNames = false, protected bool $marksErasure = true)
    {
        $this->restored = new SplObjectStorage();
        $keys = [];

        foreach ($reloaded as $snapshot) {
            $keys[$snapshot->class][] = $snapshot->key;
        }

        foreach ($keys as $class => $ids) {
            $this->found[$class] = (new $class())->newQueryForRestoration(array_unique($ids))->get()->getDictionary();
        }
    }

    public function value(mixed $value): mixed
    {
        return match (true) {
            is_array($value)                 => array_map($this->value(...), $value),
            $value instanceof ModelSnapshot  => $this->restored[$value] ?? $this->model($value),
            $value instanceof ObjectSnapshot => $this->restored[$value] ?? $this->object($value),
            default                          => $value,
        };
    }

    protected function object(ObjectSnapshot $snapshot): object
    {
        $this->restored[$snapshot] = $object = (new ReflectionClass($snapshot->class))->newInstanceWithoutConstructor();

        foreach ($snapshot->properties as $key => $value) {
            $parts = explode("\0", (string) $key);
            $name = end($parts);
            $class = count($parts) === 3 && $parts[1] !== '*' ? $parts[1] : $snapshot->class;
            $value = $this->value($value);

            if (property_exists($class, $name)) {
                // A read-only property can only be set through the class that declares it.
                $declaring = (new ReflectionProperty($class, $name))->getDeclaringClass();
                $declaring->getProperty($name)->setValue($object, $value);
            } else {
                $object->$name = $value;
            }
        }

        return $object;
    }

    protected function model(ModelSnapshot $snapshot): Model
    {
        $found = $snapshot->isReloaded() ? $this->find($snapshot) : null;
        $this->restored[$snapshot] = $model = $found ?? $this->rebuild($snapshot);

        foreach ($snapshot->relations as $name => $related) {
            // A post can have been moved to another discussion since.
            if ($found instanceof Post && $found->discussion_id !== $related?->key) {
                continue;
            }

            $model->setRelation($name, $this->value($related));
        }

        return $model;
    }

    protected function find(ModelSnapshot $snapshot): ?Model
    {
        if (!isset($this->found[$snapshot->class][$snapshot->key])) {
            return null;
        }

        $model = clone $this->found[$snapshot->class][$snapshot->key];

        return $model->setRawAttributes(array_merge($model->getAttributes(), $this->currentNames ? [] : Arr::only($snapshot->attributes, static::NAMES)), true);
    }

    protected function rebuild(ModelSnapshot $snapshot): Model
    {
        $isUser = is_a($snapshot->class, User::class, true) && !is_a($snapshot->class, Guest::class, true);
        $model = $isUser ? new DeletedUser() : new $snapshot->class();
        $isNameless = $isUser && ($snapshot->isReloaded() || !$this->marksErasure) && resolve(Erasures::class)->mayIncludeDeleted();
        $key = $snapshot->key === null ? [] : [$model->getKeyName() => $snapshot->key];
        $model->setRawAttributes($key + ($isNameless ? [] : $snapshot->attributes), true);
        $model->exists = $snapshot->exists;

        if ($model instanceof DeletedUser) {
            $model->displayName = $isNameless ? null : $snapshot->displayName;
        }

        return $model;
    }
}
