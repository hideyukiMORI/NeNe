<?php

declare(strict_types=1);

namespace Nene\Tests\Unit\Kit;

use Nene\Kit\CommentThread;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for CommentThread.
 */
final class CommentThreadTest extends TestCase
{
    private PDO $db;
    private CommentThread $ct;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('
            CREATE TABLE comments (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                entity_type VARCHAR(100) NOT NULL,
                entity_id   VARCHAR(255) NOT NULL,
                parent_id   INTEGER      DEFAULT NULL,
                author_id   VARCHAR(255) NOT NULL,
                body        TEXT         NOT NULL DEFAULT \'\',
                deleted_at  DATETIME     DEFAULT NULL,
                created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');
        $this->ct = new CommentThread($this->db);
    }

    // ── add ───────────────────────────────────────────────────────────────────

    public function testAddReturnsId(): void
    {
        $id = $this->ct->add('post', '1', 'user-1', 'Hello!');
        $this->assertGreaterThan(0, $id);
    }

    public function testAddStoresBody(): void
    {
        $id  = $this->ct->add('post', '1', 'user-1', 'Great post!');
        $row = $this->ct->find($id);
        // @phan-suppress-next-line PhanTypeArraySuspiciousNullable
        $this->assertSame('Great post!', $row['body']);
    }

    public function testAddWithParentId(): void
    {
        $id    = $this->ct->add('post', '1', 'user-1', 'Parent');
        $reply = $this->ct->add('post', '1', 'user-2', 'Reply', $id);
        $row   = $this->ct->find($reply);
        // @phan-suppress-next-line PhanTypeArraySuspiciousNullable
        $this->assertSame($id, (int)$row['parent_id']);
    }

    public function testAddThrowsOnEmptyBody(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->ct->add('post', '1', 'user-1', '');
    }

    public function testAddThrowsOnEmptyAuthorId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->ct->add('post', '1', '', 'Hello');
    }

