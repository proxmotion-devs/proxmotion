<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Models\BackupExport;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Closure;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final readonly class S3Export implements ExportDriver
{
    private S3Client $client;

    /** @var array{Bucket:string,Key:string} */
    private array $object;

    public function __construct(private BackupExport $export)
    {
        $config = $export->target->config;
        $endpoint = $config['endpoint'];
        $scheme = parse_url($endpoint, PHP_URL_SCHEME);
        $host = (string) parse_url($endpoint, PHP_URL_HOST);
        $port = parse_url($endpoint, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80);
        if ($scheme !== 'https' && ! ($scheme === 'http' && $config['allow_http'])) {
            throw new RuntimeException;
        }
        $ip = StorageConnection::address($host);
        $address = StorageConnection::literal($ip);
        $this->object = ['Bucket' => $config['bucket'], 'Key' => $export->uuid.'.vma'];
        $this->client = new S3Client([
            'version' => 'latest', 'region' => $config['region'], 'endpoint' => $endpoint, 'use_path_style_endpoint' => true,
            'credentials' => ['key' => $config['key'], 'secret' => $config['secret']], 'retries' => 0,
            'http_handler' => self::transport($scheme, $host, $port, $address),
        ]);
    }

    /**
     * Sends the SDK's requests to the checked address only. Checks even requests rebuilt
     * inside the SDK (region redirects) and never uses ambient proxy settings.
     *
     * @return Closure(RequestInterface, array<string, mixed>): PromiseInterface
     */
    public static function transport(string $scheme, string $host, int $port, string $address): Closure
    {
        return static function (RequestInterface $request, array $options) use ($scheme, $host, $port, $address): PromiseInterface {
            $uri = $request->getUri();
            if ($uri->getHost() !== $host || $uri->getScheme() !== $scheme || ($uri->getPort() ?? ($scheme === 'https' ? 443 : 80)) !== $port) {
                throw new RuntimeException;
            }
            // Guzzle refuses CURLOPT_PROXY and CURLOPT_FOLLOWLOCATION here: it sets both itself.
            $options['curl'] = [CURLOPT_RESOLVE => ["{$host}:{$port}:{$address}"]];
            $options['proxy'] = '';
            $options['connect_timeout'] = 10;
            $options['timeout'] ??= 90;
            $options['allow_redirects'] = false;

            // Raw curl has no redirect middleware. Reject non-success responses
            // explicitly rather than letting the SDK parse them as success.
            return (new CurlHandler)($request, $options)->then(static function (ResponseInterface $response) use ($request): PromiseInterface {
                $status = $response->getStatusCode();
                if ($status < 200 || $status >= 300) {
                    return new RejectedPromise(['exception' => new RuntimeException, 'response' => $response]);
                }
                if ($request->hasHeader('Range') && $status !== 206) {
                    throw new RuntimeException;
                }

                return Create::promiseFor($response);
            });
        };
    }

    public function write(int $part, int $offset, $stream): void
    {
        $state = $this->export->checkpoint ?? [];
        if (! isset($state['upload'])) {
            $state['upload'] = $this->client->createMultipartUpload($this->object)['UploadId'];
            $this->export->forceFill(['checkpoint' => $state])->save();
        }
        $result = $this->client->uploadPart($this->object + ['PartNumber' => $part, 'UploadId' => $state['upload'], 'Body' => $stream]);
        $state['parts'][$part] = ['ETag' => $result['ETag'], 'PartNumber' => $part];
        $this->export->checkpoint = $state;
    }

    public function complete(): void
    {
        $state = $this->export->checkpoint ?? throw new RuntimeException;
        try {
            // A provider may need minutes to put a large archive together before it answers.
            $this->client->completeMultipartUpload($this->object + [
                'UploadId' => $state['upload'], 'MultipartUpload' => ['Parts' => array_values($state['parts'])],
                '@http' => ['timeout' => 300],
            ]);
        } catch (S3Exception $e) {
            // Completion may have succeeded before the worker lost the response.
            if ($e->getAwsErrorCode() !== 'NoSuchUpload') {
                throw $e;
            }
            $this->open();
        }
    }

    public function open(): Archive
    {
        $size = $this->export->size_bytes;
        if ((int) $this->client->headObject($this->object)['ContentLength'] !== $size) {
            throw new RuntimeException;
        }

        return new Archive($size, function (int $offset, int $length) {
            $end = $offset + $length - 1;
            $result = $this->client->getObject($this->object + ['Range' => "bytes={$offset}-{$end}"]);

            return (string) $result['Body']->read($length);
        });
    }

    public function remove(): void
    {
        $upload = $this->export->checkpoint['upload'] ?? null;
        if ($upload) {
            try {
                $this->client->abortMultipartUpload($this->object + ['UploadId' => $upload]);
            } catch (S3Exception $e) {
                if ($e->getAwsErrorCode() !== 'NoSuchUpload') {
                    throw $e;
                }
            }
        }
        $this->client->deleteObject($this->object);
    }
}
