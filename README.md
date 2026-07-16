# Checklists API for FreeScout

A community module that exposes the [Checklists](https://freescout.net/module/checklists/)
module's checklist items through the [API & Webhooks](https://freescout.net/module/api-webhooks/)
module: REST CRUD endpoints, webhook events, and checklist support in the
conversation API endpoints.

Licensed under [MIT](LICENSE) so the functionality can be freely adopted,
including into the official FreeScout modules.

## Requirements

| Dependency | Minimum version |
|---|---|
| FreeScout | 1.8.198 |
| API & Webhooks module (`apiwebhooks`) | 1.0.103 |
| Checklists module (`checklists`) | 1.0.15 |

Both modules must be installed **and active**. The module registers nothing
(no routes, no hooks) while either of them is missing or inactive.

## Installation

1. Download `ChecklistsApi.zip` from the [latest release](https://github.com/automaze-me/freescout-checklists-api/releases/latest)
   and extract it into FreeScout's `Modules/` directory (resulting in `Modules/ChecklistsApi/`).
2. Activate **Checklists API** in *Manage → Modules*.

Authentication, CORS, and the API key are the ones you already configured for
the API & Webhooks module — all endpoints below sit behind the same
`X-FreeScout-API-Key` header (or `api_key` parameter).

## REST endpoints

Checklist item JSON:

```json
{
    "id": 12,
    "conversationId": 375,
    "text": "Call the customer",
    "status": "active",
    "linkedConversationId": null,
    "linkedConversationNumber": null
}
```

`status` is `active` or `completed`. `linkedConversation*` reference the
conversation an item is linked to (Checklists UI feature), or `null`.

### List items

```
GET /api/conversations/{conversationId}/checklist_items
```

Returns `200` with `{"_embedded": {"checklist_items": [ ... ]}}`.

### Create an item

```
POST /api/conversations/{conversationId}/checklist_items
```

| Parameter | Type | Description |
|---|---|---|
| `text` | string, **required** | The task text. |
| `completed` | bool, optional | Or use `status`: `active` / `completed`. |

Returns `201` with the created item.

### Update an item

```
PUT /api/conversations/{conversationId}/checklist_items/{itemId}
```

| Parameter | Type | Description |
|---|---|---|
| `text` | string, optional | New task text (must not be empty). |
| `completed` | bool, optional | Or use `status`: `active` / `completed`. |
| `linkedConversationNumber` | number, optional | Link the item to the conversation with this number; pass `0` or `null` to unlink. |

Returns `200` with the updated item.

### Delete an item

```
DELETE /api/conversations/{conversationId}/checklist_items/{itemId}
```

Returns `204`.

### Example

```bash
curl -sX POST "https://support.example.com/api/conversations/375/checklist_items" \
  -H "X-FreeScout-API-Key: $KEY" -H "Content-Type: application/json" \
  -d '{"text": "Call the customer"}'
```

## Conversation endpoints integration

### Reading: `embed=checklist_items`

The conversation endpoints of the API & Webhooks module accept an additional
`embed` value:

```
GET /api/conversations/{id}?embed=threads,checklist_items
GET /api/conversations?embed=checklist_items
```

Each conversation then carries its items under `_embedded.checklist_items`.

### Writing: the `checklistItems` parameter

`POST /api/conversations` and `PUT /api/conversations/{id}` accept an
additional `checklistItems` array. Each entry is one operation:

```json
{
    "checklistItems": [
        {"text": "New task"},
        {"text": "New completed task", "completed": true},
        {"id": 12, "completed": true},
        {"id": 13, "text": "Renamed task"},
        {"id": 14, "delete": true}
    ]
}
```

* no `id` — create an item (requires `text`),
* `id` — update the item (`text`, `completed`/`status`),
* `id` + `"delete": true` — delete the item.

Entries that cannot be applied (unknown id, item of another conversation,
empty text) are skipped. On `PUT`, checklist operations are applied before the
other conversation parameters are processed, so they are applied even when a
later parameter fails validation.

## Webhook events

Three new events become selectable when configuring webhooks (and can be used
in the Workflows "Trigger Webhook" action):

| Event | Fired when |
|---|---|
| `checklist.item.created` | An item is created — via UI or API. |
| `checklist.item.updated` | An item is changed (text, status, linking) — via UI or API. |
| `checklist.item.deleted` | An item is deleted — via UI or API. |

The payload is the checklist item JSON shown above; `checklist.item.updated`
additionally carries the list of changed fields:

```json
{
    "id": 12,
    "conversationId": 375,
    "text": "Call the customer",
    "status": "completed",
    "linkedConversationId": null,
    "linkedConversationNumber": null,
    "changedFields": ["status"]
}
```

The `X-FreeScout-Event` header carries the event name, and requests are signed
like every other webhook of the API & Webhooks module. Per-webhook mailbox
restrictions are honored (based on the conversation the item belongs to).

The payload of the regular conversation events (`convo.created`,
`convo.status`, ...) additionally gets the conversation's checklist items
embedded under `_embedded.checklist_items`.

**Note:** subscribing to the checklist events currently only works in the
webhooks UI (*Manage → Settings → API & Webhooks*), not via
`POST /api/webhooks` — the API & Webhooks module validates events passed to
that endpoint against its built-in list.

## How it works

The module does not modify the API & Webhooks or Checklists modules. It uses
their public extension points:

* routes reuse the API & Webhooks authentication middleware (`ApiAuth`),
* webhook events are registered through the `webhooks.events` filter and fired
  through the same queued pipeline as the built-in events,
* payloads for the new events are provided via the
  `apiwebhooks.webhook.before_run` filter,
* item changes are observed through Eloquent model events on the Checklists
  `ChecklistItem` entity, so UI and API changes both fire webhooks,
* `embed=checklist_items` is implemented as an HTTP middleware augmenting the
  conversation JSON responses,
* the `checklistItems` write parameter hooks the `api.conversation.find`
  filter (update) and the conversation-created actions (create).

## Testing

The module ships a PHPUnit feature suite (`Tests/`). It runs inside a FreeScout
development installation with both companion modules installed — everything
under test integrates with them, so there is no standalone setup. Tests are
skipped when the companion modules are inactive.

One-time setup, from the FreeScout root:

1. Create the database of the `testing` connection (see `config/database.php`)
   and point the `DB_TEST_HOST` / `DB_TEST_DATABASE` / `DB_TEST_USERNAME` /
   `DB_TEST_PASSWORD` env vars at it in `.env`.
2. Migrate it and activate the modules in it (the second migrate picks up the
   module migrations in case the first one ran without active modules):

   ```bash
   DB_CONNECTION=testing php artisan migrate --force
   mysql <test-db> -e "INSERT INTO modules (alias, active) VALUES ('apiwebhooks',1),('checklists',1),('checklistsapi',1);"
   DB_CONNECTION=testing php artisan migrate --force
   ```

3. `php artisan config:clear` — a cached config overrides the `testing`
   connection; the suite refuses to run in that case rather than touch the
   live database.

Run the suite:

```bash
vendor/bin/phpunit -c Modules/ChecklistsApi/phpunit.xml
```

Every test runs in a rolled-back transaction, so the test database stays clean.

## License

[MIT](LICENSE) — © Jörn Bungartz, [automaze.me](https://automaze.me).
