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

use Carbon\Carbon;
use Flarum\Group\PermissionCache;
use Flarum\Testing\integration\ConsoleTestCase;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Contracts\Translation\TranslatorInterface;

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
                // A first post and comment count, or core hides the discussion from the member anyway.
                ['id' => 1, 'title' => 'Open discussion', 'user_id' => 1, 'created_at' => self::PAST, 'slug' => 'open', 'is_private' => 0, 'comment_count' => 1, 'first_post_id' => 1, 'last_post_number' => 1],
                ['id' => 2, 'title' => 'Hidden discussion', 'user_id' => 1, 'created_at' => self::PAST, 'slug' => 'hidden', 'is_private' => 0, 'hidden_at' => self::PAST, 'comment_count' => 1, 'first_post_id' => 2, 'last_post_number' => 1],
            ],
            'posts' => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 1, 'created_at' => self::PAST, 'type' => 'comment', 'content' => '<t><p>Opening post</p></t>'],
                ['id' => 2, 'discussion_id' => 2, 'number' => 1, 'user_id' => 1, 'created_at' => self::PAST, 'type' => 'comment', 'content' => '<t><p>Opening post</p></t>'],
            ],
            'group_permission' => [
                ['group_id' => 3, 'permission' => 'user.scheduleDrafts'],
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
        $this->forgetPermissions();
    }

    private function grantToMembers(string $permission): void
    {
        $this->database()->table('group_permission')->insertOrIgnore(['permission' => $permission, 'group_id' => 3]);
        $this->forgetPermissions();
    }

    // Raw table writes bypass the Permission model events that clear core's cache.
    private function forgetPermissions(): void
    {
        $this->app()->getContainer()->make(PermissionCache::class)->flush();
    }

    private function trans(string $key): string
    {
        return $this->app()->getContainer()->make(TranslatorInterface::class)->trans($key);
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
        $this->assertSame($this->trans('fof-drafts.console.cannot_reply_error'), $this->draftError(1));
    }

    #[Test]
    public function reply_is_not_published_to_a_discussion_the_author_cannot_see(): void
    {
        $this->database()->table('drafts')->insert($this->draft(['id' => 2, 'relationships' => json_encode(['discussion' => ['data' => ['id' => '2']]])]));

        // Draft 1 is published in the same run.
        $this->grantToMembers('postWithoutThrottle');
        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(0, $this->postsBy(2, 2));
        $this->assertSame($this->trans('fof-drafts.console.cannot_reply_error'), $this->draftError(2));
    }

    #[Test]
    public function discussion_is_not_published_when_the_author_can_no_longer_start_one(): void
    {
        // Draft 1 is published in the same run.
        $this->grantToMembers('postWithoutThrottle');
        $this->revokeFromMembers('startDiscussion');

        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(0, $this->database()->table('discussions')->where('user_id', 2)->count());
        $this->assertSame($this->trans('fof-drafts.console.cannot_start_discussion_error'), $this->draftError(3));
    }

    #[Test]
    public function skipped_draft_waits_for_its_author_to_reschedule_it(): void
    {
        $this->database()->table('drafts')->insert($this->draft(['id' => 2, 'relationships' => json_encode(['discussion' => ['data' => ['id' => '2']]])]));

        // The other drafts are published in the same runs.
        $this->grantToMembers('postWithoutThrottle');
        $this->runCommand(['command' => 'drafts:publish']);
        $this->database()->table('discussions')->where('id', 2)->update(['hidden_at' => null]);
        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(0, $this->postsBy(2, 2), 'a skipped draft must not publish later without its author knowing');

        $this->reschedule(2, true);
        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(1, $this->postsBy(2, 2));
    }

    #[Test]
    public function clearing_the_error_without_permission_to_schedule_does_not_reactivate_the_draft(): void
    {
        // Draft 1 is published in the same run.
        $this->grantToMembers('postWithoutThrottle');
        $this->revokeFromMembers('startDiscussion');
        $this->runCommand(['command' => 'drafts:publish']);
        $this->revokeFromMembers('user.scheduleDrafts');

        $this->reschedule(3, false);

        $this->assertSame($this->trans('fof-drafts.console.cannot_start_discussion_error'), $this->draftError(3));
    }

    #[Test]
    public function discussion_is_published_when_the_author_may_start_one(): void
    {
        // Draft 1 is published in the same run.
        $this->grantToMembers('postWithoutThrottle');
        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(1, $this->database()->table('discussions')->where('user_id', 2)->where('title', 'A new discussion')->count());
        $this->assertNull($this->database()->table('drafts')->find(3));
    }

    #[Test]
    public function malformed_discussion_ids_skip_the_draft_without_stopping_the_run(): void
    {
        foreach ([2 => [], 4 => 'abc', 5 => '99999999999999999999'] as $id => $discussionId) {
            $this->database()->table('drafts')->insert($this->draft(['id' => $id, 'relationships' => json_encode(['discussion' => ['data' => ['id' => $discussionId]]])]));
        }

        // Draft 1 is published in the same run.
        $this->grantToMembers('postWithoutThrottle');
        $this->runCommand(['command' => 'drafts:publish']);

        foreach ([2, 4, 5] as $id) {
            $this->assertSame($this->trans('fof-drafts.console.cannot_reply_error'), $this->draftError($id));
        }
        $this->assertSame(1, $this->database()->table('discussions')->where('user_id', 2)->count());
    }

    private function reschedule(int $draftId, bool $withSchedule): void
    {
        $this->grantToMembers('user.saveDrafts');
        $attributes = ['clearValidationError' => true];

        if ($withSchedule) {
            $attributes['scheduledFor'] = Carbon::now()->startOfMinute()->toIso8601String();
        }

        $response = $this->send($this->request('PATCH', "/api/drafts/{$draftId}", [
            'authenticatedAs' => 2,
            'json'            => ['data' => ['type' => 'drafts', 'id' => (string) $draftId, 'attributes' => $attributes]],
        ]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function draft_is_not_published_when_the_author_can_no_longer_schedule(): void
    {
        $this->revokeFromMembers('user.scheduleDrafts');

        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(0, $this->postsBy(2, 1));
        $this->assertSame($this->trans('fof-drafts.console.cannot_schedule_error'), $this->draftError(1));
        $this->assertSame($this->trans('fof-drafts.console.cannot_schedule_error'), $this->draftError(3));
    }

    #[Test]
    public function an_author_gets_one_draft_published_per_run_like_the_post_throttle(): void
    {
        $this->database()->table('drafts')->where('id', 1)->update(['scheduled_for' => '2020-01-02 00:00:00']);

        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(1, $this->database()->table('discussions')->where('user_id', 2)->count(), 'the earliest scheduled draft goes first');
        $this->assertSame(0, $this->postsBy(2, 1));
        $this->assertSame('', (string) $this->draftError(1), 'a deferred draft is not marked as skipped');

        $this->database()->table('posts')->where('user_id', 2)->update(['created_at' => Carbon::now()->subMinute()]);
        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(1, $this->postsBy(2, 1));
    }

    #[Test]
    public function draft_waits_while_its_author_has_just_posted(): void
    {
        $this->database()->table('posts')->insert(['id' => 3, 'discussion_id' => 1, 'number' => 2, 'user_id' => 2, 'created_at' => Carbon::now(), 'type' => 'comment', 'content' => '<t><p>Just now</p></t>']);

        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(1, $this->postsBy(2, 1));
        $this->assertSame(0, $this->database()->table('discussions')->where('user_id', 2)->count());
        $this->assertSame('', (string) $this->draftError(1));
    }

    #[Test]
    public function draft_waits_while_its_author_has_just_edited_a_post(): void
    {
        $this->database()->table('posts')->insert(['id' => 3, 'discussion_id' => 1, 'number' => 2, 'user_id' => 2, 'created_at' => self::PAST, 'edited_at' => Carbon::now(), 'type' => 'comment', 'content' => '<t><p>Edited</p></t>']);

        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(1, $this->postsBy(2, 1));
        $this->assertSame(0, $this->database()->table('discussions')->where('user_id', 2)->count());
    }

    #[Test]
    public function published_posts_are_dated_when_they_are_published(): void
    {
        $this->grantToMembers('postWithoutThrottle');
        $this->revokeFromMembers('discussion.reply');
        $this->runCommand(['command' => 'drafts:publish']);

        $this->grantToMembers('discussion.reply');
        $this->reschedule(1, false);
        $this->runCommand(['command' => 'drafts:publish']);

        $cutoff = Carbon::now()->subMinute();
        $reply = $this->database()->table('posts')->where('user_id', 2)->where('discussion_id', 1)->value('created_at');
        $discussion = $this->database()->table('discussions')->where('user_id', 2)->first();
        $firstPost = $this->database()->table('posts')->where('id', $discussion?->first_post_id)->value('created_at');

        $this->assertNotNull($reply);
        $this->assertNotNull($firstPost);
        $this->assertTrue(Carbon::parse($reply)->gte($cutoff), 'a reactivated draft is not backdated to its old schedule');
        $this->assertTrue(Carbon::parse($discussion->created_at)->gte($cutoff));
        $this->assertTrue(Carbon::parse($firstPost)->gte($cutoff));
    }

    #[Test]
    public function an_author_who_may_post_without_throttle_gets_every_draft_published(): void
    {
        $this->grantToMembers('postWithoutThrottle');

        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(1, $this->postsBy(2, 1));
        $this->assertSame(1, $this->database()->table('discussions')->where('user_id', 2)->count());
    }
}