    public function testAddThrowsOnEmptyEntityType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->ct->add('', '1', 'user-1', 'Hello');
    }

    // ── edit ──────────────────────────────────────────────────────────────────

    public function testEditUpdatesBody(): void
    {
        $id = $this->ct->add('post', '1', 'user-1', 'Original');
        $this->assertTrue($this->ct->edit($id, 'user-1', 'Updated'));
        // @phan-suppress-next-line PhanTypeArraySuspiciousNullable
        $this->assertSame('Updated', $this->ct->find($id)['body']);
    }

    public function testEditReturnsFalseForWrongAuthor(): void
    {
        $id = $this->ct->add('post', '1', 'user-1', 'Original');
        $this->assertFalse($this->ct->edit($id, 'user-2', 'Hacked'));
    }

    public function testEditThrowsOnEmptyBody(): void
    {
        $id = $this->ct->add('post', '1', 'user-1', 'Original');
        $this->expectException(\InvalidArgumentException::class);
        $this->ct->edit($id, 'user-1', '');
    }

    // ── delete (soft) ─────────────────────────────────────────────────────────

    public function testDeleteSoftDeletesComment(): void
    {
        $id = $this->ct->add('post', '1', 'user-1', 'Hello');
        $this->assertTrue($this->ct->delete($id, 'user-1'));
        $row = $this->ct->find($id);
        // @phan-suppress-next-line PhanTypeArraySuspiciousNullable
        $this->assertSame('', $row['body']);
        // @phan-suppress-next-line PhanTypeArraySuspiciousNullable
        $this->assertNotNull($row['deleted_at']);
    }

    public function testDeleteReturnsFalseForWrongAuthor(): void
    {
        $id = $this->ct->add('post', '1', 'user-1', 'Hello');
        $this->assertFalse($this->ct->delete($id, 'user-2'));
    }

    public function testDeleteReturnsFalseIfAlreadyDeleted(): void
    {
        $id = $this->ct->add('post', '1', 'user-1', 'Hello');
        $this->ct->delete($id, 'user-1');
        $this->assertFalse($this->ct->delete($id, 'user-1'));
    }

    // ── remove (hard delete) ──────────────────────────────────────────────────

    public function testRemoveDeletesCommentAndReplies(): void
    {
        $id    = $this->ct->add('post', '1', 'user-1', 'Parent');
        $reply = $this->ct->add('post', '1', 'user-2', 'Reply', $id);
        $this->assertTrue($this->ct->remove($id));
        $this->assertNull($this->ct->find($id));
        $this->assertNull($this->ct->find($reply));
    }

    public function testRemoveDeletesRepliesAtEveryDepth(): void
    {
        $top        = $this->ct->add('post', '1', 'user-1', 'Top');
        $reply      = $this->ct->add('post', '1', 'user-2', 'Reply', $top);
        $grandchild = $this->ct->add('post', '1', 'user-3', 'Reply to reply', $reply);
        $deeper     = $this->ct->add('post', '1', 'user-1', 'Third level', $grandchild);
        $other      = $this->ct->add('post', '1', 'user-4', 'Another thread');
        $otherReply = $this->ct->add('post', '1', 'user-5', 'Its reply', $other);

        $this->assertTrue($this->ct->remove($top));

        foreach ([$top, $reply, $grandchild, $deeper] as $id) {
            $this->assertNull($this->ct->find($id));
        }
        $this->assertNotNull($this->ct->find($other));
        $this->assertNotNull($this->ct->find($otherReply));
    }

    public function testRemoveOfReplyKeepsItsParent(): void
    {
        $top   = $this->ct->add('post', '1', 'user-1', 'Top');
        $reply = $this->ct->add('post', '1', 'user-2', 'Reply', $top);
        $child = $this->ct->add('post', '1', 'user-3', 'Reply to reply', $reply);

        $this->assertTrue($this->ct->remove($reply));

        $this->assertNotNull($this->ct->find($top));
        $this->assertNull($this->ct->find($reply));
        $this->assertNull($this->ct->find($child));
    }

    public function testRemoveReturnsFalseForUnknownComment(): void
    {
        $this->assertFalse($this->ct->remove(9999));
    }

    // ── list ──────────────────────────────────────────────────────────────────

    public function testListReturnsAllComments(): void
    {
        $this->ct->add('post', '1', 'user-1', 'A');
        $this->ct->add('post', '1', 'user-2', 'B');
        $list = $this->ct->list('post', '1');
        $this->assertCount(2, $list);
    }

    public function testListExcludesDeletedWhenRequested(): void
    {
        $id = $this->ct->add('post', '1', 'user-1', 'A');
        $this->ct->add('post', '1', 'user-2', 'B');
        $this->ct->delete($id, 'user-1');
        $list = $this->ct->list('post', '1', false);
        $this->assertCount(1, $list);
    }

    public function testListIsEntityScoped(): void
    {
        $this->ct->add('post', '1', 'user-1', 'A');
        $this->ct->add('post', '2', 'user-1', 'B');
        $this->assertCount(1, $this->ct->list('post', '1'));
    }

    // ── count ─────────────────────────────────────────────────────────────────

    public function testCountIgnoresDeleted(): void
    {
        $id = $this->ct->add('post', '1', 'user-1', 'A');
        $this->ct->add('post', '1', 'user-2', 'B');
        $this->ct->delete($id, 'user-1');
        $this->assertSame(1, $this->ct->count('post', '1'));
    }

    // ── replies ───────────────────────────────────────────────────────────────

    public function testRepliesReturnsChildComments(): void
    {
        $id     = $this->ct->add('post', '1', 'user-1', 'Parent');
        $reply1 = $this->ct->add('post', '1', 'user-2', 'Reply 1', $id);
        $reply2 = $this->ct->add('post', '1', 'user-3', 'Reply 2', $id);
        $replies = $this->ct->replies($id);
        $this->assertCount(2, $replies);
    }

    public function testRepliesReturnsEmptyForNoReplies(): void
    {
        $id = $this->ct->add('post', '1', 'user-1', 'Alone');
        $this->assertSame([], $this->ct->replies($id));
    }
}
