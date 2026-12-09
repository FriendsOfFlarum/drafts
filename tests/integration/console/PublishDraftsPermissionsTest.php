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

use Flarum\Testing\integration\ConsoleTestCase;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use PHPUnit\Framework\Attributes\Test;

class PublishDraftsPermissionsTest extends ConsoleTestCase
{
    use RetrievesAuthorizedUsers;

    private const PAST = '2020-01-01 00:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-drafts');

        $this->setting('fof-drafts.enable_scheduled_drafts', '1');

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
            ],
            'discussions' => [
                ['id' => 1, 'title' => 'Open discussion', 'user_id' => 1, 'created_at' => self::PAST, 'slug' => 'open', 'is_private' => 0],
                ['id' => 2, 'title' => 'Hidden discussion', 'user_id' => 1, 'created_at' => self::PAST, 'slug' => 'hidden', 'is_private' => 0, 'hidden_at' => self::PAST],
            ],
            'drafts' => [
                $this->draft(['id' => 1, 'relationships' => json_encode(['discussion' => ['data' => ['id' => '1']]])]),
                $this->draft(['id' => 3, 'title' => 'A new discussion']),
            ],
        ]);
    }

    private function draft(array $overrides): array
    {
        return array_merge([
            'user_id'                    => 2,
            'content'                    => 'Scheduled content',
            'title'                      => null,
            'relationships'              => '{}',
            'extra'                      => '{}',
            'scheduled_for'              => self::PAST,
            'updated_at'                 => self::PAST,
            'ip_address'                 => '127.0.0.1',
            'scheduled_validation_error' => '',
        ], $overrides);
    }

    private function revokeFromMembers(string $permission): void
    {
        $this->database()->table('group_permission')->where('permission', $permission)->delete();
    }

    private function draftError(int $id): ?string
    {
        return $this->database()->table('drafts')->where('id', $id)->value('scheduled_validation_error');
    }

    private function postsBy(int $userId, int $discussionId): int
    {
        return $this->database()->table('posts')->where('user_id', $userId)->where('discussion_id', $discussionId)->count();
    }

    #[Test]
    public function reply_is_not_published_when_the_author_can_no_longer_reply(): void
    {
        $this->revokeFromMembers('discussion.reply');

        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(0, $this->postsBy(2, 1));
        $this->assertSame('fof-drafts.console.cannot_reply_error', $this->draftError(1));
    }

    #[Test]
    public function reply_is_not_published_to_a_discussion_the_author_cannot_see(): void
    {
        $this->database()->table('drafts')->insert($this->draft(['id' => 2, 'relationships' => json_encode(['discussion' => ['data' => ['id' => '2']]])]));

        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(0, $this->postsBy(2, 2));
        $this->assertSame('fof-drafts.console.cannot_reply_error', $this->draftError(2));
    }

    #[Test]
    public function discussion_is_not_published_when_the_author_can_no_longer_start_one(): void
    {
        $this->revokeFromMembers('startDiscussion');

        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(0, $this->database()->table('discussions')->where('user_id', 2)->count());
        $this->assertSame('fof-drafts.console.cannot_start_discussion_error', $this->draftError(3));
    }

    #[Test]
    public function skipped_draft_waits_for_its_author_to_reschedule_it(): void
    {
        $this->database()->table('drafts')->insert($this->draft(['id' => 2, 'relationships' => json_encode(['discussion' => ['data' => ['id' => '2']]])]));

        $this->runCommand(['command' => 'drafts:publish']);
        $this->database()->table('discussions')->where('id', 2)->update(['hidden_at' => null]);
        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(0, $this->postsBy(2, 2), 'a skipped draft must not publish later, backdated, without its author knowing');

        // Rescheduling clears the error (DraftResource's clearValidationError).
        $this->database()->table('drafts')->where('id', 2)->update(['scheduled_validation_error' => '']);
        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(1, $this->postsBy(2, 2));
    }
}
