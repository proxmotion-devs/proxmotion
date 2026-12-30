<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Notice;
use App\Models\NoticeDelivery;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The notifications of the panel (docs/adr/0096): what happened, whether it
 * is over, who took care of it and where it was sent. Everyone reads those
 * about records they may see.
 */
class NoticeController extends Controller
{
    private const int PER_PAGE = 25;

    private const array STATES = ['open', 'acknowledged', 'resolved', 'all'];

    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $validated = $request->validate([
            'state' => ['nullable', Rule::in(self::STATES)],
            'severity' => ['nullable', Rule::in(NotificationEvent::SEVERITIES)],
            'category' => ['nullable', Rule::in(NotificationEvent::CATEGORIES)],
            'incident' => ['nullable', 'uuid'],
        ]);
        $filters = ['state' => $validated['state'] ?? 'open', 'severity' => $validated['severity'] ?? null, 'category' => $validated['category'] ?? null, 'incident' => $validated['incident'] ?? null];
        // Addresses of other administrators are theirs to see who may see administrators.
        $addresses = $user->hasPermission(Permission::UsersView);

        $notices = Notice::query()->visibleTo($user)
            ->when($filters['state'] === 'open', fn ($query) => $query->open())
            ->when($filters['state'] === 'acknowledged', fn ($query) => $query->whereNotNull('acknowledged_at')->whereNull('resolved_at'))
            ->when($filters['state'] === 'resolved', fn ($query) => $query->whereNotNull('resolved_at'))
            ->when($filters['severity'] !== null, fn ($query) => $query->where('severity', $filters['severity']))
            ->when($filters['category'] !== null, fn ($query) => $query->whereIn('event', array_values(array_filter(
                NotificationEvent::cases(), fn (NotificationEvent $event): bool => $event->category() === $filters['category'],
            ))))
            ->when($filters['incident'] !== null, fn ($query) => $query->where('incident', $filters['incident']))
            ->with('deliveries')
            ->latest('last_at')->orderByDesc('id')
            ->paginate(self::PER_PAGE)->withQueryString();
        // Only what they may see counts as part of the incident.
        $sizes = Notice::query()->visibleTo($user)->whereIn('incident', $notices->getCollection()->pluck('incident')->filter()->unique())
            ->groupBy('incident')->selectRaw('incident, count(*) as total')->toBase()->pluck('total', 'incident');
        $notices->through(fn (Notice $notice): array => $this->present($notice, $user, $addresses, (int) ($sizes[$notice->incident] ?? 0)));

        return Inertia::render('admin/notices/Index', [
            'notices' => $notices,
            'filters' => $filters,
            'severities' => NotificationEvent::SEVERITIES,
            'categories' => NotificationEvent::CATEGORIES,
            'canAcknowledge' => $user->hasPermission(Permission::ErrorsResolve),
        ]);
    }

    /** Someone takes care of these: no more reminders. */
    public function acknowledge(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        /** @var array{notices: list<string>} $validated */
        $validated = $request->validate([
            'notices' => ['required', 'array', 'list', 'max:'.self::PER_PAGE],
            'notices.*' => ['uuid', 'distinct'],
        ]);
        $notices = Notice::query()->visibleTo($user)->open()->whereIn('uuid', $validated['notices'])->get();

        foreach ($notices as $notice) {
            $notice->forceFill(['acknowledged_at' => now(), 'acknowledged_by' => $user->name])->save();
            AuditLog::record('notification.acknowledged', $user, null, ['notification' => $notice->uuid, 'event' => $notice->event->value], $request->ip());
        }

        if ($notices->isNotEmpty()) {
            $this->toast('success', 'Marked as taken care of.');
        }

        return back();
    }

    /** Without the host: the address the panel is opened with may differ from APP_URL. */
    private static function path(?string $url): ?string
    {
        $parts = $url === null ? false : parse_url($url);
        $path = $parts === false ? null : ($parts['path'] ?? null);

        if ($path === null || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        return $path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    /** @return array<string, mixed> */
    private function present(Notice $notice, User $user, bool $addresses, int $size): array
    {
        $alert = $notice->alert(viewer: $user);

        return [
            'uuid' => $notice->uuid,
            'severity' => $notice->severity,
            'category' => $notice->event->category(),
            'event' => $notice->event->label(),
            'subject' => $alert->title(),
            'lines' => $alert->paragraphs(),
            'path' => self::path($notice->url),
            'occurrences' => $notice->occurrences,
            'lasts' => $notice->event->lasts(),
            'first_at' => $notice->first_at?->toIso8601String(),
            'last_at' => $notice->last_at?->toIso8601String(),
            'acknowledged_at' => $notice->acknowledged_at?->toIso8601String(),
            'acknowledged_by' => $notice->acknowledged_by,
            'resolved_at' => $notice->resolved_at?->toIso8601String(),
            'incident' => $size > 1 ? ['uuid' => $notice->incident, 'others' => $size - 1] : null,
            'held' => $notice->is_held && $notice->resolved_at === null,
            'deliveries' => $notice->deliveries->map(fn (NoticeDelivery $delivery): array => [
                'id' => $delivery->id,
                'kind' => $delivery->kind,
                'channel' => $delivery->channel,
                'recipient' => $addresses ? $delivery->recipient : null,
                'status' => $delivery->status,
                'error' => $delivery->error === null ? null : __($delivery->error),
                'at' => ($delivery->finished_at ?? $delivery->queued_at)?->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
