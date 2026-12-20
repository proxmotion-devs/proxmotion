<?php

use App\Enums\Permission;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// Live statistics of one server (docs/adr/0036), for administrators who may view servers
// (docs/adr/0067 §2.7); the auth route runs behind the admin middleware (bootstrap/app.php).
Broadcast::channel('admin.servers.{server}', fn (User $user, Server $server): bool => $user->hasPermission(Permission::ServersView));
