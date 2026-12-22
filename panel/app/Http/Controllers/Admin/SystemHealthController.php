<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Access\AccessScope;
use App\Domain\Health\FailedJobs;
use App\Domain\Health\SystemHealth;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\ErrorEpisode;
use App\Models\ErrorGroup;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class SystemHealthController extends Controller
{
    public function __invoke(Request $request, SystemHealth $health): Response
    {
        $user = $request->user() ?? abort(403);

        return Inertia::render('admin/SystemHealth', [
            'checks' => $health->checks(),
            'problems' => $user->hasPermission(Permission::ErrorsView) ? $this->problems($user) : (object) [],
            // By cause: like errors without a placement, only for users without a resource scope.
            'failedJobs' => $user->hasPermission(Permission::ErrorsView) && AccessScope::for($user)->unrestricted ? $this->failedJobs() : [],
            'canRemoveFailedJobs' => $user->hasPermission(Permission::ErrorsResolve),
        ]);
    }

    /**
     * @return list<array<string, string|int>>
     */
    private function failedJobs(): array
    {
        try {
            return FailedJobs::groups();
        } catch (QueryException) {
            return [];
        }
    }

    /**
     * The entry of the error center for each check that ever failed: since
     * when it fails, or when its latest problem was solved.
     *
     * @return object|array<string, array{uuid: string, opened_at: string|null, recovered_at: string|null, lasted: string|null}>
     */
    private function problems(User $user): object|array
    {
        try {
            $problems = ErrorGroup::query()->visibleTo($user)->where('source', 'health')->whereNotNull('operation')->orderBy('last_seen_at')->get()
                ->mapWithKeys(fn (ErrorGroup $group): array => [(string) $group->operation => [
                    'uuid' => $group->uuid,
                    'opened_at' => $group->opened_at?->toIso8601String(),
                    'recovered_at' => $group->recovered_at?->toIso8601String(),
                    'lasted' => $group->recovered_at === null ? null : ErrorEpisode::length($group->opened_at, $group->recovered_at, $group->recovered_by, $group->last_seen_at),
                ]])->all();
        } catch (QueryException) {
            // The page still has to say what is wrong with the database.
            $problems = [];
        }

        return $problems === [] ? (object) [] : $problems;
    }
}
