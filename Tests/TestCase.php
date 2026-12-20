<?php

namespace Modules\ChecklistsApi\Tests;

use App\Conversation;
use App\Mailbox;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Checklists\Entities\ChecklistItem;
use Tests\TestCase as CoreTestCase;

abstract class TestCase extends CoreTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Never run against a non-testing database: a cached config
        // (bootstrap/cache/config.php) silently overrides the DB_CONNECTION
        // env from phpunit.xml and would point the tests at the live DB.
        if (config('database.default') !== 'testing') {
            $this->fail(
                'Tests must run on the "testing" DB connection but "'.config('database.default').'" is active. '
                .'Run "php artisan config:clear" and try again.'
            );
        }

        if (!\Module::isActive('apiwebhooks') || !\Module::isActive('checklists') || !\Module::isActive('checklistsapi')) {
            $this->markTestSkipped(
                'The apiwebhooks, checklists and checklistsapi modules must be active '
                .'in the modules table of the testing database.'
            );
        }

        // The API & Webhooks module caches webhooks in a static property for
        // the process lifetime; reset it so tests see their own webhooks.
        \ApiWebhooks::clearWebhooksCache();
    }

    /**
     * Headers authenticating a request against the API & Webhooks middleware.
     */
    protected function apiHeaders()
    {
        return ['X-FreeScout-API-Key' => \ApiWebhooks::getApiKey()];
    }

    /**
     * TestResponse::assertJson() relies on assertArraySubset() which no longer
     * exists in the PHPUnit version shipped with FreeScout, and this Laravel
     * version's TestResponse::json() accepts no key — compare fields one by
     * one on the decoded body instead. Keys may use dot notation.
     */
    protected function assertJsonFields(array $expected, $response)
    {
        $data = $response->json();
        foreach ($expected as $key => $value) {
            $this->assertEquals($value, data_get($data, $key), 'JSON field "'.$key.'"');
        }
    }

    /**
     * A value from the decoded JSON response body (dot notation supported).
     */
    protected function jsonPath($response, $key)
    {
        return data_get($response->json(), $key);
    }

    protected function createMailbox()
    {
        return factory(Mailbox::class)->create();
    }

    protected function createConversation(?Mailbox $mailbox = null)
    {
        $mailbox = $mailbox ?: $this->createMailbox();
        $user = factory(User::class)->create();

        return factory(Conversation::class)->create([
            'mailbox_id'         => $mailbox->id,
            'created_by_user_id' => $user->id,
        ]);
    }

    protected function createItem(Conversation $conversation, $text = 'Test task', $status = ChecklistItem::STATUS_ACTIVE)
    {
        $item = new ChecklistItem();
        $item->conversation_id = $conversation->id;
        $item->text = $text;
        $item->status = $status;
        $item->linked_conversation_id = 0;
        $item->linked_conversation_number = 0;
        $item->save();

        return $item;
    }

    protected function createWebhook(array $events, ?array $mailboxes = null)
    {
        $webhook = new \Modules\ApiWebhooks\Entities\Webhook();
        $webhook->url = 'http://webhook.test/hook';
        $webhook->events = $events;
        $webhook->mailboxes = $mailboxes;
        $webhook->save();

        \ApiWebhooks::clearWebhooksCache();

        return $webhook;
    }
}
