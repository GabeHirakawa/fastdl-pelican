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
            $endpoint = self::apiEndpoint($this->target->endpoint, (string) $this->target->bucket);

            if (($reason = self::guard()->check($endpoint)) !== null) {
                throw FastdlException::make('endpoint_' . $reason);
            }

            $config['endpoint'] = $endpoint;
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

    /**
     * Providers often show the address with the bucket in front, for example
     * https://my-space.nyc3.digitaloceanspaces.com. The S3 client adds the bucket
     * itself, so that spelling is reduced to the plain API address.
     */
    public static function apiEndpoint(string $endpoint, string $bucket): string
    {
        $endpoint = rtrim(trim($endpoint), '/');
        $host = (string) parse_url($endpoint, PHP_URL_HOST);

        if ($bucket !== '' && str_starts_with(strtolower($host), strtolower($bucket) . '.') && substr_count($host, '.') >= 3) {
            $position = strpos($endpoint, $host);

            return substr($endpoint, 0, $position) . substr($host, strlen($bucket) + 1) . substr($endpoint, $position + strlen($host));
        }

        return $endpoint;
    }

    public static function describe(Throwable $exception): string
    {
        if (!$exception instanceof AwsException) {
            return Str::limit($exception->getMessage(), 300);
        }

        $code = $exception->getAwsErrorCode();
        $message = $exception->getAwsErrorMessage();
        if ($code && $message) {
            return "$code: $message";
        }

        // No S3 error in the answer. Either nothing answered at all (wrong host, DNS, TLS),
        // or something that is not an S3 API did, such as a CDN or website address.
        $status = $exception->getStatusCode();
        $previous = $exception->getPrevious();

        if (!$status) {
            $detail = $previous?->getMessage() ?: $exception->getMessage();

            return trans('fastdl::strings.storage.error_no_answer', ['error' => Str::limit(self::withoutSecrets($detail), 220)]);
        }

        $body = trim(strip_tags((string) $exception->getResponse()?->getBody()));
        $hint = match (true) {
            in_array($status, [401, 403], true) => trans('fastdl::strings.storage.hint_denied'),
            in_array($status, [301, 307, 308], true) => trans('fastdl::strings.storage.hint_redirect'),
            in_array($status, [400, 404, 405], true) => trans('fastdl::strings.storage.hint_not_s3'),
            default => '',
        };

        return trim(($code ?: "HTTP $status") . '. ' . $hint . ($body !== '' ? ' ' . Str::limit(self::withoutSecrets(preg_replace('/\s+/', ' ', $body)), 160) : ''));
    }

    /** Signed links and keys must not end up in an error message. */
    private static function withoutSecrets(string $text): string
    {
        return (string) preg_replace('/([?&](?:X-Amz-[A-Za-z-]+|AWSAccessKeyId|Signature)=)[^&\s"\']+/i', '$1…', $text);
    }
}
