<?php

namespace Modules\ChecklistsApi\Tests\Feature;

use Modules\Checklists\Entities\ChecklistItem;
use Modules\ChecklistsApi\Tests\TestCase;

class ConversationEmbedTest extends TestCase
{
    public function testGetConversationEmbedsChecklistItems()
    {
        $conversation = $this->createConversation();
        $this->createItem($conversation, 'Embedded task');
        $this->createItem($conversation, 'Done task', ChecklistItem::STATUS_COMPLETED);

        $response = $this->json('GET', '/api/conversations/'.$conversation->id.'?embed=threads,checklist_items', [], $this->apiHeaders());

        $response->assertStatus(200);
        $items = $this->jsonPath($response, '_embedded.checklist_items');
        $this->assertCount(2, $items);
        $this->assertEquals('Embedded task', $items[0]['text']);
        $this->assertEquals('active', $items[0]['status']);
        $this->assertEquals('Done task', $items[1]['text']);
        $this->assertEquals('completed', $items[1]['status']);
    }

    public function testGetConversationWithoutEmbedHasNoChecklistItems()
    {
        $conversation = $this->createConversation();
        $this->createItem($conversation);

        $response = $this->json('GET', '/api/conversations/'.$conversation->id, [], $this->apiHeaders());

        $response->assertStatus(200);
        $this->assertArrayNotHasKey('checklist_items', $this->jsonPath($response, '_embedded'));
    }

    public function testListConversationsEmbedsChecklistItemsPerConversation()
    {
        $mailbox = $this->createMailbox();
        $withItems = $this->createConversation($mailbox);
        $withoutItems = $this->createConversation($mailbox);
        $this->createItem($withItems, 'List embed task');

        $response = $this->json('GET', '/api/conversations?embed=checklist_items&pageSize=200', [], $this->apiHeaders());

        $response->assertStatus(200);
        $conversations = collect($this->jsonPath($response, '_embedded.conversations'))->keyBy('id');

        $this->assertTrue($conversations->has($withItems->id));
        $this->assertTrue($conversations->has($withoutItems->id));

        $items = $conversations[$withItems->id]['_embedded']['checklist_items'];
        $this->assertCount(1, $items);
        $this->assertEquals('List embed task', $items[0]['text']);

        $this->assertEquals([], $conversations[$withoutItems->id]['_embedded']['checklist_items']);
    }
}
