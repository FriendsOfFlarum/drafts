<?php

/*
 * This file is part of fof/drafts.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Drafts\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class ScheduleDraftTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-drafts');

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
            ],
            'group_permission' => [
                ['group_id' => 3, 'permission' => 'user.saveDrafts'],
                ['group_id' => 3, 'permission' => 'user.scheduleDrafts'],
            ],
            'drafts' => [
                [
                    'id'                         => 1,
                    'user_id'                    => 2,
                    'title'                      => 'A discussion',
                    'content'                    => 'Body',
                    'relationships'              => '{}',
                    'extra'                      => null,
                    'ip_address'                 => '127.0.0.1',
                    'scheduled_validation_error' => '',
                    'updated_at'                 => '2026-01-01 00:00:00',
                ],
            ],
        ]);
    }

    private function schedule(?string $scheduledFor): ResponseInterface
    {
        return $this->send($this->request('PATCH', '/api/drafts/1', [
            'authenticatedAs' => 2,
            'json'            => ['data' => ['type' => 'drafts', 'id' => '1', 'attributes' => ['scheduledFor' => $scheduledFor]]],
        ]));
    }

    #[Test]
    public function cannot_schedule_a_draft_in_the_past(): void
    {
        $response = $this->schedule(Carbon::now()->subDay()->toIso8601String());

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(
            $this->app()->getContainer()->make(TranslatorInterface::class)->trans('fof-drafts.api.scheduled_in_past_error'),
            json_decode((string) $response->getBody(), true)['errors'][0]['detail'] ?? null
        );
        $this->assertNull($this->database()->table('drafts')->where('id', 1)->value('scheduled_for'));
    }

    #[Test]
    public function can_schedule_a_draft_in_the_future(): void
    {
        $response = $this->schedule('2099-06-01T12:00:00+00:00');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('2099-06-01 12:00:00', $this->database()->table('drafts')->where('id', 1)->value('scheduled_for'));
    }

    #[Test]
    public function allows_a_minute_of_slack_for_the_dialog(): void
    {
        Carbon::setTestNow('2026-06-01 12:00:30');

        $this->assertSame(200, $this->schedule('2026-06-01T11:59:00+00:00')->getStatusCode());
        $this->assertSame(422, $this->schedule('2026-06-01T11:58:59+00:00')->getStatusCode());
    }

    #[Test]
    public function can_unschedule_a_draft(): void
    {
        $this->database()->table('drafts')->where('id', 1)->update(['scheduled_for' => Carbon::now()->addDay()]);

        $response = $this->schedule(null);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull($this->database()->table('drafts')->where('id', 1)->value('scheduled_for'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }
}
