<?php

namespace Modules\ChecklistsApi\Http\Controllers;

use App\Conversation;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Checklists\Entities\ChecklistItem;
use Modules\ChecklistsApi\Providers\ChecklistsApiServiceProvider as ChecklistsApi;

class ChecklistsApiController extends Controller
{
    const STATUS_CREATED = 201;
    const STATUS_NO_CONTENT = 204;
    const STATUS_BAD_REQUEST = 400;
    const STATUS_NOT_FOUND = 404;

    /**
     * List checklist items of a conversation.
     *
     * GET /api/conversations/{conversationId}/checklist_items
     */
    public function listItems(Request $request, $conversationId)
    {
        // Laravel automatically adds HEAD to the get() routes,
        // so we need to check it manually.
        if (!$request->isMethod('get')) {
            return $this->methodNotAllowed();
        }

        $conversation = $this->findConversation($conversationId, $request);
        if (!$conversation) {
            return $this->getApiResponse(self::getErrorBody('Not Found'), self::STATUS_NOT_FOUND);
        }

        return $this->getApiResponse([
            '_embedded' => [
                'checklist_items' => ChecklistsApi::conversationItems($conversation->id),
            ],
        ]);
    }

    /**
     * Create a checklist item.
     *
     * POST /api/conversations/{conversationId}/checklist_items
     * Parameters: text (required), completed or status (optional).
     */
    public function createItem(Request $request, $conversationId)
    {
        $conversation = $this->findConversation($conversationId, $request);
        if (!$conversation) {
            return $this->getApiResponse(self::getErrorBody('Not Found'), self::STATUS_NOT_FOUND);
        }

        $text = trim((string)$request->input('text'));
        if ($text === '') {
            return $this->getErrorResponse('text parameter is required.', 'text');
        }

        $item = new ChecklistItem();
        $item->conversation_id = $conversation->id;
        $item->text = $text;
        $item->linked_conversation_id = 0;
        $item->linked_conversation_number = 0;
        $status = ChecklistsApi::statusFromData($request->all());
        if ($status !== null) {
            $item->status = $status;
        }
        $item->save();

        return $this->getApiResponse(ChecklistsApi::formatChecklistItem($item), self::STATUS_CREATED);
    }

    /**
     * Update a checklist item.
     *
     * PUT /api/conversations/{conversationId}/checklist_items/{itemId}
     * Parameters (all optional): text, completed or status,
     * linkedConversationNumber (a falsy value unlinks).
     */
    public function updateItem(Request $request, $conversationId, $itemId)
    {
        $conversation = $this->findConversation($conversationId, $request);
        $item = ChecklistItem::find($itemId);
        if (!$conversation || !$item || $item->conversation_id != $conversation->id) {
            return $this->getApiResponse(self::getErrorBody('Not Found'), self::STATUS_NOT_FOUND);
        }

        if (!is_null($request->input('text'))) {
            $text = trim((string)$request->input('text'));
            if ($text === '') {
                return $this->getErrorResponse('text parameter cannot be empty.', 'text');
            }
            $item->text = $text;
        }

        $status = ChecklistsApi::statusFromData($request->all());
        if ($status !== null) {
            $item->status = $status;
        }

        if ($request->exists('linkedConversationNumber')) {
            $number = $request->input('linkedConversationNumber');
            if ($number) {
                $linked = Conversation::where(Conversation::numberFieldName(), $number)->first();
                if (!$linked) {
                    return $this->getErrorResponse('Conversation to link not found.', 'linkedConversationNumber');
                }
                $item->linked_conversation_id = $linked->id;
                $item->linked_conversation_number = $linked->number;
            } else {
                $item->linked_conversation_id = 0;
                $item->linked_conversation_number = 0;
            }
        }

        $item->save();

        return $this->getApiResponse(ChecklistsApi::formatChecklistItem($item));
    }

    /**
     * Delete a checklist item.
     *
     * DELETE /api/conversations/{conversationId}/checklist_items/{itemId}
     */
    public function deleteItem(Request $request, $conversationId, $itemId)
    {
        $conversation = $this->findConversation($conversationId, $request);
        $item = ChecklistItem::find($itemId);
        if (!$conversation || !$item || $item->conversation_id != $conversation->id) {
            return $this->getApiResponse(self::getErrorBody('Not Found'), self::STATUS_NOT_FOUND);
        }

        $item->delete();

        return $this->getApiResponse([], self::STATUS_NO_CONTENT);
    }

    /**
     * Resolve the conversation through the same filter the API & Webhooks
     * endpoints use, so modules restricting API access keep working.
     */
    protected function findConversation($conversationId, Request $request)
    {
        return \Eventy::filter('api.conversation.find', Conversation::find($conversationId), $request);
    }

    /**
     * Response helpers mirroring the API & Webhooks response format.
     */
    public function getApiResponse($data, $code = 200)
    {
        return \Response::json($data, $code);
    }

    public static function getErrorBody($message, $errors = [])
    {
        return [
            'message' => $message,
            '_embedded' => [
                'errors' => $errors,
            ],
        ];
    }

    public function getErrorResponse($message, $param = '')
    {
        return $this->getApiResponse(self::getErrorBody('Error occurred', [[
            'path'    => $param,
            'message' => $message,
            'source'  => 'JSON',
        ]]), self::STATUS_BAD_REQUEST);
    }

    public function methodNotAllowed()
    {
        return $this->getApiResponse(self::getErrorBody('Method Not Allowed'), 405);
    }
}
