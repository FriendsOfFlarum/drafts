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
        $this->assertNull($this->database()->table('drafts')->where('id', 1)->value('scheduled_for'));
    }

    #[Test]
    public function can_schedule_a_draft_in_the_future(): void
    {
        $response = $this->schedule(Carbon::now()->addDay()->toIso8601String());

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function can_schedule_for_the_current_minute(): void
    {
        // The schedule dialog works in whole minutes and may have been open a while.
        $response = $this->schedule(Carbon::now()->startOfMinute()->subMinute()->toIso8601String());

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function can_unschedule_a_draft(): void
    {
        $response = $this->schedule(null);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }
}
