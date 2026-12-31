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

use DateInterval;
use DateTimeInterface;
use DateTimeZone;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\User\Guest;
use Flarum\User\User;
use FoF\Webhooks\Erasures;
use FoF\Webhooks\Helpers\Text;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use ReflectionClass;
use SplObjectStorage;
use UnitEnum;

class Capture
{
    /**
     * What messages say about these even if they are deleted, or renamed, before the job runs.
     */
    protected const KEPT = [
        Discussion::class => ['title', 'first_post_id', 'created_at'],
        Post::class       => ['discussion_id', 'number', 'type', 'user_id', 'created_at'],
        User::class       => ['username', 'joined_at'],
        Group::class      => ['name_singular', 'name_plural', 'color', 'icon'],
    ];

    /**
     * Named rather than excluded: extensions add columns to users, and some hold private data.
     */
    protected const DELETED_USER = ['username', 'nickname', 'joined_at', 'discussion_count', 'comment_count'];

    protected const PRIVATE = '/(^|_)(i_?ps?|i_?pv[46]|e_?mails?|passwords?|tokens?|secrets?|(api|private)_?key)(_|$)/i';

    /** @var SplObjectStorage<object, ObjectSnapshot|ModelSnapshot> */
    protected SplObjectStorage $captured;

    public function __construct()
    {
        $this->captured = new SplObjectStorage();
    }

    /**
     * @return ModelSnapshot[]
     */
    public function reloaded(): array
    {
        $reloaded = [];

        foreach ($this->captured as $object) {
            $snapshot = $this->captured[$object];

            if ($snapshot instanceof ModelSnapshot && $snapshot->isReloaded()) {
                $reloaded[] = $snapshot;
            }
        }

        return $reloaded;
    }

    /**
     * @throws InvalidArgumentException when the value can't be queued
     */
    public function value(mixed $value): mixed
    {
        return match (true) {
            is_array($value)        => $this->list($value),
            $value instanceof Model => $this->model($value),
            $value instanceof DateTimeInterface, $value instanceof DateInterval, $value instanceof DateTimeZone, $value instanceof UnitEnum => $value,
            is_object($value)       => $this->object($value),
            is_resource($value)     => throw new InvalidArgumentException('A resource cannot be queued.'),
            default                 => $value,
        };
    }

    /**
     * @param mixed[] $values
     *
     * @return mixed[]
     */
    protected function list(array $values): array
    {
        (new Collection(array_filter($values, fn ($value) => $value instanceof Post)))->loadMissing('discussion');

        return array_map($this->value(...), $values);
    }

    protected function object(object $object): ObjectSnapshot
    {
        if (isset($this->captured[$object])) {
            return $this->captured[$object];
        }

        for ($class = new ReflectionClass($object); $class; $class = $class->getParentClass()) {
            // Closures, for example: their state isn't in properties, and may hold whole models.
            if ($class->isInternal() && $class->getName() !== 'stdClass') {
                throw new InvalidArgumentException(sprintf('An object of class %s cannot be queued.', $object::class));
            }
        }

        // Before its properties, which may refer back to it.
        $this->captured[$object] = $snapshot = new ObjectSnapshot($object::class);
        $snapshot->properties = $this->value((array) $object);

        return $snapshot;
    }

    protected function model(Model $model): ModelSnapshot
    {
        if (isset($this->captured[$model])) {
            return $this->captured[$model];
        }

        $keyName = $model->getKeyName();

        if (is_string($keyName) && static::isPrivate($keyName)) {
            throw new InvalidArgumentException(sprintf('The key of %s is a credential, which cannot be queued.', $model::class));
        }

        $this->captured[$model] = $snapshot = new ModelSnapshot($model::class, is_string($keyName) ? $model->getKey() : null, $model->exists);

        if ($model instanceof Guest || ($model instanceof User && resolve(Erasures::class)->includes($model))) {
            return $snapshot;
        }

        $snapshot->attributes = $this->attributes($model, $snapshot->isReloaded());

        if (!$snapshot->isReloaded()) {
            $snapshot->relations = $this->relations($model);
        }

        if ($model instanceof User && $model->username !== null) {
            $snapshot->displayName = $model->display_name;
        }

        if ($model instanceof Post) {
            $snapshot->relations['discussion'] = $this->value($model->discussion);
        }

        return $snapshot;
    }

    /**
     * @return array<string, mixed>
     */
    protected function attributes(Model $model, bool $reloaded): array
    {
        $kept = match (true) {
            $reloaded              => Arr::first(static::KEPT, fn (array $names, string $class) => $model instanceof $class),
            $model instanceof User => static::DELETED_USER,
            default                => null,
        };

        if ($kept !== null) {
            return Arr::only($model->getAttributes(), $kept);
        }

        return array_filter(
            Arr::except($model->getAttributes(), $model->getHidden()),
            fn (string $name) => $name !== 'key' && !static::isPrivate($name),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function relations(Model $model): array
    {
        $relations = [];

        foreach ($model->getRelations() as $name => $related) {
            try {
                $relations[$name] = $this->value($related);
            } catch (InvalidArgumentException) {
                // A user's tokens, for example.
            }
        }

        return $relations;
    }

    public static function isPrivate(string $name): bool
    {
        return preg_match(static::PRIVATE, $name) || preg_match(static::PRIVATE, Text::snake($name));
    }
}
