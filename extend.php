<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks;

use Flarum\Audit\Extend\Audit;
use Flarum\Extend;
use Flarum\Frontend\Document;
use Flarum\Gdpr\Events\Erasing;
use Flarum\Gdpr\Extend\UserData;
use Flarum\Mcp\Extend\Mcp;
use FoF\Webhooks\Adapters\Adapters;
use FoF\Webhooks\Extend\FoFWebhooksExtender;
use FoF\Webhooks\Listener\TriggerListener;

return [
    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->jsDirectory(__DIR__.'/js/dist/admin')
        ->css(__DIR__.'/resources/less/admin.less')
        ->content(function (Document $document) {
            $document->payload['fof-webhooks.services'] = array_keys(Adapters::all());
            $document->payload['fof-webhooks.events'] = array_keys((array) TriggerListener::$listeners);
        }),

    new Extend\Locales(__DIR__.'/resources/locale'),

    new Extend\ApiResource(Api\WebhookResource::class),

    (new Extend\Settings())
        ->default('fof-webhooks.debug', false),

    (new Extend\ServiceProvider())
        ->register(AudienceServiceProvider::class),

    (new Extend\Event())
        ->subscribe(Listener\TriggerListener::class),

    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-approval', fn () => [
            (new FoFWebhooksExtender())->listener(Actions\Post\Approved::class),
        ])
        ->whenExtensionEnabled('flarum-lock', fn () => [
            (new FoFWebhooksExtender())
                ->listener(Actions\Discussion\Locked::class)
                ->listener(Actions\Discussion\Unlocked::class),
        ])
        ->whenExtensionEnabled('flarum-sticky', fn () => [
            (new FoFWebhooksExtender())
                ->listener(Actions\Discussion\Stickied::class)
                ->listener(Actions\Discussion\Unstickied::class),
        ])
        ->whenExtensionEnabled('flarum-tags', fn () => [
            (new FoFWebhooksExtender())->listener(Actions\Discussion\Tagged::class),
        ])
        ->whenExtensionEnabled('flarum-audit', fn () => [
            (new Audit())->group('fof-webhooks')->using(new Integration\Audit()),
        ])
        ->whenExtensionEnabled('flarum-gdpr', fn () => [
            // It lists usernames and nicknames itself.
            (new UserData())->addPiiKeysForSerialization('display_name'),
            (new Extend\Event())->listen(Erasing::class, [Erasures::class, 'remember']),
        ])
        ->whenExtensionEnabled('flarum-mcp', fn () => [
            // Whoever knows a webhook's URL can post to it.
            (new Mcp())->hide('fof-webhooks'),
        ]),
];
