<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Infrastructure\CephOverview;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CephIndexRequest;
use Inertia\Inertia;
use Inertia\Response;

class CephController extends Controller
{
    /** The Ceph clusters Proxmox manages, read only (docs/adr/0106). */
    public function index(CephIndexRequest $request, CephOverview $overview): Response
    {
        return Inertia::render('admin/ceph/Index', $overview->page($request->filled('cluster') ? (string) $request->string('cluster') : null));
    }
}
