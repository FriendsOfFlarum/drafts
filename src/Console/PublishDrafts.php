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
            ->get();

        foreach ($due as $draft) {
            try {
                $relationships = $draft->relationships;

                if (is_array($relationships) && isset($relationships['discussion']['data']['id'])) {
                    $discussionId = $relationships['discussion']['data']['id'];

                    // process() runs the endpoint without its permission checks, so they're repeated here.
                    $discussion = Discussion::whereVisibleTo($draft->user)->find($discussionId);

                    if (!$discussion || $draft->user->cannot('reply', $discussion)) {
                        $draft->scheduled_validation_error = $this->translator->trans('fof-drafts.console.cannot_reply_error');
                        $draft->save();
                        $this->error("Draft {$draft->id} skipped: its author can no longer reply to discussion {$discussionId}.");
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
                        $draft->scheduled_validation_error = $this->translator->trans('fof-drafts.console.no_title_error');
                        $draft->save();
                        $this->error("Draft {$draft->id} skipped: discussion title is missing.");
                        continue;
                    }

                    if ($draft->user->cannot('startDiscussion')) {
                        $draft->scheduled_validation_error = $this->translator->trans('fof-drafts.console.cannot_start_discussion_error');
                        $draft->save();
                        $this->error("Draft {$draft->id} skipped: its author can no longer start discussions.");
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
            } catch (ValidationException $e) {
                $draft->scheduled_validation_error = $e->getMessage();
                $draft->save();
                echo $e->getMessage();
            }
        }

        $this->info('Done.');

        return AbstractCommand::SUCCESS;
    }
}
