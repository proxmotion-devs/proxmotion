<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * One certificate of GET /nodes/{node}/certificates/info: the cluster's root
 * CA (pve-root-ca.pem), the node's own certificate (pve-ssl.pem) and a custom
 * one that replaces it in pveproxy (pveproxy-ssl.pem).
 */
final readonly class NodeCertificate
{
    public const string ROOT_CA = 'pve-root-ca.pem';

    public const string NODE = 'pve-ssl.pem';

    public const string CUSTOM = 'pveproxy-ssl.pem';

    public function __construct(
        public string $filename,
        public string $pem,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            filename: (string) ($data['filename'] ?? ''),
            pem: (string) ($data['pem'] ?? ''),
        );
    }

    /**
     * The SHA-256 fingerprint of the PEM itself, as Proxmox writes it
     * (upper-case pairs separated by colons); null when it is no certificate.
     * Never Proxmox's own `fingerprint` field: the PEM is what is checked.
     */
    public function fingerprint(): ?string
    {
        $digest = @openssl_x509_fingerprint($this->pem, 'sha256');

        return is_string($digest) ? implode(':', str_split(strtoupper($digest), 2)) : null;
    }
}
