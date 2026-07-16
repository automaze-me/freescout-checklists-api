<?php

namespace Modules\ChecklistsApi\Tests\Feature;

use Modules\Checklists\Entities\ChecklistItem;
use Modules\ChecklistsApi\Tests\TestCase;

class ChecklistItemsEndpointsTest extends TestCase
{
    public function testRequestsWithoutApiKeyAreRejected()
    {
        $conversation = $this->createConversation();

        $this->json('GET', '/api/conversations/'.$conversation->id.'/checklist_items')
            ->assertStatus(401);
    }

    public function testListReturnsItemsOfTheConversation()
    {
        $conversation = $this->createConversation();
        $other = $this->createConversation();
        $this->createItem($conversation, 'First task');
        $this->createItem($conversation, 'Second task', ChecklistItem::STATUS_COMPLETED);
        $this->createItem($other, 'Foreign task');

        $response = $this->json('GET', '/api/conversations/'.$conversation->id.'/checklist_items', [], $this->apiHeaders());

        $response->assertStatus(200);
        $items = $this->jsonPath($response, '_embedded.checklist_items');
        $this->assertCount(2, $items);
        $this->assertEquals('First task', $items[0]['text']);
        $this->assertEquals('active', $items[0]['status']);
        $this->assertEquals('Second task', $items[1]['text']);
        $this->assertEquals('completed', $items[1]['status']);
    }

    public function testListOfUnknownConversationReturns404()
    {
        $this->json('GET', '/api/conversations/999999999/checklist_items', [], $this->apiHeaders())
            ->assertStatus(404);
    }

    public function testCreateItem()
    {
        $conversation = $this->createConversation();

        $response = $this->json('POST', '/api/conversations/'.$conversation->id.'/checklist_items', [
            'text' => 'Call the customer',
        ], $this->apiHeaders());

        $response->assertStatus(201);
        $this->assertJsonFields([
            'conversationId'           => $conversation->id,
            'text'                     => 'Call the customer',
            'status'                   => 'active',
            'linkedConversationId'     => null,
            'linkedConversationNumber' => null,
        ], $response);

        $this->assertEquals(1, ChecklistItem::where([
            'conversation_id' => $conversation->id,
            'text'            => 'Call the customer',
            'status'          => ChecklistItem::STATUS_ACTIVE,
        ])->count());
    }

    public function testCreateCompletedItem()
    {
        $conversation = $this->createConversation();

        $response = $this->json('POST', '/api/conversations/'.$conversation->id.'/checklist_items', [
            'text'      => 'Already done',
            'completed' => true,
        ], $this->apiHeaders());

        $response->assertStatus(201);
        $this->assertJsonFields(['status' => 'completed'], $response);
    }

    public function testCreateWithoutTextReturns400()
    {
        $conversation = $this->createConversation();

        $this->json('POST', '/api/conversations/'.$conversation->id.'/checklist_items', [], $this->apiHeaders())
            ->assertStatus(400);

        $this->assertEquals(0, ChecklistItem::where('conversation_id', $conversation->id)->count());
    }

    public function testCreateOnUnknownConversationReturns404()
    {
        $this->json('POST', '/api/conversations/999999999/checklist_items', [
            'text' => 'Orphan',
        ], $this->apiHeaders())
            ->assertStatus(404);
    }

    public function testUpdateStatusAndText()
    {
        $conversation = $this->createConversation();
        $item = $this->createItem($conversation, 'Old text');

        $response = $this->json('PUT', '/api/conversations/'.$conversation->id.'/checklist_items/'.$item->id, [
            'text'      => 'New text',
            'completed' => true,
        ], $this->apiHeaders());

        $response->assertStatus(200);
        $this->assertJsonFields(['text' => 'New text', 'status' => 'completed'], $response);

        $fresh = ChecklistItem::find($item->id);
        $this->assertEquals('New text', $fresh->text);
        $this->assertEquals(ChecklistItem::STATUS_COMPLETED, $fresh->status);
    }

