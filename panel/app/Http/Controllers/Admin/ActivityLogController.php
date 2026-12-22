<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Reports\ReportTable;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Database\Like;
use App\Support\Time\PanelTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The activity log (docs/adr/0067 §5.5): who did what to which record, with
 * the snapshots kept when it happened. Each user reads only the entries
 * their resource scope allows; exporting needs its own permission.
 */
class ActivityLogController extends Controller
{
    private const int PER_PAGE = 50;

    /** The most rows one CSV export writes. */
    private const int EXPORT_LIMIT = 100_000;

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $filters = $this->filters($request);

        $entries = $this->query($user, $filters)
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (AuditLog $entry): array => $this->present($entry));

        return Inertia::render('admin/activity/Index', [
            'entries' => $entries,
            'filters' => $filters,
            'sources' => AuditLog::SOURCES,
            'results' => AuditLog::RESULTS,
            'canExport' => $user->hasPermission(Permission::AuditExport),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();
        $filters = $this->filters($request);
        $query = $this->query($user, $filters)->orderByDesc('id')->limit(self::EXPORT_LIMIT);

        AuditLog::record('audit.exported', $user, null, ['filters' => array_filter($filters, fn ($value) => $value !== null)], $request->ip());

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, ['time', 'action', 'result', 'source', 'actor', 'actor_email', 'actor_role', 'ip_address', 'subject_type', 'subject_uuid', 'subject', 'vmid', 'addresses', 'message', 'details'], escape: '');

            foreach ($query->lazyById(500, 'id') as $entry) {
                $row = $this->present($entry);
                fputcsv($out, array_map(ReportTable::csvValue(...), [
                    $row['created_at'],
                    $row['action'],
                    $row['result'],
                    $row['source'],
                    $row['actor']['name'],
                    $row['actor']['email'],
                    $row['actor']['role'],
                    $row['ip_address'],
                    $row['subject']['type'],
                    $row['subject']['uuid'],
                    $row['subject']['label'],
                    $row['subject']['vmid'],
                    implode(' ', $row['subject']['addresses']),
                    $row['result_message'],
                    $row['properties'] === null ? null : json_encode($row['properties'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ]), escape: '');
            }

            fclose($out);
        }, 'activity-'.PanelTime::local(now())->format('Y-m-d').'.csv', ReportTable::CSV_HEADERS);
    }

    /**
     * @return array{q: string|null, action: string|null, result: string|null, source: string|null, subject: string|null, from: string|null, to: string|null}
     */
    private function filters(Request $request): array
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'max:64', 'regex:/^[a-z_.]+$/'],
            'result' => ['nullable', 'string', 'in:'.implode(',', AuditLog::RESULTS)],
            'source' => ['nullable', 'string', 'in:'.implode(',', AuditLog::SOURCES)],
            'subject' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $value = fn (string $key): ?string => isset($validated[$key]) && trim((string) $validated[$key]) !== '' ? trim((string) $validated[$key]) : null;

        return [
            'q' => $value('q'),
            'action' => $value('action'),
            'result' => $value('result'),
            'source' => $value('source'),
            'subject' => $value('subject'),
            'from' => $value('from'),
            'to' => $value('to'),
        ];
    }

    /**
     * @param  array{q: string|null, action: string|null, result: string|null, source: string|null, subject: string|null, from: string|null, to: string|null}  $filters
     * @return Builder<AuditLog>
     */
    private function query(User $user, array $filters): Builder
    {
        $query = AuditLog::query()->visibleTo($user);

        if ($filters['q'] !== null) {
            $pattern = Like::contains($filters['q']);
            $query->where(fn (Builder $query) => $query
                ->whereRaw("action like ? escape '!'", [$pattern])
                ->orWhereRaw("actor_name like ? escape '!'", [$pattern])
                ->orWhereRaw("actor_email like ? escape '!'", [$pattern])
                ->orWhereRaw("subject_label like ? escape '!'", [$pattern])
                ->orWhereRaw("ip_address like ? escape '!'", [$pattern]));
        }

        if ($filters['action'] !== null) {
            // `server.` matches every server action, `server.reinstalled` one.
            str_ends_with($filters['action'], '.')
                ? $query->whereRaw("action like ? escape '!'", [Like::escape($filters['action']).'%'])
                : $query->where('action', $filters['action']);
        }

        $filters['result'] === null || $query->where('result', $filters['result']);
        $filters['source'] === null || $query->where('source', $filters['source']);
        $filters['subject'] === null || $query->where(fn (Builder $query) => $query->where('subject_uuid', $filters['subject'])->orWhere('actor_uuid', $filters['subject']));
        $filters['from'] === null || $query->where('created_at', '>=', Carbon::parse($filters['from'], PanelTime::zone())->startOfDay()->utc());
        $filters['to'] === null || $query->where('created_at', '<=', Carbon::parse($filters['to'], PanelTime::zone())->endOfDay()->utc());

        return $query;
    }

    /**
     * @return array{id: int, created_at: string|null, action: string, result: string|null, result_message: string|null, source: string|null, ip_address: string|null, user_agent: string|null, actor: array{kind: string, uuid: string|null, name: string|null, email: string|null, role: string|null}, subject: array{type: string|null, uuid: string|null, label: string|null, vmid: int|null, addresses: list<string>}, properties: array<string, mixed>|null}
     */
    private function present(AuditLog $entry): array
    {
        return [
            'id' => $entry->id,
            'created_at' => $entry->created_at?->toIso8601String(),
            'action' => $entry->action,
            'result' => $entry->result,
            'result_message' => $entry->result_message,
            'source' => $entry->source,
            'ip_address' => $entry->ip_address,
            'user_agent' => $entry->user_agent,
            'actor' => [
                'kind' => match (true) {
                    $entry->api_token_id !== null || $entry->source === 'api' => 'token',
                    $entry->user_id !== null || $entry->actor_uuid !== null => 'user',
                    default => 'system',
                },
                'uuid' => $entry->actor_uuid,
                'name' => $entry->actor_name,
                'email' => $entry->actor_email,
                'role' => $entry->actor_role,
            ],
            'subject' => [
                'type' => $entry->subject_type === null ? null : class_basename($entry->subject_type),
                'uuid' => $entry->subject_uuid,
                'label' => $entry->subject_label,
                'vmid' => $entry->subject_vmid,
                'addresses' => $entry->subject_addresses ?? [],
            ],
            'properties' => $entry->properties,
        ];
    }
}
