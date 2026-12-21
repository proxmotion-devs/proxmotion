<?php

declare(strict_types=1);

namespace App\Console\Commands\PanelBackups;

use App\Models\PanelBackup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Number;

#[Signature('panel-backups:list {--limit=20 : How many of the newest backups}')]
#[Description('List the panel backups of this installation (docs/adr/0068)')]
class ListPanelBackups extends Command
{
    public function handle(): int
    {
        $rows = PanelBackup::query()->latest('id')->limit(max(1, (int) $this->option('limit')))->get()
            ->map(fn (PanelBackup $backup): array => [
                $backup->uuid,
                $backup->kind,
                $backup->status,
                $backup->created_at?->toDateTimeString() ?? '',
                $backup->panel_version,
                $backup->size_bytes === null ? '' : Number::fileSize($backup->size_bytes),
                $backup->verify_ok === null ? '' : ($backup->verify_ok ? 'ok' : 'failed'),
                $backup->hasFile() ? (string) $backup->file : ($backup->file === null ? '' : '(not local) '.$backup->file),
            ]);

        $this->table(['UUID', 'Kind', 'Status', 'Created', 'Version', 'Size', 'Verified', 'File'], $rows->all());

        return self::SUCCESS;
    }
}
