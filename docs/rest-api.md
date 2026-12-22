# REST API

Every [resource](resources.md) can be read and written by other programs over HTTP: a shop that creates customers, a script
that exports invoices, an app on a phone. You write no controller for it. The API uses the lists and forms you already
have, with their fields, their rules and the permissions of the person.

## Opening a Resource

The YAML files of a resource say where it exists. Add `api` to the `channels:` of the list and of the form:

```yaml
# app-configs/sales/lists/customers-list.yml
channels:
  - screen
  - api
  - mcp
```

The list opens the reading of many records. The form (`details/customer-detail.yml`) opens the rest: reading one record,
creating, changing and deleting it. A resource that opens neither answers 404. See
[Access & Channels](access.md#where-a-screen-exists).

## Tokens

A program signs in with a token. A token belongs to a person in one tenant, and the program may do what this person may
do. Create a user of its own for every program, so that you can see who changed what and take the access back.

```bash
php artisan noerd:api-token shop@example.com
```

If there are several tenants, add `--tenant=` with the id or the name of one. The command shows the token once and stores only
a hash of it. A new token replaces the old one. Take a token back with `--revoke`:

```bash
php artisan noerd:api-token shop@example.com --revoke
```

The program sends the token with every request:

```bash
curl https://example.com/api/resources/customers \
    -H "Authorization: Bearer noerd_…" \
    -H "Accept: application/json"
```

When a person leaves the tenant, their token stops working.

## Requests

| Request | What it does |
|---|---|
| `GET /api/resources/customers` | Lists the customers |
| `POST /api/resources/customers` | Creates a customer, answers 201 |
| `GET /api/resources/customers/5` | Reads a customer |
| `PUT /api/resources/customers/5` | Changes the fields you send |
| `DELETE /api/resources/customers/5` | Deletes a customer, answers 204 |
| `GET /api/resources/customers/schema` | Describes the fields: type, rules and choices |
| `GET /api/resources/customers/options/status` | The values a field accepts; `?search=` narrows them |
| `POST /api/resources/customers/preview/city` | What the form would [fill in](resources.md) after a change of the field; nothing is saved |

The address uses the plural of the resource. `php artisan noerd:channels --channel=api -v` lists every request your
installation answers.

### Listing Records

```bash
curl "https://example.com/api/resources/customers?search=bakery&filters[status]=active&sort=name&per_page=50" \
    -H "Authorization: Bearer noerd_…"
```

```json
{
    "data": [
        { "id": 5, "name": "Miller Bakery", "status": "active", "revenue": "1200.00" }
    ],
    "meta": { "total": 1, "page": 1, "per_page": 50, "last_page": 1 }
}
```

A record has the fields of the list YAML. The list also decides what the search looks in, and which filters and sort columns
exist.

| Parameter | What it does |
|---|---|
| `search` | Searches the `searchableColumns` of the list |
| `filters[{field}]` | A [filter](list-filters.md) of the list |
| `column_filters[{field}]` | A filter of a column, with the same operators as on the screen, such as `>100` |
| `sort`, `direction` | The column, and `asc` or `desc` |
| `page`, `per_page` | The page and its size, at most 100 |
| `columns` | Only these fields, separated by commas |
| `view` | Another [view](list-view.md#multiple-list-views) of the list |

Any other parameter, filter or column is refused with 422, and the message names the allowed ones. So a typing error never
answers all records as if they were the ones you asked for. The schema lists them under `filters` and `column_filters`.

### Writing Records

Send JSON with the fields of the form:

```bash
curl -X PUT https://example.com/api/resources/customers/5 \
    -H "Authorization: Bearer noerd_…" \
    -H "Content-Type: application/json" \
    -d '{"status": "active", "version": "9f2c4be07a1d5836c0e4b7f3a92d6815"}'
```

A field the form does not have is refused, and so is a changed value of one that is only read. You may send back a record as
you read it. The same holds for a preview.

An update changes only the fields you send. `version` is optional. Send the value you read, and the update is refused with
409 if somebody changed the record in the meantime.

When a write [tells something](resources.md#telling-the-person-something), such as a new password, it stands under `answer`,
with `message` and `lines`. A delete then answers 200 with it instead of 204.

## Errors

A refused request answers with a message, and with the errors per field if the input was invalid:

```json
{
    "message": "The name field is required.",
    "conflict": false,
    "errors": { "name": ["The name field is required."] }
}
```

| Status | Meaning |
|---|---|
| 401 | The token is missing or invalid |
| 403 | The person may not do this |
| 404 | The record or the resource does not exist, or is not open for the API |
| 409 | Somebody changed the record since you read it |
| 422 | The input is invalid, or a rule of the application refuses the change |
| 429 | Too many requests |

A person may send 120 requests per minute in one tenant. Change the limits in `config/noerd.php`, see
[Configuration](configuration.md#all-settings).

## Records Only

The API knows no [actions, dialogs, lookups](actions.md) or tools of a [custom page](custom-pages.md). Those run on the
screen, over [MCP](mcp.md) and for [agents](agents.md). If a program needs such a step, write a route of your own for it.
`MembershipTokens::find($request->bearerToken())` in `Noerd\Resources\Api` gives you the person and the tenant of a token, or
null. Check there yourself that the person may do it.

## Switching It Off

An installation that must not offer the API turns all of it off. Every address then answers 404, whatever the YAML files
say:

```env
NOERD_REST_ENABLED=false
```

The tokens stay stored and work again when you switch it back on. MCP has [a switch of its own](mcp.md#settings-of-the-endpoint).
