<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Errors\ErrorCatalog;
use App\Domain\Errors\ErrorChecks;
use App\Domain\Errors\ErrorCode;
use App\Domain\Errors\ErrorEvent;
use App\Domain\Errors\ErrorResolutions;
use App\Domain\Errors\HealthErrors;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Cluster;
use App\Models\ErrorEpisode;
use App\Models\ErrorGroup;
use App\Models\ErrorOccurrence;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Support\Database\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The error center (docs/adr/0073): what failed, what it means and how to
 * fix it. Everything is read through visibleTo(), so an error of a record
 * the administrator may not see does not exist for them.
 */
class ErrorController extends Controller
{
    private const int PER_PAGE = 50;

    /** Past problems loaded at a time while scrolling. */
    private const int PAST_PER_PAGE = 20;

    private const array SOURCES = [
        'task', 'verification', 'script', 'app', 'app_run', 'bulk_order', 'template_copy', 'sync', 'webhook', 'dns',
        'queue', 'command', 'web', 'browser', 'health', 'panel', 'panel_backup', 'panel_backup_copy', 'panel_backup_email', 'backup_export', 'upgrade', 'install',
    ];

    public function index(Request $request, HealthErrors $health): Response
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'severity' => ['nullable', Rule::in(ErrorGroup::SEVERITIES)],
            'source' => ['nullable', Rule::in(self::SOURCES)],
            'code' => ['nullable', Rule::enum(ErrorCode::class)],
            'subject' => ['nullable', 'uuid'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $value = fn (string $key): ?string => isset($validated[$key]) && trim((string) $validated[$key]) !== '' ? trim((string) $validated[$key]) : null;
        $filters = ['severity' => $value('severity'), 'source' => $value('source'), 'code' => $value('code'), 'subject' => $value('subject'), 'q' => $value('q')];

        // The scheduler may be what is down: opening the page looks as well, after the response.
        if ($user->hasPermission(Permission::SystemHealthView)) {
            defer(function () use ($health): void {
                Cache::lock('errors:collect-page', 60)->get() && $health->collect();
            });
        }

        $matching = fn (): Builder => $this->filter(ErrorGroup::query()->visibleTo($user), $filters);

        $errors = $matching()->unresolvedFor($user)->whereNull('recovered_at')
            ->latest('last_seen_at')->orderByDesc('id')->paginate(self::PER_PAGE)->withQueryString()
            ->through(fn (ErrorGroup $group): array => $this->present($group, false));

        return Inertia::render('admin/errors/Index', [
            'errors' => $errors,
            // Over, or resolved by this administrator: loaded further while scrolling.
            'past' => Inertia::scroll(function () use ($matching, $user): Paginator {
                $past = $matching()
                    ->where(fn (Builder $query) => $query->whereNotNull('recovered_at')->orWhere(fn (Builder $query) => $query->resolvedFor($user)))
                    ->orderByRaw('coalesce(recovered_at, last_seen_at) desc')->orderByDesc('id')
                    ->simplePaginate(self::PAST_PER_PAGE, pageName: 'past');
                $resolved = $this->resolved($user, $past->getCollection()->modelKeys());

                return $past->through(fn (ErrorGroup $group): array => $this->present($group, in_array($group->id, $resolved, true)));
            })->matchOn('data.uuid'),
            'filters' => $filters,
            'severities' => ErrorGroup::SEVERITIES,
            'sources' => self::SOURCES,
            'codes' => ErrorGroup::query()->visibleTo($user)->distinct()->orderBy('code')->pluck('code'),
            'canResolve' => $user->hasPermission(Permission::ErrorsResolve),
        ]);
    }

