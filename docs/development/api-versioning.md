# API Versioning

NeNe puts the API version at the start of the URL: `/v1/notes`, `/v2/notes`. Each version is one controller class: `V1Controller`, `V2Controller`. Old and new versions run side by side until clients have moved.

Add a version when you make a breaking change, such as renaming a response field, removing an endpoint, or changing what a value means. Adding a new optional field does not need one.

See ADR-0013 for the decision.

## How a URL reaches a version

NeNe has no route table. The dispatcher reads the names from the URL itself:

1. The first segment is the controller. `v1` becomes `V1Controller` in `class/controller/V1Controller.php`.
2. The second segment is the action, and the HTTP method is added to it. `GET` on `notes` calls `notesGetRest()`.
3. Later segments are read as parameters only when they have the form `key_value`. `id_3` gives `id = 3`.

So the version is the controller and the resource is the action:

| Request | File | Method |
| --- | --- | --- |
| `GET /v1/notes` (list) | `class/controller/V1Controller.php` | `V1Controller::notesGetRest()` |
| `GET /v1/notes/id_3` (one item) | `class/controller/V1Controller.php` | `V1Controller::notesGetRest()` |
| `POST /v1/notes` | `class/controller/V1Controller.php` | `V1Controller::notesPostRest()` |
| `POST /v1/notesArchive/id_3` | `class/controller/V1Controller.php` | `V1Controller::notesArchivePostRest()` |
| `GET /v2/notes/id_3` | `class/controller/V2Controller.php` | `V2Controller::notesGetRest()` |

There is nothing to register. Adding the class and the method is enough.

## Put the business logic in a model

All versions of a resource should run the same business logic. Keep that logic in a class under `class/model/`. The controllers then only read the request and shape the response.

```php
<?php
// class/model/NoteService.php
declare(strict_types=1);

namespace Nene\Model;

use Nene\Database\NoteMapper;

final class NoteService
{
    private NoteMapper $notes;

    public function __construct()
    {
        $this->notes = new NoteMapper();
    }

    /** @return array<int,array{id:int, body:string}> */
    public function listForUser(int $userId): array
    {
        return array_map([$this, 'toNote'], $this->notes->findRowsByUserId($userId));
    }

    /** @return array{id:int, body:string}|null */
    public function findForUser(int $userId, int $id): ?array
    {
        $row = $this->notes->findRowByUserIdAndId($userId, $id);
        return $row === null ? null : $this->toNote($row);
    }

    /** @return array{id:int, body:string}|null Null when the body is blank. */
    public function createForUser(int $userId, string $body): ?array
    {
        $body = trim($body);
        return $body === '' ? null : $this->toNote($this->notes->createForUser($userId, $body));
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array{id:int, body:string}
     */
    private function toNote(array $row): array
    {
        return ['id' => (int)$row['id'], 'body' => (string)$row['body']];
    }
}
```

`NoteMapper` is a normal mapper in `class/db/`. Its three methods follow the ones with the same names in `class/db/TodoMapper.php`.

## Write the version controller

In this example, v1 calls the text of a note `content`, and v2 calls it `body`. The model uses the newest name, and `toV1()` turns it back into the v1 shape.

```php
<?php
// class/controller/V1Controller.php
declare(strict_types=1);

namespace Nene\Controller;

use Nene\Model\NoteService;
use Nene\Xion\ControllerBase;

class V1Controller extends ControllerBase
{
    /** GET /v1/notes and GET /v1/notes/id_3 */
    public function notesGetRest(): array
    {
        $service = new NoteService();
        $userId = $this->getLoginUserId();
        $id = $this->request->getParam('id');

        if ($id === null) {
            return $this->API_RESPONSE->success([
                'notes' => array_map([$this, 'toV1'], $service->listForUser($userId)),
            ]);
        }

        $note = ctype_digit((string)$id) ? $service->findForUser($userId, (int)$id) : null;
        if ($note === null) {
            return $this->API_RESPONSE->failure('NOT-FOUND');
        }
        return $this->API_RESPONSE->success(['note' => $this->toV1($note)]);
    }

    /** POST /v1/notes */
    public function notesPostRest(): array
    {
        $content = (string)($this->REQUEST_JSON['content'] ?? '');
        $note = (new NoteService())->createForUser($this->getLoginUserId(), $content);
        if ($note === null) {
            return $this->API_RESPONSE->failure('VALIDATION-FAILED');
        }
        return $this->API_RESPONSE->success(['note' => $this->toV1($note)]);
    }

    /**
     * @param array{id:int, body:string} $note
     *
     * @return array{id:int, content:string}
     */
    private function toV1(array $note): array
    {
        return ['id' => $note['id'], 'content' => $note['body']];
    }
}
```

