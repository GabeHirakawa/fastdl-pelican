<?php

namespace GabeHirakawa\Fastdl\Services;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use GabeHirakawa\Fastdl\Exceptions\FastdlException;
use GabeHirakawa\Fastdl\Models\StorageTarget;
use GabeHirakawa\Fastdl\Sync\EndpointGuard;
use Illuminate\Support\Str;
use Throwable;

/**
 * Everything the plugin does against a bucket. The secret key never leaves this class:
 * agents only receive the signed links it produces.
 */
class StorageClient
{
    private ?S3Client $client = null;

    public function __construct(private readonly StorageTarget $target) {}

    public static function for(StorageTarget $target): self
    {
        return new self($target);
    }

    public static function guard(): EndpointGuard
    {
        return new EndpointGuard((bool) config('fastdl.allow_private_endpoints', false));
    }

    public function client(): S3Client
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $config = [
            'version' => 'latest',
            'region' => $this->target->region ?: 'us-east-1',
            'credentials' => [
                'key' => $this->target->access_key,
                'secret' => $this->target->secret_key,
            ],
            'use_path_style_endpoint' => $this->target->path_style,
            // Only send the newer checksum headers when S3 requires them. Several S3-compatible
            // services reject them, and they cannot be part of a signed upload link.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'http' => ['connect_timeout' => 10, 'timeout' => 120],
            'retries' => 2,
        ];

        if ($this->target->endpoint) {
            if (($reason = self::guard()->check($this->target->endpoint)) !== null) {
                throw FastdlException::make('endpoint_' . $reason);
            }

            $config['endpoint'] = rtrim($this->target->endpoint, '/');
        }

        return $this->client = new S3Client($config);
    }

    public static function contentType(string $key): string
    {
        return str_ends_with($key, '.bz2') ? 'application/x-bzip2' : 'application/octet-stream';
    }

    /** @return array<string, string> */
    private function objectParams(string $key): array
    {
        $params = [
            'Bucket' => $this->target->bucket,
            'Key' => $key,
            'ContentType' => self::contentType($key),
        ];

        if ($this->target->cache_control) {
            $params['CacheControl'] = $this->target->cache_control;
        }

        return $params;
    }

    /**
     * A link that allows one PUT of exactly this key.
     *
     * @return array{url: string, headers: array<string, string>}
     */
    public function presignPut(string $key, int $minutes): array
    {
        $params = $this->objectParams($key);
        $command = $this->client()->getCommand('PutObject', $params);
        $request = $this->client()->createPresignedRequest($command, "+$minutes minutes");

        $headers = ['Content-Type' => $params['ContentType']];
        if (isset($params['CacheControl'])) {
            $headers['Cache-Control'] = $params['CacheControl'];
        }

        return ['url' => (string) $request->getUri(), 'headers' => $headers];
    }

    public function createMultipart(string $key): string
    {
        $result = $this->client()->createMultipartUpload($this->objectParams($key));

        return (string) $result['UploadId'];
    }

    /**
     * @return array<int, string> part number => signed link
     */
    public function presignParts(string $key, string $uploadId, int $parts, int $minutes): array
    {
        $urls = [];
        for ($number = 1; $number <= $parts; $number++) {
            $command = $this->client()->getCommand('UploadPart', [
                'Bucket' => $this->target->bucket,
                'Key' => $key,
                'UploadId' => $uploadId,
                'PartNumber' => $number,
            ]);

            $urls[$number] = (string) $this->client()->createPresignedRequest($command, "+$minutes minutes")->getUri();
        }

        return $urls;
    }

    /** @param array<int, array{number: int, etag: string}> $parts */
    public function completeMultipart(string $key, string $uploadId, array $parts): void
    {
        usort($parts, fn (array $a, array $b) => $a['number'] <=> $b['number']);

        $this->client()->completeMultipartUpload([
            'Bucket' => $this->target->bucket,
            'Key' => $key,
            'UploadId' => $uploadId,
            'MultipartUpload' => [
                'Parts' => array_map(fn (array $part) => ['PartNumber' => $part['number'], 'ETag' => $part['etag']], $parts),
            ],
        ]);
    }

    public function abortMultipart(string $key, string $uploadId): void
    {
        try {
            $this->client()->abortMultipartUpload(['Bucket' => $this->target->bucket, 'Key' => $key, 'UploadId' => $uploadId]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function putFile(string $key, string $path): void
    {
        $this->client()->putObject([...$this->objectParams($key), 'SourceFile' => $path]);
    }

    /**
     * @param  string[]  $keys
     * @return array<string, string> key => error, for keys that could not be deleted
     */
    public function deleteKeys(array $keys): array
    {
        $failed = [];

        foreach (array_chunk(array_values($keys), 500) as $chunk) {
            try {
                $result = $this->client()->deleteObjects([
                    'Bucket' => $this->target->bucket,
                    'Delete' => [
                        'Objects' => array_map(fn (string $key) => ['Key' => $key], $chunk),
                        'Quiet' => true,
                    ],
                ]);

                foreach ($result['Errors'] ?? [] as $error) {
                    $failed[(string) $error['Key']] = (string) ($error['Message'] ?? $error['Code'] ?? 'error');
                }
            } catch (Throwable $exception) {
                // Some S3-compatible services do not implement bulk delete, so fall back to one call per key.
                foreach ($chunk as $key) {
                    try {
                        $this->client()->deleteObject(['Bucket' => $this->target->bucket, 'Key' => $key]);
                    } catch (Throwable $single) {
                        $failed[$key] = self::describe($single);
                    }
                }
            }
        }

        return $failed;
    }

    /**
     * Try each permission the plugin needs, using a throwaway object.
     *
     * @return array<string, ?string> step => null when it worked, otherwise the error
     */
    public function test(): array
    {
        $key = '.fastdl-connection-test-' . Str::lower(Str::random(12));
        $steps = ['write' => null, 'read' => null, 'list' => null, 'delete' => null];

        $attempt = function (string $step, callable $call) use (&$steps): void {
            try {
                $call();
            } catch (Throwable $exception) {
                $steps[$step] = self::describe($exception);
            }
        };

        $bucket = $this->target->bucket;
        $attempt('write', fn () => $this->client()->putObject(['Bucket' => $bucket, 'Key' => $key, 'Body' => 'fastdl', 'ContentType' => 'text/plain']));
        if ($steps['write'] !== null) {
            return $steps;
        }

        $attempt('read', fn () => $this->client()->headObject(['Bucket' => $bucket, 'Key' => $key]));
        $attempt('list', fn () => $this->client()->listObjectsV2(['Bucket' => $bucket, 'Prefix' => $key, 'MaxKeys' => 1]));
        $attempt('delete', fn () => $this->client()->deleteObject(['Bucket' => $bucket, 'Key' => $key]));

        return $steps;
    }

    public static function describe(Throwable $exception): string
    {
        if ($exception instanceof AwsException) {
            $code = $exception->getAwsErrorCode() ?: ('HTTP ' . $exception->getStatusCode());
            $message = $exception->getAwsErrorMessage();

            return $message ? "$code: $message" : (string) $code;
        }

        return Str::limit($exception->getMessage(), 300);
    }
}
