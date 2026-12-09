<?php

/*
 * This file is part of fof/drafts.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Drafts\Console;

use Carbon\Carbon;
use Flarum\Api\JsonApi;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Resource\PostResource;
use Flarum\Console\AbstractCommand;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Post\PostCreationThrottler;
use Flarum\Foundation\ValidationException;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Drafts\Draft;
use Symfony\Contracts\Translation\TranslatorInterface;

class PublishDrafts extends AbstractCommand
{
    public function __construct(protected JsonApi $api, protected SettingsRepositoryInterface $settings, protected TranslatorInterface $translator)
    {
        parent::__construct();
    }

    /**
     * {@inheritdoc}
     */
    protected function configure()
    {
        $this
            ->setName('drafts:publish')
            ->setDescription('Publish all scheduled drafts.');
    }

    /**
     * {@inheritdoc}
     */
    protected function fire(): int
    {
        $this->info('Starting...');

        if (!$this->settings->get('fof-drafts.enable_scheduled_drafts')) {
            $this->error($this->translator->trans('fof-drafts.console.scheduled_drafts_disabled'));

            return AbstractCommand::FAILURE;
        }

        $due = Draft::where('scheduled_for', '<=', Carbon::now())
            // A skipped draft waits for its author to see the error and reschedule it, which clears it.
            ->where(fn ($query) => $query->whereNull('scheduled_validation_error')->orWhere('scheduled_validation_error', ''))
            ->with('user')
            ->orderBy('scheduled_for')
            ->orderBy('id')
            ->get();

        /** @var array<int, true> $publishedFor */
        $publishedFor = [];

        foreach ($due as $draft) {
            try {
                if ($draft->user->cannot('user.scheduleDrafts')) {
                    $this->skip($draft, $this->translator->trans('fof-drafts.console.cannot_schedule_error'), 'its author can no longer schedule drafts');
                    continue;
                }

                $relationships = $draft->relationships;

                if (is_array($relationships) && isset($relationships['discussion']['data']['id'])) {
                    // The draft's relationships are free-form; only look up an id the discussions table can hold.
                    $discussionId = filter_var($relationships['discussion']['data']['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);

                    // process() runs the endpoint without its permission checks, so they're repeated here.
                    $discussion = $discussionId === false ? null : Discussion::whereVisibleTo($draft->user)->find($discussionId);

                    if (!$discussion || $draft->user->cannot('reply', $discussion)) {
                        $this->skip($draft, $this->translator->trans('fof-drafts.console.cannot_reply_error'), 'its author can no longer reply to discussion '.($discussionId ?: '?'));
                        continue;
                    }

                    if ($this->mustWait($draft, $publishedFor)) {
                        $this->info("Draft {$draft->id} left for the next run: its author has just posted.");
                        continue;
                    }

                    $this->info("Publishing draft reply for discussion {$discussionId}");

                    // Create a post reply using JsonApi
                    $post = $this->api->forResource(PostResource::class)
                        ->forEndpoint('create')
                        ->process([
                            'data' => [
                                'type'       => 'posts',
                                'attributes' => [
                                    'content' => $draft->content,
                                ],
                                'relationships' => [
                                    'discussion' => [
                                        'data' => [
                                            'type' => 'discussions',
                                            'id'   => (string) $discussionId,
                                        ],
                                    ],
                                ],
                            ],
                        ], [], ['actor' => $draft->user]);

                    $post->created_at = $draft->scheduled_for;
                    $post->ip_address = $draft->ip_address;
                    $post->save();
                } else {
                    if (empty(trim((string) $draft->title))) {
                        $this->skip($draft, $this->translator->trans('fof-drafts.console.no_title_error'), 'discussion title is missing');
                        continue;
                    }

                    if ($draft->user->cannot('startDiscussion')) {
                        $this->skip($draft, $this->translator->trans('fof-drafts.console.cannot_start_discussion_error'), 'its author can no longer start discussions');
                        continue;
                    }

                    if ($this->mustWait($draft, $publishedFor)) {
                        $this->info("Draft {$draft->id} left for the next run: its author has just posted.");
                        continue;
                    }

                    $this->info('Publishing draft discussion');

                    // Create a new discussion using JsonApi
                    $attributes = [
                        'title'   => $draft->title,
                        'content' => $draft->content,
                    ];

                    // Merge any extra attributes (e.g., tags, etc.) stored in the draft
                    if (is_array($draft->extra) && !empty($draft->extra)) {
                        $attributes = array_merge($attributes, $draft->extra);
                    }

                    $discussion = $this->api->forResource(DiscussionResource::class)
                        ->forEndpoint('create')
                        ->process([
                            'data' => [
                                'type'          => 'discussions',
                                'attributes'    => $attributes,
                                'relationships' => $relationships,
                            ],
                        ], [], ['actor' => $draft->user]);

                    $discussion->created_at = $draft->scheduled_for;
                    $discussion->firstPost->created_at = $draft->scheduled_for;
                    $discussion->firstPost->ip_address = $draft->ip_address;
                    $discussion->save();
                    $discussion->firstPost->save();

                    $this->info("Published draft discussion: $discussion->id");
                }
                $draft->delete();
                $publishedFor[$draft->user_id] = true;
            } catch (ValidationException $e) {
                $this->skip($draft, $e->getMessage(), $e->getMessage());
            }
        }

        $this->info('Done.');

        return AbstractCommand::SUCCESS;
    }

    /**
     * Records why the draft wasn't published, unless its author has rescheduled it since this run loaded it.
     */
    protected function skip(Draft $draft, string $error, string $reason): void
    {
        Draft::whereKey($draft->id)
            ->where('scheduled_for', $draft->scheduled_for)
            ->update(['scheduled_validation_error' => $error]);

        $this->error("Draft {$draft->id} skipped: {$reason}.");
    }

    /**
     * Core's post throttle is HTTP middleware, which process() never goes through. Published posts
     * take their schedule as their date, so a draft published earlier in this run is counted too.
     *
     * @param array<int, true> $publishedFor
     */
    protected function mustWait(Draft $draft, array $publishedFor): bool
    {
        if ($draft->user->can('postWithoutThrottle')) {
            return false;
        }

        if (isset($publishedFor[$draft->user_id])) {
            return true;
        }

        $since = Carbon::now()->subSeconds(PostCreationThrottler::$timeout);

        return Post::where('user_id', $draft->user_id)
            ->where(fn ($query) => $query->where('created_at', '>=', $since)->orWhere('edited_at', '>=', $since))
            ->exists();
    }
}
