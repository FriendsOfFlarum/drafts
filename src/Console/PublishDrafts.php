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
use Closure;
use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Api\JsonApi;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Resource\PostResource;
use Flarum\Console\AbstractCommand;
use Flarum\Discussion\Discussion;
use Flarum\Foundation\ErrorHandling\HandledError;
use Flarum\Foundation\ErrorHandling\Registry;
use Flarum\Foundation\ErrorHandling\Reporter;
use Flarum\Foundation\KnownError;
use Flarum\Http\RequestUtil;
use Flarum\Post\Event\Saving;
use Flarum\Post\Post;
use Flarum\Post\PostCreationThrottler;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\Drafts\Draft;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Arr;
use Laminas\Diactoros\ServerRequestFactory;
use ReflectionClass;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use Tobyz\JsonApiServer\Exception\ErrorProvider;
use Tobyz\JsonApiServer\Schema\Field\Attribute;

class PublishDrafts extends AbstractCommand
{
    protected ?User $author = null;

    protected ?Post $post = null;

    public function __construct(protected JsonApi $api, protected SettingsRepositoryInterface $settings, protected TranslatorInterface $translator, protected Registry $errors, protected Dispatcher $events, protected Container $container)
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

        // Matched by the actor instance a draft is published as, which core passes on to a discussion's first post.
        $this->events->listen(Saving::class, function (Saving $event): void {
            if ($event->actor === $this->author && !$event->post->exists) {
                $this->post ??= $event->post;
            }
        });

        /** @var array<int, bool> $mustWait */
        $mustWait = [];
        $failed = false;
        $reported = [];