    /**
     * @param  Builder<ErrorGroup>  $query
     * @param  array<string, string|null>  $filters
     * @return Builder<ErrorGroup>
     */
    private function filter(Builder $query, array $filters): Builder
    {
        foreach (['severity' => 'severity', 'source' => 'source', 'code' => 'code', 'subject' => 'subject_uuid'] as $filter => $column) {
            $filters[$filter] === null || $query->where($column, $filters[$filter]);
        }

        if ($filters['q'] !== null) {
            $pattern = Like::contains($filters['q']);
            $query->where(fn (Builder $query) => $query
                ->whereRaw("code like ? escape '!'", [$pattern])
                ->orWhereRaw("operation like ? escape '!'", [$pattern])
                ->orWhereRaw("subject_label like ? escape '!'", [$pattern])
                ->orWhereRaw("summary like ? escape '!'", [$pattern])
                // The reference number of an error page or a log line.
                ->orWhereRaw("recent_references like ? escape '!'", [$pattern])
                ->orWhereHas('samples', fn (Builder $query) => $query->where('correlation_id', $filters['q'])));
        }

        return $query;
    }

    public function show(Request $request, ErrorGroup $errorGroup, ErrorChecks $checks): Response
    {
        $user = $this->authorizeView($request, $errorGroup);
        $entry = ErrorCatalog::entry($errorGroup->errorCode());

        return Inertia::render('admin/errors/Show', [
            'error' => [
                ...$this->present($errorGroup, $this->resolved($user, [$errorGroup->id]) !== []),
                'explanation' => $entry['explanation'],
                'steps' => $entry['steps'],
                'guide' => $entry['guide'],
                'help' => $entry['help'],
                'href' => $this->subjectLink($errorGroup, $user),
                'place' => $this->place($errorGroup),
                'opened_at' => $errorGroup->opened_at?->toIso8601String(),
                'closes' => $errorGroup->recovered_at === null ? ErrorChecks::closes($errorGroup) : null,
                'can_check' => $checks->available($errorGroup, $user),
            ],
            'episodes' => $errorGroup->episodes()->latest('id')->get()
                ->map(fn (ErrorEpisode $episode): array => [
                    'id' => $episode->id,
                    'opened_at' => $episode->opened_at?->toIso8601String(),
                    'ended_at' => $episode->ended_at?->toIso8601String(),
                    'ended_by' => $episode->ended_by?->value,
                    'lasted' => ErrorEpisode::length($episode->opened_at, $episode->ended_at, $episode->ended_by, $episode->last_seen_at),
                    'occurrences' => $episode->occurrences,
                ]),
            'samples' => $errorGroup->samples()->latest('occurred_at')->latest('id')->limit(20)->get()
                ->map(fn (ErrorOccurrence $sample): array => [
                    'uuid' => $sample->event_uuid,
                    'occurred_at' => $sample->occurred_at->toIso8601String(),
                    'sample' => $sample->sample,
                    'parameters' => ErrorEvent::named($sample->parameters ?? []),
                    'stage' => $sample->stage,
                    'release' => $sample->release,
                    'reference' => $sample->correlation_id,
                ]),
            'canResolve' => $user->hasPermission(Permission::ErrorsResolve),
        ]);
    }

    /**
     * Look now whether the error is still there (docs/adr/0073 §2).
     */
    public function check(Request $request, ErrorGroup $errorGroup, ErrorChecks $checks): RedirectResponse
    {
        $user = $this->authorizeView($request, $errorGroup);
        abort_unless($checks->permitted($errorGroup, $user), 403);

        // The page was open while it ended, or while its server or cluster changed.
        if (! $checks->available($errorGroup, $user)) {
            $errorGroup->recovered_at === null
                ? $this->toast('error', 'This error cannot be checked right now.')
                : $this->toast('success', 'This error is already solved.');

            return back();
        }

        try {
            $this->toast(...$checks->run($errorGroup, $user));
        } catch (ProvisioningException $e) {
            $this->toast('error', $e->getMessage(), $e->replacements());
        }

        return back();
    }

    public function resolve(Request $request, ErrorGroup $errorGroup, ErrorResolutions $resolutions): RedirectResponse
    {
        $user = $this->authorizeView($request, $errorGroup);
        $generation = (int) $request->validate(['generation' => ['required', 'integer', 'min:1']])['generation'];

        $resolutions->resolve($errorGroup, $user, $generation, $request->ip());
        $this->toast('success', 'Marked as resolved for you.');

        return back();
    }

