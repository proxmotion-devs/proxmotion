<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Notes\InternalNotes;
use App\Http\Controllers\Controller;
use App\Models\Cluster;
use App\Models\InternalNote;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Staff notes on servers, nodes and clusters (docs/adr/0091).
 */
class InternalNoteController extends Controller
{
    public function __construct(private readonly InternalNotes $notes) {}

    public function storeForServer(Request $request, Server $server, #[CurrentUser] User $admin): RedirectResponse
    {
        return $this->store($request, $server, $admin);
    }

    public function storeForNode(Request $request, Node $node, #[CurrentUser] User $admin): RedirectResponse
    {
        return $this->store($request, $node, $admin);
    }

    public function storeForCluster(Request $request, Cluster $cluster, #[CurrentUser] User $admin): RedirectResponse
    {
        return $this->store($request, $cluster, $admin);
    }

    public function update(Request $request, InternalNote $internalNote, #[CurrentUser] User $admin): RedirectResponse
    {
        $this->ensureVisible($internalNote->subject, $admin);
        [$body, $pinned] = $this->input($request);
        $this->notes->change($internalNote, $body, $pinned, $admin, $request->ip());
        $this->toast('success', 'Note saved.');

        return back();
    }

    public function destroy(Request $request, InternalNote $internalNote, #[CurrentUser] User $admin): RedirectResponse
    {
        $this->ensureVisible($internalNote->subject, $admin);
        $this->notes->delete($internalNote, $admin, $request->ip());
        $this->toast('success', 'Note deleted.');

        return back();
    }

    private function store(Request $request, Server|Node|Cluster $subject, User $admin): RedirectResponse
    {
        $this->ensureVisible($subject, $admin);
        [$body, $pinned] = $this->input($request);
        $this->notes->write($subject, $body, $pinned, $admin, $request->ip());
        $this->toast('success', 'Note saved.');

        return back();
    }

    /**
     * @return array{string, bool}
     */
    private function input(Request $request): array
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:'.InternalNotes::MAX_LENGTH],
            'is_pinned' => ['boolean'],
        ]);

        return [(string) $data['body'], (bool) ($data['is_pinned'] ?? false)];
    }

    /** Writing notes never shows more than the administrator may open anyway. */
    private function ensureVisible(mixed $subject, User $admin): void
    {
        abort_unless($subject instanceof Server || $subject instanceof Node || $subject instanceof Cluster, 404);
        abort_unless($admin->hasPermission(InternalNotes::viewPermission($subject)), 403);
    }
}
