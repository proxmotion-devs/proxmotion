<?php

declare(strict_types=1);

namespace App\Domain\Apps;

use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Resources\GuestAgentResource;
use Illuminate\Support\Str;

/**
 * Reads the declared outputs a script left in its directory (docs/adr/0015):
 * texts and URLs from outputs.json, files from outputs/<filename>.
 */
final class GuestOutputs
{
    /** The largest output file stored. */
    public const MAX_FILE_BYTES = 1048576;

    /**
     * @param  list<RecipeOutput>  $declared
     * @return array<string, array{type: string, value: string, filename?: string|null}>
     *
     * @throws ProxmoxException
     */
    public static function read(GuestAgentResource $agent, int $vmid, string $directory, array $declared): array
    {
        $texts = [];
        $outputs = [];

        if (array_filter($declared, fn (RecipeOutput $output) => ! $output->isFile()) !== []) {
            try {
                $decoded = json_decode(self::withoutBom($agent->readFile($vmid, $directory.'/outputs.json')->content), true);
                $texts = is_array($decoded) ? $decoded : [];
            } catch (ProxmoxException) {
                $texts = [];
            }
        }

        foreach ($declared as $output) {
            if ($output->isFile()) {
                try {
                    $file = $agent->readFile($vmid, $directory.'/outputs/'.$output->filename);
                } catch (ProxmoxException) {
                    continue;
                }

                if (! $file->truncated && strlen($file->content) <= self::MAX_FILE_BYTES) {
                    $outputs[$output->key] = ['type' => 'file', 'value' => base64_encode($file->content), 'filename' => $output->filename];
                }

                continue;
            }

            $value = $texts[$output->key] ?? null;

            if (is_string($value) || is_int($value)) {
                $text = Str::limit((string) $value, 2000);

                if ($output->type === 'url' && preg_match('/^https?:\/\//i', $text) !== 1) {
                    continue;
                }

                $outputs[$output->key] = ['type' => $output->type, 'value' => $text];
            }
        }

        return $outputs;
    }

    /**
     * status.json of a script's directory: its state, step and message.
     *
     * @return array{state: string|null, step: string|null, message: string|null, progress: int|null}
     *
     * @throws ProxmoxException
     */
    public static function status(GuestAgentResource $agent, int $vmid, string $directory): array
    {
        $status = json_decode(self::withoutBom($agent->readFile($vmid, $directory.'/status.json')->content), true);
        $status = is_array($status) ? $status : [];

        return [
            'state' => is_string($status['status'] ?? null) ? $status['status'] : null,
            'step' => is_string($status['step'] ?? null) && $status['step'] !== '' ? $status['step'] : null,
            'message' => is_string($status['message'] ?? null) && $status['message'] !== '' ? $status['message'] : null,
            'progress' => is_int($status['progress'] ?? null) ? max(0, min(99, $status['progress'])) : null,
        ];
    }

    /**
     * The step and message of a status with secret values masked, the step
     * then shortened to what is stored (masked first, so no part of a secret
     * is left at the cut).
     *
     * @param  array{state: string|null, step: string|null, message: string|null, progress: int|null}  $status
     * @param  callable(string): string  $mask
     * @return array{state: string|null, step: string|null, message: string|null, progress: int|null}
     */
    public static function masked(array $status, callable $mask): array
    {
        return [
            ...$status,
            'step' => $status['step'] === null ? null : Str::limit($mask($status['step']), 197),
            'message' => $status['message'] === null ? null : Str::limit($mask($status['message']), 500),
        ];
    }

    /**
     * A Windows script may write JSON with a UTF-8 byte order mark (docs/adr/0029).
     */
    private static function withoutBom(string $json): string
    {
        return str_starts_with($json, "\u{FEFF}") ? substr($json, 3) : $json;
    }
}