    public function testUpdateAcceptsStatusStrings()
    {
        $conversation = $this->createConversation();
        $item = $this->createItem($conversation, 'Task', ChecklistItem::STATUS_COMPLETED);

        $response = $this->json('PUT', '/api/conversations/'.$conversation->id.'/checklist_items/'.$item->id, [
            'status' => 'active',
        ], $this->apiHeaders());

        $response->assertStatus(200);
        $this->assertJsonFields(['status' => 'active'], $response);
    }

    public function testUpdateWithBlankTextLeavesTextUnchanged()
    {
        // The framework's ConvertEmptyStringsToNull middleware turns blank
        // strings into null, so blank text means "not provided": the text
        // cannot be blanked out and stays unchanged.
        $conversation = $this->createConversation();
        $item = $this->createItem($conversation, 'Keep me');

        $this->json('PUT', '/api/conversations/'.$conversation->id.'/checklist_items/'.$item->id, [
            'text'      => '  ',
            'completed' => true,
        ], $this->apiHeaders())
            ->assertStatus(200);

        $fresh = ChecklistItem::find($item->id);
        $this->assertEquals('Keep me', $fresh->text);
        $this->assertEquals(ChecklistItem::STATUS_COMPLETED, $fresh->status);
    }

    public function testLinkAndUnlinkConversation()
    {
        $conversation = $this->createConversation();
        $linked = $this->createConversation();
        $item = $this->createItem($conversation);

        $response = $this->json('PUT', '/api/conversations/'.$conversation->id.'/checklist_items/'.$item->id, [
            'linkedConversationNumber' => $linked->number,
        ], $this->apiHeaders());

        $response->assertStatus(200);
        $this->assertJsonFields([
            'linkedConversationId'     => $linked->id,
            'linkedConversationNumber' => $linked->number,
        ], $response);

        $response = $this->json('PUT', '/api/conversations/'.$conversation->id.'/checklist_items/'.$item->id, [
            'linkedConversationNumber' => 0,
        ], $this->apiHeaders());

        $response->assertStatus(200);
        $this->assertJsonFields([
            'linkedConversationId'     => null,
            'linkedConversationNumber' => null,
        ], $response);
    }

    public function testLinkToUnknownConversationNumberReturns400()
    {
        $conversation = $this->createConversation();
        $item = $this->createItem($conversation);

        $this->json('PUT', '/api/conversations/'.$conversation->id.'/checklist_items/'.$item->id, [
            'linkedConversationNumber' => 999999999,
        ], $this->apiHeaders())
            ->assertStatus(400);
    }

    public function testUpdateItemOfAnotherConversationReturns404()
    {
        $conversation = $this->createConversation();
        $other = $this->createConversation();
        $item = $this->createItem($other);

        $this->json('PUT', '/api/conversations/'.$conversation->id.'/checklist_items/'.$item->id, [
            'completed' => true,
        ], $this->apiHeaders())
            ->assertStatus(404);

        $this->assertEquals(ChecklistItem::STATUS_ACTIVE, ChecklistItem::find($item->id)->status);
    }

    public function testDeleteItem()
    {
        $conversation = $this->createConversation();
        $item = $this->createItem($conversation);

        $this->json('DELETE', '/api/conversations/'.$conversation->id.'/checklist_items/'.$item->id, [], $this->apiHeaders())
            ->assertStatus(204);

        $this->assertNull(ChecklistItem::find($item->id));
    }

    public function testDeleteItemOfAnotherConversationReturns404()
    {
        $conversation = $this->createConversation();
        $other = $this->createConversation();
        $item = $this->createItem($other);

        $this->json('DELETE', '/api/conversations/'.$conversation->id.'/checklist_items/'.$item->id, [], $this->apiHeaders())
            ->assertStatus(404);

        $this->assertNotNull(ChecklistItem::find($item->id));
    }
}