    public function reopen(Request $request, ErrorGroup $errorGroup, ErrorResolutions $resolutions): RedirectResponse
    {
        $user = $this->authorizeView($request, $errorGroup);

        $resolutions->reopen($errorGroup, $user, $request->ip());
        $this->toast('success', 'The error is open again for you.');

        return back();
    }

    private function authorizeView(Request $request, ErrorGroup $group): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(ErrorGroup::query()->visibleTo($user)->whereKey($group->id)->exists(), 404);

        return $user;
    }

    /**
     * @param  array<int|string, mixed>  $ids
     * @return list<int>
     */
    private function resolved(User $user, array $ids): array
    {
        return array_values(ErrorGroup::query()->whereIn('id', $ids)->resolvedFor($user)->get(['id'])->map(fn (ErrorGroup $group): int => $group->id)->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ErrorGroup $group, bool $resolved): array
    {
        return [
            'uuid' => $group->uuid,
            'code' => $group->code,
            'title' => ErrorCatalog::entry($group->errorCode())['title'],
            'severity' => $group->severity,
            'source' => $group->source,
            'operation' => $group->operation,
            // What the health checks say is one of the panel's own sentences.
            'summary' => $group->source === 'health' && $group->summary !== null
                ? ErrorEvent::phrase($group->parameters ?? [], translate: true) ?? __($group->summary)
                : $group->summary,
            // Empty ones ('—') too: a placeholder must never be left in the text.
            'parameters' => array_replace(array_fill_keys($group->errorCode()->parameters(), '—'), ErrorEvent::named($group->parameters ?? [])),
            'subject' => ['type' => $group->subject_type, 'uuid' => $group->subject_uuid, 'label' => $group->subject_label],
            'occurrences' => $group->occurrences,
            'lasting' => $group->lasting(),
            'generation' => $group->generation,
            'first_seen_at' => $group->first_seen_at?->toIso8601String(),
            'last_seen_at' => $group->last_seen_at?->toIso8601String(),
            'recovered_at' => $group->recovered_at?->toIso8601String(),
            'recovered_by' => $group->recovered_by?->value,
            'lasted' => $group->recovered_at === null ? null : ErrorEpisode::length($group->opened_at, $group->recovered_at, $group->recovered_by, $group->last_seen_at),
            'resolved' => $resolved,
        ];
    }

    /**
     * Where it happened, as far as those records still exist.
     */
    private function place(ErrorGroup $group): ?string
    {
        $names = array_filter([
            $group->location_id === null ? null : Location::query()->whereKey($group->location_id)->value('name'),
            $group->cluster_id === null ? null : Cluster::query()->whereKey($group->cluster_id)->value('name'),
            $group->node_id === null ? null : Node::query()->whereKey($group->node_id)->value('name'),
        ], is_string(...));

        return $names === [] ? null : implode(' · ', array_unique($names));
    }

    /**
     * The page of the record, while it exists and the administrator may open it.
     */
    private function subjectLink(ErrorGroup $group, User $user): ?string
    {
        if ($group->subject_uuid === null) {
            return null;
        }

        [$query, $route, $permission] = match ($group->subject_type) {
            'Server' => [Server::query()->inScope(), 'admin.servers.show', Permission::ServersView],
            'Cluster' => [Cluster::query()->inScope(), 'admin.clusters.show', Permission::ClustersView],
            'Node' => [Node::query()->inScope(), 'admin.nodes.show', Permission::NodesView],
            'IpPool' => [IpPool::query()->inScope(), 'admin.ip-pools.show', Permission::IpPoolsView],
            'WebhookEndpoint', 'BillingSystem' => [null, 'admin.billing-systems.index', Permission::BillingView],
            default => [null, null, null],
        };

        if ($route === null || $permission === null || ! $user->hasPermission($permission)) {
            return null;
        }

        if ($query === null) {
            return route($route);
        }

        return (clone $query)->where('uuid', $group->subject_uuid)->exists() ? route($route, $group->subject_uuid) : null;
    }
}
