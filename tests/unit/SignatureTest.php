<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Tests\unit;

use FoF\Webhooks\Adapters\Json\Adapter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SignatureTest extends TestCase
{
    /**
     * @link https://docs.github.com/en/webhooks/using-webhooks/validating-webhook-deliveries#testing-the-webhook-payload-validation
     */
    #[Test]
    public function it_is_the_one_receivers_of_github_webhooks_check(): void
    {
        $this->assertSame(
            'sha256=757107ea0eb2509fc211221cce984b8a37570b6d7586c22c46f4379c8b043e17',
            Adapter::sign('Hello, World!', "It's a Secret to Everybody")
        );
    }
}
