<?php

declare(strict_types=1);

namespace App\Domain\Notes;

use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\InternalNote;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staff notes on servers, nodes and clusters (docs/adr/0091). The activity
 * log records that a note was written, changed or deleted, never its text:
 * the log cannot be edited, a note can.
 */
final class InternalNotes
{
    public const int MAX_LENGTH = 5000;

    /** Notes one record may have. */
    public const int MAX_PER_SUBJECT = 100;

    /**
     * The notes of a record, pinned ones first, then the newest.
     *
     * @return list<array<string, mixed>>
     */
    public static function describe(Server|Node|Cluster $subject): array
    {
        return array_values(self::of($subject)
            ->orderByDesc('is_pinned')->latest('id')
            ->get()
            ->map(fn (InternalNote $note) => [
                'uuid' => $note->uuid,
                'author' => $note->author,
                'body' => $note->body,
                'is_pinned' => $note->is_pinned,
                'edited_by' => $note->edited_by,
                'edited_at' => $note->edited_at?->toIso8601String(),
                'created_at' => $note->created_at?->toIso8601String(),
            ])
            ->all());
    }

    public function write(Server|Node|Cluster $subject, string $body, bool $pinned, User $author, ?string $ipAddress): InternalNote
    {
        return DB::transaction(function () use ($subject, $body, $pinned, $author, $ipAddress): InternalNote {
            $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->first();

            if (self::of($subject)->count() >= self::MAX_PER_SUBJECT) {
                throw ValidationException::withMessages(['body' => __('At most :max notes can be kept here. Delete one first.', ['max' => (string) self::MAX_PER_SUBJECT])]);
            }

            $note = new InternalNote;
            $note->forceFill([
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => $subject->id,
                'user_id' => $author->id,
                'author' => $author->name,
                'body' => $body,
                'is_pinned' => $pinned,
            ])->save();
            AuditLog::record('note.created', $author, $subject, ['note' => $note->uuid, 'pinned' => $pinned], $ipAddress);

            return $note;
        });
    }

    public function change(InternalNote $note, string $body, bool $pinned, User $editor, ?string $ipAddress): void
    {
        DB::transaction(function () use ($note, $body, $pinned, $editor, $ipAddress): void {
            $textChanged = $note->body !== $body;
            $note->forceFill([
                'body' => $body,
                'is_pinned' => $pinned,
                // Pinning alone is no edit.
                ...($textChanged ? ['edited_by' => $editor->name, 'edited_at' => now()] : []),
            ]);

            if (! $note->isDirty()) {
                return;
            }

            $note->save();
            AuditLog::record('note.updated', $editor, $note->subject, ['note' => $note->uuid, 'text_changed' => $textChanged, 'pinned' => $pinned], $ipAddress);
        });
    }

    public function delete(InternalNote $note, User $actor, ?string $ipAddress): void
    {
        DB::transaction(function () use ($note, $actor, $ipAddress): void {
            AuditLog::record('note.deleted', $actor, $note->subject, ['note' => $note->uuid, 'author' => $note->author], $ipAddress);
            $note->delete();
        });
    }

    /** Delete the notes of a cluster that is removed from the panel, and of its nodes. */
    public static function forget(Cluster $cluster): void
    {
        self::of($cluster)->delete();
        InternalNote::query()->where('subject_type', (new Node)->getMorphClass())
            ->whereIn('subject_id', Node::withTrashed()->where('cluster_id', $cluster->id)->select('id'))
            ->delete();
    }

    /** What an administrator needs to see the record, and so its notes. */
    public static function viewPermission(Server|Node|Cluster|null $subject): Permission
    {
        return match (true) {
            $subject instanceof Node => Permission::NodesView,
            $subject instanceof Cluster => Permission::ClustersView,
            default => Permission::ServersView,
        };
    }

    /**
     * @return Builder<InternalNote>
     */
    private static function of(Server|Node|Cluster $subject): Builder
    {
        return InternalNote::query()->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->id);
    }
}
