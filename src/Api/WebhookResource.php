<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Api;

use Closure;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Extension\ExtensionManager;
use Flarum\Group\Group;
use Flarum\Tags\Tag;
use FoF\Webhooks\Adapters\Adapters;
use FoF\Webhooks\Listener\TriggerListener;
use FoF\Webhooks\Models\Webhook;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use RuntimeException;
use Tobyz\JsonApiServer\Context;

/** @extends AbstractDatabaseResource<Webhook> */
class WebhookResource extends AbstractDatabaseResource
{
    public function __construct(protected ExtensionManager $extensions)
    {
    }

    public function model(): string
    {
        return Webhook::class;
    }

    public function type(): string
    {
        return 'fof-webhooks';
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('service')
                ->rule('filled')
                ->maxLength(255)
                // An extension that registered it may be disabled now.
                ->rule(fn (Context $context) => Rule::in([...array_keys(Adapters::all()), $context->model?->service]))
                ->writable()
                ->requiredOnCreate(),
            Schema\Str::make('url')->rule('filled')->rule('url:http,https')->maxLength(511)->writable()->requiredOnCreate(),
            Schema\Str::make('error'),

            Schema\Attribute::make('events')
                ->get(fn (Webhook $model) => $model->getEvents())
                ->set(fn (Webhook $model, $value) => $model->events = json_encode(is_array($value) ? array_values(array_unique($value)) : [], JSON_THROW_ON_ERROR))
                ->rule($this->knownEvents(...))
                ->default([])
                ->writable(),

            Schema\Number::make('groupId')
                ->rule('in:1,2')
                ->set(fn (Webhook $model, $value) => $model->group_id = (int) $value ?: Group::GUEST_ID)
                ->nullable()
                ->writable(),
            Schema\Attribute::make('tagId')
                ->rule($this->existingTags(...))
                ->set(fn (Webhook $model, $value) => $model->tag_id = is_array($value) ? array_values(array_unique(array_map(fn ($id) => (string) (int) $id, $value))) : [])
                ->nullable()
                ->writable(),
            Schema\Str::make('extraText')->maxLength(256)->set($this->trimmed('extra_text'))->default('')->nullable()->writable(),
            Schema\Str::make('name')->maxLength(128)->set($this->trimmed('name'))->default('')->nullable()->writable(),

            Schema\Boolean::make('usePlainText')->default(false)->writable(),
            Schema\Boolean::make('includeTags')->default(false)->writable(),
            Schema\Integer::make('maxPostContentLength')
                ->rule('numeric')
                ->min(0)
                ->max(2147483647)
                ->set(fn (Webhook $model, $value) => $model->max_post_content_length = is_numeric($value) ? (int) $value : null)
                ->nullable()
                ->writable(),

            // Receivers have to have the same bytes: other characters can be encoded, and spaces around it lost.
            Schema\Str::make('secret')
                ->rule('filled', fn (Context $context) => Arr::get($context->body(), 'data.attributes.secret') !== null)
                ->rule('regex:/^[\x21-\x7E][\x20-\x7E]*[\x21-\x7E]$/D')
                ->minLength(16)
                ->maxLength(255)
                ->nullable()
                ->writable()
                ->hidden(),
            Schema\Boolean::make('hasSecret')
                ->get(fn (Webhook $model) => $model->secret !== null),

            Schema\Boolean::make('isValid')
                ->get(fn (Webhook $model) => $model->isValid()),
            Schema\Boolean::make('hasExpectedUrl')
                ->get(fn (Webhook $model) => $model->hasExpectedUrl()),
        ];
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Index::make()
                ->admin(),

            Endpoint\Create::make()
                ->admin(),

            Endpoint\Update::make()
                ->admin(),

            Endpoint\Delete::make()
                ->admin(),
        ];
    }

    /**
     * A failed query's message has the values, and is logged.
     *
     * @param Webhook $model
     */
    protected function saveModel(Model $model, Context $context): void
    {
        try {
            parent::saveModel($model, $context);
        } catch (QueryException $e) {
            throw new RuntimeException($model->hideUrl($e->getMessage()));
        }
    }

    /**
     * Rules aren't applied to blank strings, whatever their length.
     */
    protected function trimmed(string $column): Closure
    {
        return fn (Webhook $model, ?string $value) => $model->$column = trim($value ?? '');
    }

    protected function knownEvents(Context $context): Closure
    {
        // An extension that registered some may be disabled now.
        $known = [...array_keys((array) TriggerListener::$listeners), ...($context->model?->getEvents() ?? [])];

        return function (string $attribute, mixed $value, Closure $fail) use ($known): void {
            if (!is_array($value) || !array_is_list($value) || array_filter($value, fn ($event) => !in_array($event, $known, true))) {
                $fail('validation.in')->translate();
            }
        };
    }

    protected function existingTags(Context $context): Closure
    {
        // Some may have been deleted since.
        $stored = $context->model->tag_id ?? [];

        return function (string $attribute, mixed $value, Closure $fail) use ($stored): void {
            if (!is_array($value) || !array_is_list($value) || !$this->tagsExist($value, $stored)) {
                $fail('validation.exists')->translate();
            }
        };
    }

    /**
     * @param mixed[]  $ids
     * @param scalar[] $stored
     */
    protected function tagsExist(array $ids, array $stored): bool
    {
        foreach ($ids as $id) {
            // PostgreSQL refuses to look up anything else.
            if (!is_int($id) && !is_string($id) || !ctype_digit((string) $id) || (int) $id > 2147483647) {
                return false;
            }
        }

        $new = array_diff(array_unique(array_map(intval(...), $ids)), $stored);

        return !$new
            || !$this->extensions->isEnabled('flarum-tags')
            || Tag::query()->whereKey($new)->count() === count($new);
    }
}
