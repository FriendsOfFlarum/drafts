<?php

/*
 * This file is part of fof/drafts.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Drafts\Tests\integration\console;

use Flarum\Foundation\ErrorHandling\Reporter;
use RuntimeException;
use Throwable;

class ThrowingReporter implements Reporter
{
    public function report(Throwable $error): void
    {
        throw new RuntimeException('log not writable');
    }
}
