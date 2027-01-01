<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Actions\Discussion;

use FoF\Webhooks\Audience;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response;

/**
 * @extends Moderated<\Flarum\Tags\Event\DiscussionWasTagged>
 */
class Tagged extends Moderated
{
    public const EVENT = \Flarum\Tags\Event\DiscussionWasTagged::class;

    public const TITLE = 'tagged.title';

    public function handle(Webhook $webhook, $event): Response
    {
        $lines = [];

        foreach (resolve(Audience::class)->changedTagNames($webhook, $event) as $change => $names) {
            if ($names) {
                $lines[] = $this->translate("discussion.tagged.$change", implode(', ', $names));
            }
        }

        return parent::handle($webhook, $event)->setDescription(implode("\n", $lines));
    }
}
