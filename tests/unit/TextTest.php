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

use FoF\Webhooks\Helpers\Text;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class TextTest extends TestCase
{
    public static function texts(): array
    {
        return [
            'at the limit'          => ['12345', 5, '12345'],
            'one over'              => ['123456', 5, '1234…'],
            'ends in a space'       => ['123 567', 5, '123…'],
            'Arabic at the limit'   => ['مرحبا', 5, 'مرحبا'],
            'Arabic one over'       => ['مرحبا!', 5, 'مرحب…'],
            'emoji at the limit'    => ['😀😀😀', 3, '😀😀😀'],
            'emoji one over'        => ['😀😀😀😀', 3, '😀😀…'],
            'accents'               => ["abce\u{301}\u{302}f", 6, 'abc…'],
            'joined emoji'          => ['ab👨‍👩‍👧cd', 6, 'ab…'],
            'one long cluster'      => ["e\u{301}\u{301}\u{301}\u{301}\u{301}", 3, "e\u{301}…"],
            'starts with a zero'    => ["0e\u{301}xy", 3, '0…'],
            'no room'               => ['abc', 0, ''],
            'room for the ellipsis' => ['abc', 1, '…'],
            'wide characters'       => ['日本語日本語', 6, '日本語日本語'],
        ];
    }

    #[Test]
    #[DataProvider('texts')]
    public function it_cuts_by_characters(string $text, int $limit, string $expected): void
    {
        $this->assertSame($expected, Text::limit($text, $limit));
        $this->assertLessThanOrEqual($limit, mb_strlen(Text::limit($text, $limit)));
    }
}