        foreach ($due as $draft) {
            try {
                if ($draft->user->cannot('user.scheduleDrafts')) {
                    $this->skip($draft, $this->translator->trans('fof-drafts.console.cannot_schedule_error'), 'its author can no longer schedule drafts');
                    continue;
                }

                // Checked before the per-draft lookups, so an author's backlog costs one draft's checks per run.
                if ($mustWait[$draft->user_id] ?? false) {
                    $this->info("Draft {$draft->id} left for the next run: its author has just posted.");
                    continue;
                }

                $relationships = $draft->relationships ?: [];

                if (is_array($relationships) && isset($relationships['discussion']['data']['id'])) {
                    // The draft's relationships are free-form; only look up an id the discussions table can hold.
                    $discussionId = filter_var($relationships['discussion']['data']['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);

                    // process() runs the endpoint without its permission checks, so they're repeated here.
                    $discussion = $discussionId === false ? null : Discussion::whereVisibleTo($draft->user)->find($discussionId);

                    if (!$discussion || $draft->user->cannot('reply', $discussion)) {
                        $this->skip($draft, $this->translator->trans('fof-drafts.console.cannot_reply_error'), 'its author can no longer reply to discussion '.($discussionId ?: '?'));
                        continue;
                    }

                    if ($mustWait[$draft->user_id] ??= $this->mustWait($draft)) {
                        $this->info("Draft {$draft->id} left for the next run: its author has just posted.");
                        continue;
                    }

                    $this->info("Publishing draft reply for discussion {$discussionId}");

                    $errors = $this->publish($draft, fn () => $this->api->forResource(PostResource::class)
                        ->forEndpoint('create')
                        ->process([
                            'data' => [
                                'type'       => 'posts',
                                'attributes' => $this->attributesFor($draft, PostResource::class, [
                                    'content' => $draft->content,
                                ]),
                                'relationships' => [
                                    'discussion' => [
                                        'data' => [
                                            'type' => 'discussions',
                                            'id'   => (string) $discussionId,
                                        ],
                                    ],
                                ],
                            ],
                        ], [], ['actor' => $draft->user]));
                } else {
                    if (empty(trim((string) $draft->title))) {
                        $this->skip($draft, $this->translator->trans('fof-drafts.console.no_title_error'), 'discussion title is missing');
                        continue;
                    }

                    if ($draft->user->cannot('startDiscussion')) {
                        $this->skip($draft, $this->translator->trans('fof-drafts.console.cannot_start_discussion_error'), 'its author can no longer start discussions');
                        continue;
                    }

                    if ($mustWait[$draft->user_id] ??= $this->mustWait($draft)) {
                        $this->info("Draft {$draft->id} left for the next run: its author has just posted.");
                        continue;
                    }

                    $this->info('Publishing draft discussion');

                    $attributes = $this->attributesFor($draft, DiscussionResource::class, [
                        'title'   => $draft->title,
                        'content' => $draft->content,
                    ]);

                    $errors = $this->publish($draft, fn () => $this->api->forResource(DiscussionResource::class)
                        ->forEndpoint('create')
                        ->process([
                            'data' => [
                                'type'          => 'discussions',
                                'attributes'    => $attributes,
                                'relationships' => $relationships,
                            ],
                        ], [], ['actor' => $draft->user])
                        ->firstPost);

                    $this->info("Published draft discussion: {$this->post->discussion_id}");
                }

                $mustWait[$draft->user_id] = !$draft->user->can('postWithoutThrottle');

                foreach ($errors as $error) {
                    $this->error("Draft {$draft->id} published, then failed: {$this->describeError($error)}");

                    $this->report($error);

                    $failed = $failed || $this->errors->handle($error)->getStatusCode() >= 500;
                }
            } catch (Throwable $e) {
                $handled = $this->errors->handle($e);

                // A server error isn't the author's to fix, so it isn't recorded and the draft is retried next run.
                if ($handled->getStatusCode() >= 500) {
                    $this->error("Draft {$draft->id} failed: {$this->describeError($e)}");
                    $failed = true;

                    // Retried every run, so an author's broken drafts would otherwise flood the log.
                    if (!isset($reported[$draft->user_id])) {
                        $this->report($e);
                        $reported[$draft->user_id] = true;
                    }

                    continue;
                }

                $this->skip($draft, $this->messageForAuthor($handled), $this->describeError($e));
            }
        }

        if ($failed) {
            return AbstractCommand::FAILURE;
        }

        $this->info('Done.');

        return AbstractCommand::SUCCESS;
    }

    /**
     * Cron discards the console output by default, and a post that was kept leaves no draft to show the error on.
     */
    protected function report(Throwable $error): void
    {
        try {
            /** @var iterable<Reporter> $reporters created one by one as they're iterated */
            $reporters = $this->container->tagged(Reporter::class);

            foreach ($reporters as $reporter) {
                try {
                    $reporter->report($error);
                } catch (Throwable $e) {
                    $this->reportingFailed($e);
                }
            }
        } catch (Throwable $e) {
            $this->reportingFailed($e);
        }
    }

    protected function reportingFailed(Throwable $e): void
    {
        $this->error("The error could not be reported: {$this->describeError($e)}");
    }

    /**
     * A post saved before something failed stays, as it does when posted by hand: the draft is deleted and
     * the failures returned. Otherwise the failure is thrown and the draft is left as it is.
     *
     * @param Closure(): Post $create
     *
     * @return list<Throwable>
     */
    protected function publish(Draft $draft, Closure $create): array
    {
        $this->author = $draft->user;
        $this->post = null;
        $errors = [];

        try {
            $post = $create();
        } catch (Throwable $error) {
            /** @var Post|null $post set by the Saving listener while $create() ran */
            $post = $this->post;

            // A failure inside core's transaction around a discussion rolls its first post back; the model still reads as saved.
            if (!$post?->exists || !Post::whereKey($post->getKey())->useWritePdo()->exists()) {
                throw $error;
            }

            $errors[] = $error;
        } finally {
            $this->author = null;
        }

        $this->post = $post;

        $post->ip_address = $draft->ip_address;

        // The draft first: while it exists, it is due to be posted again.
        foreach ([$draft->delete(...), $post->save(...)] as $step) {
            try {
                $step();
            } catch (Throwable $e) {
                $errors[] = $e;
            }
        }

        return $errors;
    }

    /**
     * The draft's own columns win over `extra`.
     *
     * Keys the author may not write are dropped: rescheduling leaves `extra` as it is, so a
     * disabled extension or a lost permission would otherwise fail the draft on every run.
     * Posts are dated when they're published, so `createdAt` is never replayed.
     *
     * @param class-string<DiscussionResource|PostResource> $resourceClass
     * @param array<string, mixed>                          $own
     *
     * @return array<string, mixed>
     */
    protected function attributesFor(Draft $draft, string $resourceClass, array $own): array
    {
        $extra = $draft->extra;

        if (!is_array($extra) || $extra === []) {
            return $own;
        }

        unset($extra['createdAt']);

        return array_merge(array_intersect_key($extra, $this->writableAttributesOf($resourceClass, $draft->user)), $own);
    }

    /**
     * The create endpoint's own writability check, run ahead of it for the draft's author.
     *
     * @param class-string<DiscussionResource|PostResource> $resourceClass
     *
     * @return array<string, true>
     */
    protected function writableAttributesOf(string $resourceClass, User $actor): array
    {
        /** @var DiscussionResource|PostResource $resource */
        $resource = $this->api->getResource($resourceClass);

        /** @var Endpoint $create */
        $create = Arr::first($resource->resolveEndpoints(), fn (Endpoint $endpoint) => $endpoint->name === 'create');

        $context = (new Context($this->api, RequestUtil::withActor(ServerRequestFactory::fromGlobals(), $actor)))
            ->withCollection($resource)
            ->withResource($resource)
            ->withEndpoint($create);
        $context = $context->withModel($resource->newModel($context));

        $names = [];

        foreach ($context->fields($resource) as $field) {
            // A relationship's name is still unknown at the attributes location.
            if ($field instanceof Attribute && $field->isWritable($context->withField($field))) {
                $names[$field->name] = true;
            }
        }

        return $names;
    }

    /**
     * Validation messages are already written for the author; anything else is named by its HTTP status.
     */
    protected function messageForAuthor(HandledError $handled): string
    {
        if ($handled->getStatusCode() === 422) {
            $details = array_filter(array_map(fn (array $error) => (string) ($error['detail'] ?? ''), $handled->getDetails()));

            if ($details !== []) {
                return implode("\n", $details);
            }
        }

        return $this->translator->trans(match ($handled->getStatusCode()) {
            403     => 'fof-drafts.console.permission_denied_error',
            404     => 'fof-drafts.console.not_found_error',
            default => 'fof-drafts.console.publish_failed_error',
        });
    }

    /**
     * For the console. UnprocessableEntityException::getMessage() is a print_r() dump.
     */
    protected function describeError(Throwable $e): string
    {
        if ($e instanceof ErrorProvider) {
            $parts = [];

            foreach ($e->getJsonApiErrors() as $error) {
                $text = (string) ($error['detail'] ?? $error['title'] ?? '');
                $pointer = $error['source']['pointer'] ?? null;

                if ($pointer !== null) {
                    $text = $text === '' ? (string) $pointer : "{$pointer}: {$text}";
                }

                if ($text !== '') {
                    $parts[] = $text;
                }
            }

            if ($parts !== []) {
                return implode('; ', $parts);
            }
        }

        $message = trim($e->getMessage());

        if ($message !== '') {
            return $message;
        }

        // KnownError instances such as PermissionDeniedException carry no message.
        return $e instanceof KnownError
            ? $e->getType()
            : (new ReflectionClass($e))->getShortName();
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
     * Error text can quote names from a draft, which the console would read as formatting tags or control codes.
     */
    protected function error(string $message): void
    {
        $line = (string) preg_replace('/(?:[\x00-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xA8\xA9])+/', ' ', $message);

        parent::error(OutputFormatter::escape($line));
    }

    /**
     * Mirrors core's PostCreationThrottler, which is HTTP middleware that process() never goes through.
     */
    protected function mustWait(Draft $draft): bool
    {
        if ($draft->user->can('postWithoutThrottle')) {
            return false;
        }

        $since = Carbon::now()->subSeconds(PostCreationThrottler::$timeout);

        return Post::where('user_id', $draft->user_id)
            ->where(fn ($query) => $query->where('created_at', '>=', $since)->orWhere('edited_at', '>=', $since))
            ->exists();
    }
}
