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

use Flarum\Extension\ExtensionManager;
use Flarum\Gdpr\Events\Erasing;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\User\User;

/**
 * Whom messages no longer name, because flarum/gdpr erased them.
 */
class Erasures
{
    /** @var array<int, true> By user ID */
    protected array $deleting = [];

    public function __construct(protected ExtensionManager $extensions)
    {
    }

    /**
     * It's dispatched in the process that deletes the user, before that. Core's deletion events don't tell why.
     */
    public function remember(Erasing $event): void
    {
        if ($event->user->processed_mode === ErasureRequest::MODE_DELETION) {
            $this->deleting[$event->user->user_id] = true;
        }
    }

    public function includes(User $user): bool
    {
        return isset($this->deleting[$user->id]);
    }

    /**
     * Whether someone whose account was deleted since an event may have been erased. The request no longer says whose it
     * was, but while the extension is enabled, deleting an account in the forum is an erasure.
     */
    public function mayIncludeDeleted(): bool
    {
        return $this->extensions->isEnabled('flarum-gdpr');
    }
}