The list and the single item share one method, because both URLs have the same action. Check whether `id` is present to tell them apart.

`GET /v1/notes/id_3` returns:

```json
{"Result":true,"Data":{"status":"success","errorCode":"","note":{"id":3,"content":"Buy milk"}}}
```

## Add the next version

1. Copy `V1Controller.php` to `V2Controller.php` and rename the class to `V2Controller`.
2. Make the breaking change in `V2Controller`. Leave `V1Controller` as it is.
3. Announce the end of v1 (see the next section).

In the example, `V2Controller` reads `$this->REQUEST_JSON['body']` in `notesPostRest()`, and `toV2()` replaces `toV1()`:

```php
/**
 * @param array{id:int, body:string} $note
 *
 * @return array{id:int, body:string}
 */
private function toV2(array $note): array
{
    return ['id' => $note['id'], 'body' => $note['body']];
}
```

`GET /v2/notes/id_3` returns:

```json
{"Result":true,"Data":{"status":"success","errorCode":"","note":{"id":3,"body":"Buy milk"}}}
```

NeNe does not fall back from v2 to v1. A resource that has no method in `V2Controller` returns 404 under `/v2/`.

## Deprecate the old version

Call `ApiDeprecation::sendHeaders()` once, in `preAction()` of the old controller. `preAction()` runs before every action, so the call covers every resource in that version.

```php
// class/controller/V1Controller.php
use Nene\Kit\ApiDeprecation;

protected function preAction(): void
{
    ApiDeprecation::sendHeaders(
        sunsetDate: '2027-06-30',
        successor:  '/v2/notes',
    );
}
```

Responses from `V1Controller` then carry these headers:

```
Deprecation: true
Sunset: Wed, 30 Jun 2027 23:59:59 GMT
Link: </v2/notes>; rel="successor-version"
```

- The 401 response for a caller who is not logged in also carries them.
- The dispatcher's own 404 (no such action) and 405 (method not allowed) responses do not. They are sent before `preAction()` runs. A 404 that your handler returns does carry them.
- `successor` is one fixed value for the whole version. To point each resource at its own successor, choose the value from `$this->ROUTE_CONTEXT->action()`.
- The headers only announce the date. NeNe does not switch the version off when the date passes.

## Remove a retired version

After the sunset date:

1. Check the access log for remaining callers. Requests to v1 are logged as `ACCESS : v1::notes`.
2. Delete `class/controller/V1Controller.php`. Every `/v1/...` URL then returns 404.
3. Remove the `/v1/...` paths from your OpenAPI file.

Keep the model classes. The newer versions still use them.

## Limits

**A third segment does not select an action.** A segment that is not `key_value` is ignored without an error. `GET /v1/notes/archive` and `GET /v1/notes/3` both return the list. Put an operation in the second segment instead: `POST /v1/notesArchive/id_3` calls `notesArchivePostRest()`. In handlers that change or delete one item, return a failure when `id` is missing.

**The login check is set per controller.** `SESSION_CHECK` is `true` by default and applies to every action in the version. To open some actions to everyone, turn it off by action name in `preAction()`:

```php
protected function preAction(): void
{
    if ($this->ROUTE_CONTEXT->action() === 'status') {
        $this->SESSION_CHECK = false;
    }
}
```

List the public actions, not the protected ones. PHP method names are not case-sensitive, so `/v1/NOTES` also reaches `notesGetRest()`, but `action()` returns `NOTES` as it was typed. With a list of public actions, a name that does not match still requires login.

**The class grows with the number of resources.** Keeping the business logic in models keeps each action short.

### One class per resource

If you need a separate class for each resource, put the version in the controller name. `GET /notesv1/item/id_3` calls `itemGetRest()` in `class/controller/Notesv1Controller.php`. The cost is a URL that does not start with `/v1/`, and one `ApiDeprecation` call and one file to delete per resource. Only the first letter of the class and file name is upper case: `Notesv1Controller`, not `NotesV1Controller`.

## What does not work

- **Registering routes in `routes.php`.** NeNe does not read such a file.
- **Placing controllers in `class/controller/v1/`.** The dispatcher looks for `Nene\Controller\V1Controller` only. It does not search subfolders, so `/v1/notes` returns 404.
- **Mapping `/v1/...` to another controller with `RewriteRule` in `.htaccess`.** The dispatcher reads `REQUEST_URI`, which still holds the original URL after the rewrite.

## Related

- `class/kit/ApiDeprecation.php` — deprecation header helper
- `class/xion/Dispatcher.php` — how a URL is resolved
- `docs/adr/0013-api-versioning.md` — versioning strategy ADR
- `docs/development/coding-standards.md` — URL parameters, and what belongs in a controller, a model, and a mapper
- `docs/development/json-only-api.md` — JSON API conventions
