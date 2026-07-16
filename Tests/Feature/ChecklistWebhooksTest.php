<?php

namespace Modules\ChecklistsApi\Tests\Feature;

use App\Jobs\TriggerAction;
use Illuminate\Support\Facades\Bus;
use Modules\Checklists\Entities\ChecklistItem;
use Modules\ChecklistsApi\Tests\TestCase;

class ChecklistWebhooksTest extends TestCase
{
    const EVENTS = [
        'checklist.item.created',
        'checklist.item.updated',
        'checklist.item.deleted',
    ];

    public function testChecklistEventsAreRegistered()
    {
        $events = \Modules\ApiWebhooks\Entities\Webhook::getAllEvents();

        foreach (self::EVENTS as $event) {
            $this->assertContains($event, $events);
        }
    }

    public function testItemCreatedFiresWebhook()
    {
        $conversation = $this->createConversation();
        $webhook = $this->createWebhook(self::EVENTS);
        Bus::fake();

        $item = $this->createItem($conversation, 'New task');

        Bus::assertDispatched(TriggerAction::class, function ($job) use ($webhook, $item) {
            if ($job->action !== 'webhook.run' || $job->params[1] !== 'checklist.item.created') {
                return false;
            }
            $payload = $job->params[2]->checklistsapi_payload;
            return $job->params[0]->id === $webhook->id
                && $payload['id'] === $item->id
                && $payload['conversationId'] === $item->conversation_id
                && $payload['text'] === 'New task'
                && $payload['status'] === 'active';
        });
    }

    public function testItemUpdatedFiresWebhookWithChangedFields()
    {
        $conversation = $this->createConversation();
        $item = $this->createItem($conversation, 'Old text');
        $this->createWebhook(self::EVENTS);
        Bus::fake();

        $item->text = 'New text';
        $item->status = ChecklistItem::STATUS_COMPLETED;
        $item->save();

        Bus::assertDispatched(TriggerAction::class, function ($job) {
            if ($job->action !== 'webhook.run' || $job->params[1] !== 'checklist.item.updated') {
                return false;
            }
            $payload = $job->params[2]->checklistsapi_payload;
            $changed = $payload['changedFields'];
            sort($changed);
            return $payload['text'] === 'New text'
                && $payload['status'] === 'completed'
                && $changed === ['status', 'text'];
        });
    }

    public function testSavingWithoutChangesFiresNoWebhook()
    {
        $conversation = $this->createConversation();
        $item = $this->createItem($conversation);
        $this->createWebhook(self::EVENTS);
        Bus::fake();

        $item->save();

        Bus::assertNotDispatched(TriggerAction::class);
    }

    public function testItemDeletedFiresWebhookWithSnapshotPayload()
    {
        $conversation = $this->createConversation();
        $item = $this->createItem($conversation, 'Doomed task', ChecklistItem::STATUS_COMPLETED);
        $this->createWebhook(self::EVENTS);
        Bus::fake();

        $item->delete();

        // The payload must be a plain snapshot: the queued job re-fetches
        // Eloquent models (SerializesModels) which would fail for a deleted row.
        Bus::assertDispatched(TriggerAction::class, function ($job) use ($item) {
            if ($job->action !== 'webhook.run' || $job->params[1] !== 'checklist.item.deleted') {
                return false;
            }
            $payload = $job->params[2]->checklistsapi_payload;
            return $job->params[2] instanceof \stdClass
                && $payload['id'] === $item->id
                && $payload['text'] === 'Doomed task'
                && $payload['status'] === 'completed';
        });
    }

    public function testNoWebhookSubscribedFiresNothing()
    {
        $conversation = $this->createConversation();
        $this->createWebhook(['convo.status']);
        Bus::fake();

        $this->createItem($conversation);

        Bus::assertNotDispatched(TriggerAction::class);
    }

    public function testMailboxRestrictionIsHonored()
    {
        $mailbox = $this->createMailbox();
        $otherMailbox = $this->createMailbox();
        $conversation = $this->createConversation($mailbox);

        $this->createWebhook(self::EVENTS, [$otherMailbox->id]);
        Bus::fake();

        $this->createItem($conversation);

        Bus::assertNotDispatched(TriggerAction::class);
    }

    public function testMatchingMailboxRestrictionFires()
    {
        $mailbox = $this->createMailbox();
        $conversation = $this->createConversation($mailbox);

        $this->createWebhook(self::EVENTS, [$mailbox->id]);
        Bus::fake();

        $this->createItem($conversation);

        Bus::assertDispatched(TriggerAction::class, function ($job) {
            return $job->action === 'webhook.run'
                && $job->params[1] === 'checklist.item.created';
        });
    }

    public function testChecklistPayloadFilterFormatsItemEvents()
    {
        $conversation = $this->createConversation();
        $item = $this->createItem($conversation, 'Filter test');

        $data = new \stdClass();
        $data->checklistsapi_payload = \Modules\ChecklistsApi\Providers\ChecklistsApiServiceProvider::formatChecklistItem($item);

        // Webhook::run() passes null params for unknown entities; the module's
        // filter must turn the snapshot object into the request payload.
        $params = \Eventy::filter('apiwebhooks.webhook.before_run', null, 'checklist.item.created', $data);

        $this->assertEquals($item->id, $params['id']);
        $this->assertEquals('Filter test', $params['text']);
    }

    public function testConversationWebhookPayloadsEmbedChecklistItems()
    {
        $conversation = $this->createConversation();
        $this->createItem($conversation, 'Embedded in payload');

        $params = ['id' => $conversation->id, '_embedded' => ['threads' => []]];
        $params = \Eventy::filter('apiwebhooks.webhook.before_run', $params, 'convo.status', $conversation);

        $this->assertCount(1, $params['_embedded']['checklist_items']);
        $this->assertEquals('Embedded in payload', $params['_embedded']['checklist_items'][0]['text']);
    }
}
