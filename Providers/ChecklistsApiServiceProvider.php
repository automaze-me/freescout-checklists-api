<?php

namespace Modules\ChecklistsApi\Providers;

use App\Conversation;
use Illuminate\Support\ServiceProvider;
use Modules\Checklists\Entities\ChecklistItem;

// Module alias
if (!defined('CHECKLISTSAPI_MODULE')) {
    define('CHECKLISTSAPI_MODULE', 'checklistsapi');
}

class ChecklistsApiServiceProvider extends ServiceProvider
{
    /**
     * Webhook events added by this module.
     */
    public static $webhook_events = [
        'checklist.item.created',
        'checklist.item.updated',
        'checklist.item.deleted',
    ];

    /**
     * Indicates if loading of the provider is deferred.
     *
     * @var bool
     */
    protected $defer = false;

    /**
     * Boot the application events.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerConfig();

        // Everything this module does builds on the two companion modules.
        if (!self::isReady()) {
            return;
        }

        $this->hooks();

        // ?embed=checklist_items support for the conversation API endpoints.
        // The API & Webhooks formatEntity() offers no filter to extend its output,
        // so the JSON response is augmented after the route has handled the request.
        $this->app[\Illuminate\Contracts\Http\Kernel::class]
            ->pushMiddleware(\Modules\ChecklistsApi\Http\Middleware\EmbedChecklistItems::class);
    }

    /**
     * Both companion modules must be active.
     */
    public static function isReady()
    {
        return \Module::isActive('apiwebhooks') && \Module::isActive('checklists');
    }

    /**
     * Module hooks.
     */
    public function hooks()
    {
        // Make the checklist events selectable when configuring a webhook.
        \Eventy::addFilter('webhooks.events', function ($events) {
            return array_merge($events, self::$webhook_events);
        }, 20, 1);

        // Fire webhooks on checklist item changes. Eloquent model events cover
        // changes made through the FreeScout UI and through this API alike.
        ChecklistItem::created(function ($item) {
            self::runWebhooks('checklist.item.created', $item);
        });
        ChecklistItem::updated(function ($item) {
            self::runWebhooks('checklist.item.updated', $item, [
                'changedFields' => self::changedFields($item),
            ]);
        });
        ChecklistItem::deleted(function ($item) {
            self::runWebhooks('checklist.item.deleted', $item);
        });

        // Provide the payload for the checklist events and embed checklist items
        // into the payload of every conversation webhook event.
        \Eventy::addFilter('apiwebhooks.webhook.before_run', function ($params, $event, $data) {
            if ($data instanceof \stdClass && !empty($data->checklistsapi_payload)) {
                return (array)$data->checklistsapi_payload;
            }
            if ($data instanceof Conversation && is_array($params)) {
                $params['_embedded']['checklist_items'] = self::conversationItems($data->id);
            }
            return $params;
        }, 20, 3);

        // Accept a "checklistItems" parameter in PUT /api/conversations/{id}.
        // The API & Webhooks controller ignores parameters it does not know, but
        // passes the request through this filter before processing them.
        \Eventy::addFilter('api.conversation.find', function ($conversation, $request = null) {
            if ($conversation
                && $request
                && $request->isMethod('put')
                && preg_match('#(^|/)api/conversations/[^/]+$#', $request->path())
                && is_array($request->input('checklistItems'))
            ) {
                self::applyChecklistItems($conversation, $request->input('checklistItems'));
            }
            return $conversation;
        }, 20, 2);

        // Accept a "checklistItems" parameter in POST /api/conversations.
        // conversation.created_by_user fires delayed in a queue worker (undo
        // period), so listen to the actions fired within the request instead.
        $on_created = function ($conversation, $thread) {
            $request = request();
            if ($request
                && $request->isMethod('post')
                && preg_match('#(^|/)api/conversations$#', $request->path())
                && is_array($request->input('checklistItems'))
            ) {
                self::applyChecklistItems($conversation, $request->input('checklistItems'));
            }
        };
        \Eventy::addAction('conversation.created_by_user_can_undo', $on_created, 20, 2);
        \Eventy::addAction('conversation.created_by_customer', $on_created, 20, 2);
    }

    /**
     * Dispatch webhooks subscribed to a checklist event.
     *
     * The payload is snapshotted into a plain object at fire time: the queued
     * webhook job re-fetches Eloquent models from the DB (SerializesModels),
     * which would fail for deleted items and lose getChanges() for updates.
     */
    public static function runWebhooks($event, ChecklistItem $item, array $extra = [])
    {
        $webhooks = [];
        foreach (\ApiWebhooks::getWebhooks() as $webhook) {
            if (is_array($webhook->events) && in_array($event, $webhook->events)) {
                $webhooks[] = $webhook;
            }
        }
        if (!$webhooks) {
            return;
        }

        $payload = new \stdClass();
        $payload->checklistsapi_payload = array_merge(self::formatChecklistItem($item), $extra);

        // Honor per-webhook mailbox restrictions: the API & Webhooks module can
        // only apply them to Conversation payloads, so apply them here.
        $conversation = Conversation::find($item->conversation_id);
        $mailbox_id = $conversation ? $conversation->mailbox_id : null;

        foreach ($webhooks as $webhook) {
            if ($mailbox_id
                && !empty($webhook->mailboxes)
                && is_array($webhook->mailboxes)
                && !in_array($mailbox_id, $webhook->mailboxes)
            ) {
                continue;
            }
            \Helper::backgroundAction('webhook.run', [$webhook, $event, $payload]);
        }
    }

