<?php

namespace Modules\ChecklistsApi\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Modules\Checklists\Entities\ChecklistItem;
use Modules\ChecklistsApi\Providers\ChecklistsApiServiceProvider as ChecklistsApi;

/**
 * Adds ?embed=checklist_items support to the API & Webhooks conversation
 * endpoints. Their formatEntity() offers no filter to extend its output,
 * so the JSON response is augmented after the route has produced it.
 */
class EmbedChecklistItems
{
    public function handle($request, Closure $next)
    {
        $response = $next($request);

        if (!$response instanceof JsonResponse
            || !$request->isMethod('get')
            || $response->getStatusCode() != 200
            || !in_array('checklist_items', explode(',', (string)$request->input('embed')))
        ) {
            return $response;
        }

        $path = $request->path();

        // GET /api/conversations/{id}
        if (preg_match('#(^|/)api/conversations/[^/]+$#', $path)) {
            $data = $response->getData(true);
            if (!empty($data['id'])) {
                $data['_embedded']['checklist_items'] = ChecklistsApi::conversationItems($data['id']);
                $response->setData($data);
            }
            return $response;
        }

        // GET /api/conversations
        if (preg_match('#(^|/)api/conversations$#', $path)) {
            $data = $response->getData(true);
            if (!empty($data['_embedded']['conversations'])) {
                $ids = array_filter(array_column($data['_embedded']['conversations'], 'id'));
                $grouped = ChecklistItem::whereIn('conversation_id', $ids)
                    ->orderBy('id')
                    ->get()
                    ->groupBy('conversation_id');
                foreach ($data['_embedded']['conversations'] as &$conversation) {
                    $items = [];
                    foreach ($grouped->get($conversation['id'], collect()) as $item) {
                        $items[] = ChecklistsApi::formatChecklistItem($item);
                    }
                    $conversation['_embedded']['checklist_items'] = $items;
                }
                unset($conversation);
                $response->setData($data);
            }
            return $response;
        }

        return $response;
    }
}
