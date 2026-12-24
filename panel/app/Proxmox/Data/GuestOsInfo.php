<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * GET /nodes/{node}/qemu/{vmid}/agent/get-osinfo (the guest agent's
 * guest-get-osinfo). The guest decides what it says, so only short printable
 * text is taken over.
 */
final readonly class GuestOsInfo
{
    public function __construct(
        /** E.g. "Debian GNU/Linux 13 (trixie)" or "Windows Server 2022 Standard". */
        public ?string $name,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromApi(array $data): self
    {
        return new self(self::text($data['pretty-name'] ?? null) ?? self::text($data['name'] ?? null));
    }

    public static function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= 255 && preg_match('/[[:cntrl:]]/u', $value) === 0 ? $value : null;
    }
}
