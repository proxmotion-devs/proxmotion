<?php

declare(strict_types=1);

namespace App\Domain\Errors;

use App\Domain\Networking\ReverseDns\ReverseDnsFailed;
use App\Domain\PanelBackups\PanelBackupFailed;
use App\Domain\Servers\GuestScriptFailed;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\Stages\TaskDeadlineExceeded;
use App\Proxmox\Exceptions\GuestAgentException;
use App\Proxmox\Exceptions\GuestCommandDisabled;
use App\Proxmox\Exceptions\ProxmoxAuthenticationFailed;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\Exceptions\ProxmoxTaskFailed;
use App\Proxmox\Exceptions\ProxmoxTlsVerificationFailed;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use Illuminate\Http\Client\RequestException;
use PDOException;
use RedisException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Which code an exception gets (docs/adr/0073 §3): its class first, then a
 * few tested patterns of Proxmox's own messages; null when nothing is known.
 */
final class ExceptionCodes
{
    public static function for(Throwable $e): ?ErrorCode
    {
        return match (true) {
            // Subclasses before the classes they extend.
            $e instanceof ProxmoxTlsVerificationFailed => ErrorCode::ProxmoxTlsFailed,
            $e instanceof ProxmoxUnreachable => ErrorCode::ProxmoxUnreachable,
            $e instanceof ProxmoxAuthenticationFailed => ErrorCode::ProxmoxAccessDenied,
            $e instanceof GuestCommandDisabled => ErrorCode::GuestCommandDisabled,
            $e instanceof GuestAgentException => str_contains($e->getMessage(), 'does not answer') ? ErrorCode::GuestAgentUnavailable : ErrorCode::GuestCommandFailed,
            $e instanceof GuestScriptFailed => str_contains($e->getMessage(), 'guest agent did not answer') ? ErrorCode::GuestAgentUnavailable : null,
            $e instanceof ForeignVm => ErrorCode::ForeignVm,
            $e instanceof TaskDeadlineExceeded => ErrorCode::TaskDeadlineExceeded,
            $e instanceof ProxmoxTaskFailed => self::forMessage($e->getMessage()) ?? ErrorCode::ProxmoxTaskFailed,
            $e instanceof ProxmoxRequestFailed, $e instanceof ProxmoxException => self::forMessage($e->getMessage()) ?? ErrorCode::ProxmoxRequestFailed,
            $e instanceof ReverseDnsFailed => ErrorCode::DnsPublishFailed,
            $e instanceof PanelBackupFailed => ErrorCode::PanelBackupFailed,
            $e instanceof TransportExceptionInterface => ErrorCode::MailDeliveryFailed,
            $e instanceof RedisException => ErrorCode::RedisUnavailable,
            $e instanceof PDOException => ErrorCode::DatabaseFailed,
            default => null,
        };
    }

    public static function forMessage(string $message): ?ErrorCode
    {
        return match (true) {
            preg_match("/bridge '?[\w.-]+'? does not exist/i", $message) === 1 => ErrorCode::NetworkBridgeMissing,
            preg_match('/no space left|not enough (?:free )?space|insufficient free space|out of space|lacks free space/i', $message) === 1 => ErrorCode::StorageFull,
            preg_match("/VM is locked|CT is locked|can't lock file/i", $message) === 1 => ErrorCode::VmLocked,
            preg_match('/Permission check failed/i', $message) === 1 => ErrorCode::ProxmoxAccessDenied,
            default => null,
        };
    }

    /**
     * What may be kept of its message. Queries hold values and HTTP errors a
     * piece of the response, so only their codes are.
     */
    public static function message(Throwable $e): string
    {
        return match (true) {
            $e instanceof PDOException => 'SQLSTATE '.$e->getCode(),
            $e instanceof RequestException => 'HTTP '.$e->response->status(),
            default => $e->getMessage(),
        };
    }

    /**
     * Its class and where it was thrown, without the directory.
     */
    public static function origin(Throwable $e): string
    {
        return class_basename($e).', '.basename($e->getFile()).':'.$e->getLine();
    }
}
