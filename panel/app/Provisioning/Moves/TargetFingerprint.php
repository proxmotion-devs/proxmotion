<?php

declare(strict_types=1);

namespace App\Provisioning\Moves;

use App\Models\Cluster;
use App\Models\Node;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Proxmox\Data\NodeCertificate;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClient;

/**
 * The fingerprint the source cluster checks when it connects to the target
 * node of a move to another cluster (docs/adr/0037 §5).
 *
 * Proxmox gives every node of a cluster its own certificate, signed by the
 * cluster's root CA, and `remote_migrate` takes the fingerprint of the
 * certificate the target node presents. Administrators save one fingerprint
 * per cluster: the node's own (moves to that node only) or the root CA's
 * (moves to any node). For the root CA, the target node's certificate is read
 * through the panel's connection, and its fingerprint is used only when that
 * certificate is signed by the CA whose PEM matches the saved fingerprint, so
 * the answer does not have to be trusted.
 */
final class TargetFingerprint
{
    /**
     * Null when no fingerprint is saved: the target's certificate is then
     * publicly trusted, and the source checks it against its CAs.
     *
     * @throws ProvisioningException when the saved fingerprint fits neither the node nor its CA
     * @throws ProxmoxException
     */
    public function for(Cluster $cluster, Node $node, ProxmoxClient $target): ?string
    {
        $saved = self::normalize($cluster->tls_fingerprint);

        if ($saved === null) {
            return null;
        }

        $certificates = [];
        foreach ($target->nodes()->certificates($node->name) as $certificate) {
            $certificates[$certificate->filename] = $certificate;
        }

        // pveproxy presents a custom certificate instead of the node's own when there is one.
        $presented = $certificates[NodeCertificate::CUSTOM] ?? $certificates[NodeCertificate::NODE] ?? null;
        $presentedFingerprint = $presented?->fingerprint();

        if ($presentedFingerprint === $saved) {
            return $saved;
        }

        $root = $certificates[NodeCertificate::ROOT_CA] ?? null;

        if ($presented !== null && $presentedFingerprint !== null && $root !== null && $root->fingerprint() === $saved
            && @openssl_x509_verify($presented->pem, $root->pem) === 1) {
            return $presentedFingerprint;
        }

        throw new ProvisioningException(
            'The certificate fingerprint saved for moves into :cluster is neither the certificate of node :node nor the root CA that signed it. Save the fingerprint of pve-root-ca.pem to allow moves to every node of the cluster.',
            ['cluster' => $cluster->name, 'node' => $node->name],
        );
    }

    public static function normalize(?string $fingerprint): ?string
    {
        $fingerprint = strtoupper(trim((string) $fingerprint));

        return $fingerprint === '' ? null : $fingerprint;
    }
}
