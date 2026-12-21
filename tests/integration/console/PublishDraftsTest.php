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

use Flarum\Api\Context;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Saving;
use Flarum\Discussion\Event\Started;
use Flarum\Extend;
use Flarum\Post\Event\Posted;
use Flarum\Testing\integration\ConsoleTestCase;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\Exception\PermissionDeniedException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tobyz\JsonApiServer\Exception\InternalServerErrorException;

/**
 * The discussion title guard from issue #118, plus the publish loop's per-draft error
 * isolation and `extra` merge precedence.
 *
 * setUp's drafts never reach the API. Tests that need an API call append their own with
 * ids >= 10: prepareDatabase merges recursively, and nothing boots until the command runs.
 */
class PublishDraftsTest extends ConsoleTestCase
{
    use RetrievesAuthorizedUsers;
    use RunsPublishCommand;

    private const PAST = '2020-01-01 00:00:00';
    private const FUTURE = '2099-01-01 00:00:00';

    /** @var list<string> */
    private static array $replayed = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-drafts');

        $this->setting('fof-drafts.enable_scheduled_drafts', '1');

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'other', 'email' => 'other@machine.local', 'password' => 'unused', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 3],
            ],
            'group_permission' => [
                ['group_id' => 3, 'permission' => 'user.scheduleDrafts'],
            ],
            'drafts' => [
                // ID 1 — null title (past due)
                $this->discussionDraft(['id' => 1, 'title' => null, 'scheduled_for' => self::PAST]),
                // ID 2 — empty string title (past due)
                $this->discussionDraft(['id' => 2, 'title' => '', 'scheduled_for' => self::PAST]),
                // ID 3 — whitespace-only title (past due)
                $this->discussionDraft(['id' => 3, 'title' => '   ', 'scheduled_for' => self::PAST]),
                // ID 4 — null title, future (must not be processed)
                $this->discussionDraft(['id' => 4, 'title' => null, 'scheduled_for' => self::FUTURE]),
            ],
        ]);
    }

    private function discussionDraft(array $overrides = []): array
    {
        return array_merge([
            'user_id'                    => 2,
            'content'                    => 'Test content',
            'title'                      => null,
            'relationships'              => '{}',
            'extra'                      => '{}',
            'scheduled_for'              => self::PAST,
            'updated_at'                 => self::PAST,
            'ip_address'                 => '127.0.0.1',
            'scheduled_validation_error' => '',
        ], $overrides);
    }

    #[Test]
    public function command_returns_message_when_scheduled_drafts_disabled(): void
    {
        $this->setting('fof-drafts.enable_scheduled_drafts', '0');

        $output = $this->runCommand(['command' => 'drafts:publish']);

        $this->assertStringContainsString('disabled', $output);
    }

    #[Test]
    public function discussion_draft_with_null_title_is_skipped(): void
    {
        $this->runCommand(['command' => 'drafts:publish']);

        $draft = $this->database()->table('drafts')->where('id', 1)->first();
        $this->assertEquals('Draft skipped: discussion title is missing.', $draft->scheduled_validation_error);
        $this->assertNotNull($draft->scheduled_for, 'Skipped draft should not be deleted');
    }

    #[Test]
    public function discussion_draft_with_empty_string_title_is_skipped(): void
    {
        $this->runCommand(['command' => 'drafts:publish']);

        $draft = $this->database()->table('drafts')->where('id', 2)->first();
        $this->assertEquals('Draft skipped: discussion title is missing.', $draft->scheduled_validation_error);
    }

    #[Test]
    public function discussion_draft_with_whitespace_only_title_is_skipped(): void
    {
        $this->runCommand(['command' => 'drafts:publish']);

        $draft = $this->database()->table('drafts')->where('id', 3)->first();
        $this->assertEquals('Draft skipped: discussion title is missing.', $draft->scheduled_validation_error);
    }

    #[Test]
    public function draft_scheduled_in_future_is_not_processed(): void
    {
        $this->runCommand(['command' => 'drafts:publish']);

        $draft = $this->database()->table('drafts')->where('id', 4)->first();
        $this->assertNotNull($draft, 'Future draft should not be processed');
        $this->assertEmpty($draft->scheduled_validation_error);
    }

    #[Test]
    public function rejected_draft_does_not_abort_the_batch(): void
    {
        $this->prepareDatabase([
            'drafts' => [
                // Same schedule and a lower id, so it is published first.
                // Relationships are replayed verbatim, so an undeclared one still hard-
                // fails — unlike `extra`, which is filtered first.
                $this->discussionDraft([
                    'id'            => 10,
                    'title'         => 'Poisoned Draft',
                    'relationships' => json_encode(['bogusRel' => ['data' => []]]),
                ]),
                $this->discussionDraft(['id' => 11, 'title' => 'Healthy Draft']),
            ],
        ]);

        $output = $this->assertPublishReports([], 0);

        $this->assertStringContainsString('Done.', $output, 'Publish loop must run to completion');

        $poisoned = $this->database()->table('drafts')->where('id', 10)->first();
        $this->assertNotNull($poisoned, 'Rejected draft must be kept, not deleted');
        $this->assertEquals('Draft skipped: it could not be published.', $poisoned->scheduled_validation_error);
        $this->assertStringContainsString('bogusRel', $output, 'The console line keeps the API detail');

        $this->assertNull(
            $this->database()->table('drafts')->where('id', 11)->first(),
            'Healthy draft must still publish and be deleted'
        );
        $this->assertNotNull(
            $this->database()->table('discussions')->where('title', 'Healthy Draft')->first(),
            'Healthy draft must produce a discussion'
        );
    }

    #[Test]
    public function error_text_is_printed_literally_on_one_line(): void
    {
        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft([
                    'id'            => 28,
                    'title'         => 'Odd relationship',
                    'relationships' => json_encode(["odd</info>\n\e[31mname\u{2028}end" => ['data' => []]]),
                ]),
                $this->discussionDraft(['id' => 29, 'title' => 'Due after it']),
            ],
        ]);

        $output = $this->runCommand(['command' => 'drafts:publish']);

        $this->assertStringContainsString('odd</info> [31mname end', $output);
        $this->assertStringContainsString('Done.', $output);
        $this->assertNotNull($this->database()->table('discussions')->where('title', 'Due after it')->first());
    }

    #[Test]
    public function validation_failure_is_recorded_as_a_readable_message(): void
    {
        $this->prepareDatabase([
            'drafts' => [
                // Exceeds DiscussionResource's 80-character title limit.
                $this->discussionDraft(['id' => 14, 'title' => str_repeat('a', 100)]),
            ],
        ]);

        $this->runCommand(['command' => 'drafts:publish']);

        $error = (string) $this->database()->table('drafts')->where('id', 14)->first()->scheduled_validation_error;

        $this->assertStringContainsString('80', $error);
        $this->assertStringNotContainsString('/data/attributes', $error);
        // Guards against storing UnprocessableEntityException's print_r() dump.
        $this->assertStringNotContainsString('[detail]', $error);
    }

    #[Test]
    public function permission_denied_is_recorded_as_a_translated_message(): void
    {
        $this->extend(
            (new Extend\Event())->listen(Saving::class, function (): never {
                throw new PermissionDeniedException();
            })
        );

        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft(['id' => 22, 'title' => 'Refused']),
            ],
        ]);

        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertEquals(
            "Draft skipped: you don't have permission to publish it.",
            $this->database()->table('drafts')->where('id', 22)->value('scheduled_validation_error')
        );
    }

    /**
     * Not the author's to fix, so nothing is recorded on the draft; it is logged and the run still fails.
     */
    #[Test]
    public function unexpected_exception_fails_the_run_after_the_other_drafts(): void
    {
        $this->extend(
            (new Extend\Event())->listen(Saving::class, function (Saving $event): void {
                if ($event->discussion->title === 'Explodes') {
                    throw new LogicException('boom');
                }
            })
        );

        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft(['id' => 20, 'title' => 'Explodes']),
                $this->discussionDraft(['id' => 23, 'user_id' => 3, 'title' => 'Another Member']),
            ],
        ]);

        $this->assertPublishReports(['boom']);

        $this->assertEmpty($this->database()->table('drafts')->where('id', 20)->value('scheduled_validation_error'));
        $this->assertNotNull($this->database()->table('discussions')->where('title', 'Another Member')->first());
    }

    private function failOnStarted(): void
    {
        $this->extend(
            (new Extend\Event())->listen(Started::class, function (Started $event): void {
                if ($event->discussion->title === 'Started badly') {
                    throw new LogicException('listener down');
                }
            })
        );
    }

    /**
     * Core dispatches Started after its transaction around the discussion and first post has committed.
     */
    #[Test]
    public function failure_after_the_discussion_is_saved_keeps_it(): void
    {
        $this->failOnStarted();

        $this->prepareDatabase([
            'group_permission' => [
                ['group_id' => 3, 'permission' => 'postWithoutThrottle'],
            ],
            'drafts' => [
                $this->discussionDraft(['id' => 26, 'title' => 'Started badly', 'ip_address' => '10.0.0.7']),
                $this->discussionDraft(['id' => 27, 'title' => 'Same author, later']),
            ],
        ]);

        $this->assertPublishReports(['listener down']);

        $discussions = $this->database()->table('discussions')->where('title', 'Started badly')->get();
        $this->assertCount(1, $discussions);
        $this->assertSame('10.0.0.7', $this->database()->table('posts')->where('id', $discussions[0]->first_post_id)->value('ip_address'));
        $this->assertNull($this->database()->table('drafts')->where('id', 26)->first());
        $this->assertNotNull($this->database()->table('discussions')->where('title', 'Same author, later')->first());
    }

    #[Test]
    public function a_kept_post_still_holds_its_authors_next_draft(): void
    {
        $this->failOnStarted();

        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft(['id' => 26, 'title' => 'Started badly']),
                $this->discussionDraft(['id' => 27, 'title' => 'Same author, later']),
            ],
        ]);

        $this->assertPublishReports(['listener down']);

        $this->assertNotNull($this->database()->table('discussions')->where('title', 'Started badly')->first());
        $this->assertNotNull($this->database()->table('drafts')->where('id', 27)->first());
        $this->assertNull($this->database()->table('discussions')->where('title', 'Same author, later')->first());
    }

    /**
     * The first post's Posted is dispatched inside core's transaction, so its failure saves nothing.
     */
    #[Test]
    public function failure_before_the_discussion_is_saved_leaves_the_draft_due(): void
    {
        $this->extend(
            (new Extend\Event())->listen(Posted::class, function (Posted $event): void {
                if (str_contains((string) $event->post->content, 'Never live')) {
                    throw new LogicException('listener down');
                }
            })
        );

        $this->prepareDatabase([
            'group_permission' => [
                ['group_id' => 3, 'permission' => 'postWithoutThrottle'],
            ],
            'drafts' => [
                $this->discussionDraft(['id' => 26, 'title' => 'Rolled back', 'content' => 'Never live']),
                $this->discussionDraft(['id' => 27, 'title' => 'Same author, later']),
            ],
        ]);

        $this->assertPublishReports(['listener down']);

        $this->assertNull($this->database()->table('discussions')->where('title', 'Rolled back')->first());
        $this->assertSame(0, $this->database()->table('posts')->where('content', 'like', '%Never live%')->count());
        $this->assertSame('', $this->database()->table('drafts')->where('id', 26)->value('scheduled_validation_error'));
        $this->assertNotNull($this->database()->table('discussions')->where('title', 'Same author, later')->first());
    }

    private function failWhileSaving(): void
    {
        $this->extend(
            (new Extend\Event())->listen(Saving::class, function (Saving $event): void {
                if (str_starts_with($event->discussion->title, 'Fails')) {
                    throw new LogicException($event->discussion->title);
                }
            })
        );
    }

    /**
     * These drafts stay due and fail again every minute.
     */
    #[Test]
    public function drafts_that_stay_due_are_reported_once_per_author(): void
    {
        $this->failWhileSaving();

        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft(['id' => 30, 'title' => 'Fails first']),
                $this->discussionDraft(['id' => 31, 'title' => 'Fails again']),
                $this->discussionDraft(['id' => 32, 'user_id' => 3, 'title' => 'Fails elsewhere']),
            ],
        ]);

        $output = $this->assertPublishReports(['Fails first', 'Fails elsewhere']);

        $this->assertStringContainsString('Draft 31 failed: Fails again', $output);
    }

    #[Test]
    public function failing_reporter_does_not_stop_the_run(): void
    {
        $this->failWhileSaving();
        $this->extend((new Extend\ErrorHandling())->reporter(ThrowingReporter::class));

        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft(['id' => 33, 'title' => 'Fails']),
                $this->discussionDraft(['id' => 34, 'user_id' => 3, 'title' => 'Due after it']),
            ],
        ]);

        $output = $this->assertPublishReports(['Fails']);

        $this->assertStringContainsString('log not writable', $output);
        $this->assertNotNull($this->database()->table('discussions')->where('title', 'Due after it')->first());
    }

    #[Test]
    public function reporter_that_cannot_be_created_does_not_stop_the_run(): void
    {
        $this->failWhileSaving();
        $this->extend((new Extend\ErrorHandling())->reporter(UnresolvableReporter::class));

        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft(['id' => 35, 'title' => 'Fails']),
                $this->discussionDraft(['id' => 36, 'user_id' => 3, 'title' => 'Due after it']),
            ],
        ]);

        // Resolving stops at the broken one, which is registered before the recording one.
        $output = $this->assertPublishReports([]);

        $this->assertStringContainsString('reporter misconfigured', $output);
        $this->assertNotNull($this->database()->table('discussions')->where('title', 'Due after it')->first());
    }

    #[Test]
    public function server_error_from_the_api_fails_the_run(): void
    {
        $this->extend(
            (new Extend\Event())->listen(Saving::class, function (): never {
                throw new InternalServerErrorException('upstream down');
            })
        );

        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft(['id' => 21, 'title' => 'Hits a 500']),
            ],
        ]);

        $this->assertPublishReports(['upstream down']);

        $this->assertEmpty($this->database()->table('drafts')->where('id', 21)->value('scheduled_validation_error'));
    }

    #[Test]
    public function draft_title_wins_over_extra(): void
    {
        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft([
                    'id'    => 12,
                    'title' => 'Original Title',
                    'extra' => json_encode(['title' => 'Extra Title Override']),
                ]),
            ],
        ]);

        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertNotNull(
            $this->database()->table('discussions')->where('title', 'Original Title')->first(),
            'Draft title must win over extra'
        );
        $this->assertNull(
            $this->database()->table('discussions')->where('title', 'Extra Title Override')->first()
        );
    }

    #[Test]
    public function tags_from_draft_relationships_are_applied(): void
    {
        $this->extension('flarum-tags');

        // flarum-tags' migration writes defaults past the already-warm settings cache,
        // so they read back null here.
        $this->setting('flarum-tags.min_primary_tags', '1');
        $this->setting('flarum-tags.max_primary_tags', '1');
        $this->setting('flarum-tags.min_secondary_tags', '0');
        $this->setting('flarum-tags.max_secondary_tags', '3');

        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft([
                    'id'            => 13,
                    'title'         => 'Tagged Draft',
                    // Tag 1 ("General") is seeded by the flarum-tags migration.
                    'relationships' => json_encode(['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]]),
                ]),
            ],
        ]);

        $this->runCommand(['command' => 'drafts:publish']);

        $discussion = $this->database()->table('discussions')->where('title', 'Tagged Draft')->first();
        $this->assertNotNull($discussion, 'Tagged draft must publish');

        $this->assertNotNull(
            $this->database()->table('discussion_tag')
                ->where('discussion_id', $discussion->id)
                ->where('tag_id', 1)
                ->first(),
            'Tags replayed from draft relationships must be attached'
        );
    }

    #[Test]
    public function draft_with_a_deleted_tag_does_not_abort_the_batch(): void
    {
        $this->extension('flarum-tags');

        $this->setting('flarum-tags.min_primary_tags', '1');
        $this->setting('flarum-tags.max_primary_tags', '1');
        $this->setting('flarum-tags.min_secondary_tags', '0');
        $this->setting('flarum-tags.max_secondary_tags', '3');

        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft([
                    'id'            => 16,
                    'title'         => 'Deleted Tag',
                    'relationships' => json_encode(['tags' => ['data' => [['type' => 'tags', 'id' => '999']]]]),
                ]),
                $this->discussionDraft([
                    'id'            => 17,
                    'user_id'       => 3,
                    'title'         => 'Another Member',
                    'relationships' => json_encode(['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]]),
                ]),
            ],
        ]);

        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertEquals(
            'Draft skipped: something it refers to, such as a tag, no longer exists.',
            $this->database()->table('drafts')->where('id', 16)->value('scheduled_validation_error')
        );
        $this->assertNotNull($this->database()->table('discussions')->where('title', 'Another Member')->first());
    }

    #[Test]
    public function extra_key_the_author_cannot_write_is_dropped(): void
    {
        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft([
                    'id'    => 18,
                    'title' => 'Not mine to hide',
                    'extra' => json_encode(['isHidden' => true]),
                ]),
            ],
        ]);

        $this->runCommand(['command' => 'drafts:publish']);

        $discussion = $this->database()->table('discussions')->where('title', 'Not mine to hide')->first();
        $this->assertNotNull($discussion, 'Draft must publish rather than fail on the unwritable key');
        $this->assertNull($discussion->hidden_at);
    }

    #[Test]
    public function extra_key_is_replayed_only_for_an_author_who_may_write_it(): void
    {
        self::$replayed = [];

        $this->extend(
            (new Extend\ApiResource(DiscussionResource::class))
                ->fields(fn () => [
                    Schema\Str::make('survey')
                        ->writable(fn ($discussion, Context $context) => $context->getActor()->isAdmin())
                        ->set(function (Discussion $discussion, string $value): void {
                            self::$replayed[] = $value;
                        }),
                ])
        );

        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft(['id' => 24, 'user_id' => 1, 'title' => 'Admin survey', 'extra' => json_encode(['survey' => 'from admin'])]),
                $this->discussionDraft(['id' => 25, 'title' => 'Member survey', 'extra' => json_encode(['survey' => 'from member'])]),
            ],
        ]);

        $this->runCommand(['command' => 'drafts:publish']);

        $this->assertSame(['from admin'], self::$replayed);
        $this->assertNotNull($this->database()->table('discussions')->where('title', 'Member survey')->first());
    }

    /**
     * A key whose owning extension was since disabled is dropped, not forwarded — it
     * would otherwise leave the draft permanently unpublishable.
     */
    #[Test]
    public function extra_key_undeclared_by_the_target_resource_is_dropped(): void
    {
        $this->prepareDatabase([
            'drafts' => [
                $this->discussionDraft([
                    'id'    => 15,
                    'title' => 'Survives a disabled extension',
                    'extra' => json_encode(['bogusField' => 'oops', 'content' => 'and a declared one']),
                ]),
            ],
        ]);

        $this->runCommand(['command' => 'drafts:publish']);

        $draft = $this->database()->table('drafts')->where('id', 15)->first();
        $this->assertNull($draft, 'Draft must publish rather than fail on the stale key');

        $discussion = $this->database()->table('discussions')
            ->where('title', 'Survives a disabled extension')
            ->first();
        $this->assertNotNull($discussion);

        $content = (string) $this->database()->table('posts')->where('id', $discussion->first_post_id)->first()->content;

        $this->assertStringContainsString('Test content', $content);
        $this->assertStringNotContainsString('and a declared one', $content);
    }
}
