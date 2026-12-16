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

use Flarum\Extend;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

trait RunsPublishCommand
{
    /**
     * @param list<string> $messages
     */
    protected function assertPublishReports(array $messages, int $exitCode = 1): string
    {
        RecordingReporter::$messages = [];
        $this->extend((new Extend\ErrorHandling())->reporter(RecordingReporter::class));

        $output = new BufferedOutput();

        $this->assertSame($exitCode, $this->console()->run(new ArrayInput(['command' => 'drafts:publish']), $output));
        $this->assertSame($messages, RecordingReporter::$messages);

        return $output->fetch();
    }
}