    /**
     * Checklist item as exposed by the API, camelCased like the API & Webhooks entities.
     */
    public static function formatChecklistItem(ChecklistItem $item)
    {
        return [
            'id'                       => (int)$item->id,
            'conversationId'           => (int)$item->conversation_id,
            'text'                     => (string)$item->text,
            'status'                   => $item->status == ChecklistItem::STATUS_COMPLETED ? 'completed' : 'active',
            'linkedConversationId'     => $item->linked_conversation_id ? (int)$item->linked_conversation_id : null,
            'linkedConversationNumber' => $item->linked_conversation_number ? (int)$item->linked_conversation_number : null,
        ];
    }

    /**
     * All checklist items of a conversation in API format.
     */
    public static function conversationItems($conversation_id)
    {
        $result = [];

        $items = ChecklistItem::where('conversation_id', $conversation_id)
            ->orderBy('id')
            ->get();
        foreach ($items as $item) {
            $result[] = self::formatChecklistItem($item);
        }

        return $result;
    }

    /**
     * Apply the "checklistItems" parameter of a conversation create/update request.
     * Each entry either creates (no id), updates (id) or deletes (id + delete)
     * an item; entries which cannot be applied are skipped.
     */
    public static function applyChecklistItems(Conversation $conversation, array $items)
    {
        foreach ($items as $data) {
            if (!is_array($data)) {
                continue;
            }

            if (empty($data['id'])) {
                // Create.
                $text = trim((string)($data['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $item = new ChecklistItem();
                $item->conversation_id = $conversation->id;
                $item->text = $text;
                $item->linked_conversation_id = 0;
                $item->linked_conversation_number = 0;
                $status = self::statusFromData($data);
                if ($status !== null) {
                    $item->status = $status;
                }
                $item->save();
                continue;
            }

            $item = ChecklistItem::find($data['id']);
            if (!$item || $item->conversation_id != $conversation->id) {
                continue;
            }

            if (!empty($data['delete'])) {
                $item->delete();
                continue;
            }

            if (isset($data['text']) && trim((string)$data['text']) !== '') {
                $item->text = trim((string)$data['text']);
            }
            $status = self::statusFromData($data);
            if ($status !== null) {
                $item->status = $status;
            }
            $item->save();
        }
    }

    /**
     * Resolve a "status" ("active"/"completed") or "completed" (bool) parameter.
     * Returns null when the parameters are absent or invalid.
     */
    public static function statusFromData(array $data)
    {
        if (isset($data['status'])) {
            $status = strtolower(trim((string)$data['status']));
            if ($status === 'completed') {
                return ChecklistItem::STATUS_COMPLETED;
            }
            if ($status === 'active') {
                return ChecklistItem::STATUS_ACTIVE;
            }
        }

        if (isset($data['completed'])) {
            return filter_var($data['completed'], FILTER_VALIDATE_BOOLEAN)
                ? ChecklistItem::STATUS_COMPLETED
                : ChecklistItem::STATUS_ACTIVE;
        }

        return null;
    }

    /**
     * Changed attributes of a just saved item, in API field names.
     * Laravel 5.5 fires the "updated" event before syncChanges(), so the
     * changed attributes still have to be read from getDirty() here.
     */
    protected static function changedFields(ChecklistItem $item)
    {
        $map = [
            'conversation_id'            => 'conversationId',
            'text'                       => 'text',
            'status'                     => 'status',
            'linked_conversation_id'     => 'linkedConversationId',
            'linked_conversation_number' => 'linkedConversationNumber',
        ];

        $fields = [];
        foreach (array_keys($item->getDirty()) as $attribute) {
            $fields[] = $map[$attribute] ?? $attribute;
        }

        return $fields;
    }

    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register()
    {
    }

    /**
     * Register config.
     *
     * @return void
     */
    protected function registerConfig()
    {
        $this->publishes([
            __DIR__.'/../Config/config.php' => config_path('checklistsapi.php'),
        ], 'config');
        $this->mergeConfigFrom(
            __DIR__.'/../Config/config.php', 'checklistsapi'
        );
    }

    /**
     * Get the services provided by the provider.
     *
     * @return array
     */
    public function provides()
    {
        return [];
    }
}
