# Comment Thread

`Nene\Kit\CommentThread` — comments and replies attached to any entity, with author-only edit and soft delete.

A comment belongs to an entity identified by `(entity_type, entity_id)`. A reply is a comment whose `parent_id` points to another comment.

## Schema

```sql
CREATE TABLE comments (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    entity_type   VARCHAR(100) NOT NULL,
    entity_id     VARCHAR(255) NOT NULL,
    parent_id     INTEGER      DEFAULT NULL,
    author_id     VARCHAR(255) NOT NULL,
    body          TEXT         NOT NULL DEFAULT '',
    deleted_at    DATETIME     DEFAULT NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
);
```

This is the SQLite form. On MySQL, write `AUTO_INCREMENT` instead of `AUTOINCREMENT`, and remove `DEFAULT ''` from `body`, because MySQL does not accept a literal default on a `TEXT` column. `add()` always sets `body`, so the default is not needed.

## API

| Method | Description |
| --- | --- |
| `add(string $entityType, string $entityId, string $authorId, string $body, ?int $parentId = null): int` | Add a comment, or a reply when `$parentId` is given. Returns the new ID. |
| `edit(int $commentId, string $authorId, string $newBody): bool` | Replace the body (author only). Returns false if the comment is missing, deleted, or by another author. |
| `delete(int $commentId, string $authorId): bool` | Soft-delete a comment (author only). Returns false if the comment is missing, already deleted, or by another author. |
| `remove(int $commentId): bool` | Delete the row and its direct replies. No author check. Returns true if the comment existed. |
| `find(int $commentId): ?array` | Get one comment, including a soft-deleted one. Returns null if there is no such row. |
| `list(string $entityType, string $entityId, bool $includeDeleted = true): array` | All comments for an entity as a flat list, `id` ascending. Pass `false` to leave out soft-deleted ones. |
| `count(string $entityType, string $entityId): int` | Number of comments for an entity, replies included, soft-deleted ones excluded. |
| `replies(int $parentId): array` | Direct replies to a comment, `id` ascending. Includes soft-deleted ones. |

## Usage

```php
$ct = new CommentThread($pdo);

// Top-level comment
$id1 = $ct->add('article', '42', 'user:1', 'Great read!');

// Replies
$id2 = $ct->add('article', '42', 'user:2', 'Agreed!', $id1);
$id3 = $ct->add('article', '42', 'user:3', 'Me too!', $id1);

// Read
$ct->find($id2)['body'];           // 'Agreed!'
$ct->count('article', '42');       // 3
count($ct->replies($id1));         // 2

$comments = $ct->list('article', '42');
// [
//   ['id' => 1, 'parent_id' => null, 'author_id' => 'user:1', 'body' => 'Great read!', 'deleted_at' => null, ...],
//   ['id' => 2, 'parent_id' => 1,    'author_id' => 'user:2', 'body' => 'Agreed!',     'deleted_at' => null, ...],
//   ['id' => 3, 'parent_id' => 1,    'author_id' => 'user:3', 'body' => 'Me too!',     'deleted_at' => null, ...],
// ]

// Edit (author only)
$ct->edit($id2, 'user:2', 'Agreed, thanks!');  // true
$ct->edit($id2, 'user:1', 'Changed');          // false — wrong author

// Soft delete (author only)
$ct->delete($id1, 'user:2');  // false — wrong author
$ct->delete($id1, 'user:1');  // true
$ct->delete($id1, 'user:1');  // false — already deleted
```

## Checking the parent

`add()` stores `$parentId` as given. It does not check that the parent exists, that it belongs to the same entity, or that it is not deleted. When the ID comes from a request, check it first:

```php
$parent = $ct->find($parentId);

$canReply = $parent !== null
    && $parent['entity_type'] === 'article'
    && $parent['entity_id'] === '42'
    && $parent['deleted_at'] === null;
```

`add()` does not limit nesting either: a reply can itself have replies. To keep a single level, also require `$parent['parent_id'] === null`.

## Showing a thread

`list()` returns a flat list. Group it by `parent_id` to show replies under their parent:

```php
$byParent = [];
foreach ($ct->list('article', '42') as $comment) {
    $byParent[$comment['parent_id'] ?? 0][] = $comment;
}

foreach ($byParent[0] ?? [] as $comment) {
    echo $comment['deleted_at'] === null ? $comment['body'] : '(deleted)', "\n";
    foreach ($byParent[$comment['id']] ?? [] as $reply) {
        echo '  ', $reply['deleted_at'] === null ? $reply['body'] : '(deleted)', "\n";
    }
}
// (deleted)
//   Agreed, thanks!
//   Me too!
```

This example prints plain text and shows two levels. The class stores the body as entered, apart from trimming, so escape it when you output HTML.

## Soft delete and removal

`delete()` keeps the row, so replies still have a parent:

- `body` is set to an empty string. The original text is not kept.
- `deleted_at` is set to the current time.
- `author_id` is **not** cleared. Leave it out of the response if readers should not see who wrote a deleted comment.

`list()`, `find()` and `replies()` still return the row. Check `deleted_at !== null` to show a placeholder.

`remove()` deletes the row itself. It has no author check, so call it only after your own permission check. It also deletes direct replies, but not replies to those replies. If you allow deeper nesting, remove the deepest comments first.

## Key design points

- **`(entity_type, entity_id)`**: entity-agnostic — reusable across any content type.
- **Author check**: `edit()` and `delete()` match `author_id` in the `WHERE` clause. They return `false` without saying which condition failed.
- **Empty values**: `add()` throws `InvalidArgumentException` if the entity type, entity ID, author ID or body is empty after trimming. `edit()` does the same for the body. `list()` and `count()` do the same for the entity type and entity ID.
- **Trimming**: `add()` stores trimmed values. `edit()` and `delete()` compare `$authorId` as given, so pass it without surrounding spaces.
- **Timestamps**: set by the database with `CURRENT_TIMESTAMP`. This is UTC on SQLite. On MySQL it follows the session time zone.
- **PDO injection**: `__construct(private readonly ?PDO $db = null)`. Without an argument, the class uses `PdoConnection::getInstance()`.

## Test patterns

```php
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE comments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    entity_type VARCHAR(100) NOT NULL,
    entity_id VARCHAR(255) NOT NULL,
    parent_id INTEGER DEFAULT NULL,
    author_id VARCHAR(255) NOT NULL,
    body TEXT NOT NULL DEFAULT '',
    deleted_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
)");
$ct = new CommentThread($db);
```

## Related

- `docs/development/soft-delete.md` — the soft delete pattern in general
- `docs/development/tree-hierarchy.md` — storing and reading deeper trees
