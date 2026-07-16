<?php

namespace Modules\ChecklistsApi\Tests\Feature;

use App\Customer;
use Modules\Checklists\Entities\ChecklistItem;
use Modules\ChecklistsApi\Tests\TestCase;

class ConversationWriteParamTest extends TestCase
{
    public function testUpdateConversationCreatesItems()
    {
        $conversation = $this->createConversation();

        $this->json('PUT', '/api/conversations/'.$conversation->id, [
            'checklistItems' => [
                ['text' => 'Created via PUT'],
                ['text' => 'Created completed', 'completed' => true],
            ],
        ], $this->apiHeaders())
            ->assertStatus(204);

        $items = ChecklistItem::where('conversation_id', $conversation->id)->orderBy('id')->get();
        $this->assertCount(2, $items);
        $this->assertEquals('Created via PUT', $items[0]->text);
        $this->assertEquals(ChecklistItem::STATUS_ACTIVE, $items[0]->status);
        $this->assertEquals('Created completed', $items[1]->text);
        $this->assertEquals(ChecklistItem::STATUS_COMPLETED, $items[1]->status);
    }

    public function testUpdateConversationUpdatesAndDeletesItems()
    {
        $conversation = $this->createConversation();
        $toUpdate = $this->createItem($conversation, 'Old');
        $toDelete = $this->createItem($conversation, 'Remove me');

        $this->json('PUT', '/api/conversations/'.$conversation->id, [
            'checklistItems' => [
                ['id' => $toUpdate->id, 'text' => 'Updated', 'completed' => true],
                ['id' => $toDelete->id, 'delete' => true],
            ],
        ], $this->apiHeaders())
            ->assertStatus(204);

        $fresh = ChecklistItem::find($toUpdate->id);
        $this->assertEquals('Updated', $fresh->text);
        $this->assertEquals(ChecklistItem::STATUS_COMPLETED, $fresh->status);
        $this->assertNull(ChecklistItem::find($toDelete->id));
    }

    public function testUpdateConversationSkipsForeignAndInvalidEntries()
    {
        $conversation = $this->createConversation();
        $other = $this->createConversation();
        $foreign = $this->createItem($other, 'Foreign');

        $this->json('PUT', '/api/conversations/'.$conversation->id, [
            'checklistItems' => [
                ['id' => $foreign->id, 'text' => 'Hijacked'],   // item of another conversation
                ['id' => 999999999, 'delete' => true],          // unknown id
                ['text' => ''],                                 // no text
            ],
        ], $this->apiHeaders())
            ->assertStatus(204);

        $this->assertEquals('Foreign', ChecklistItem::find($foreign->id)->text);
        $this->assertEquals(0, ChecklistItem::where('conversation_id', $conversation->id)->count());
    }

    public function testCreateConversationWithChecklistItems()
    {
        // No Bus::fake() here: this Laravel version's BusFake breaks the
        // sync-queued listeners fired by the conversation create flow.
        $mailbox = $this->createMailbox();
        $customer = factory(Customer::class)->create();
        $email = 'checklist.write.param@example.com';
        $customer->addEmail($email);

        $response = $this->json('POST', '/api/conversations', [
            'type'      => 'email',
            'mailboxId' => $mailbox->id,
            'subject'   => 'With checklist',
            'customer'  => ['email' => $email],
            'threads'   => [
                ['type' => 'customer', 'text' => 'Hello', 'customer' => ['email' => $email]],
            ],
            'checklistItems' => [
                ['text' => 'From create'],
                ['text' => 'Done on create', 'completed' => true],
            ],
        ], $this->apiHeaders());

        $response->assertStatus(201);
        $conversationId = $this->jsonPath($response, 'id');
        $this->assertNotEmpty($conversationId);

        $items = ChecklistItem::where('conversation_id', $conversationId)->orderBy('id')->get();
        $this->assertCount(2, $items);
        $this->assertEquals('From create', $items[0]->text);
        $this->assertEquals(ChecklistItem::STATUS_ACTIVE, $items[0]->status);
        $this->assertEquals('Done on create', $items[1]->text);
        $this->assertEquals(ChecklistItem::STATUS_COMPLETED, $items[1]->status);
    }
}
