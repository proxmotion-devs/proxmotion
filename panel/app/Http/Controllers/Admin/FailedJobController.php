<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Access\AccessScope;
use App\Domain\Health\FailedJobs;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class FailedJobController extends Controller
{
    public function destroy(Request $request, string $key): RedirectResponse
    {
        $user = $request->user() ?? abort(403);
        // Failed jobs have no placement, like the errors only unrestricted users see.
        abort_unless(AccessScope::for($user)->unrestricted, 404);
        $until = (int) $request->validate(['until' => ['required', 'integer', 'min:1']])['until'];

        if (FailedJobs::forget($key, $until, $user, $request->ip()) > 0) {
            $this->toast('success', 'Failed jobs removed.');
        } else {
            $this->toast('success', 'These failed jobs are gone already.');
        }

        return back();
    }
}
