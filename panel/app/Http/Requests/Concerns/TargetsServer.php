<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Models\Server;

trait TargetsServer
{
    private function targetServer(): Server
    {
        $server = $this->route('server');

        return $server instanceof Server ? $server : abort(404);
    }
}
