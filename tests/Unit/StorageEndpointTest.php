<?php

namespace GabeHirakawa\Fastdl\Tests\Unit;

use GabeHirakawa\Fastdl\Services\StorageClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StorageEndpointTest extends TestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function endpoints(): array
    {
        return [
            'spaces with the bucket in front' => ['https://my-space.nyc3.digitaloceanspaces.com', 'my-space', 'https://nyc3.digitaloceanspaces.com'],
            'spaces api address' => ['https://nyc3.digitaloceanspaces.com/', 'my-space', 'https://nyc3.digitaloceanspaces.com'],
            'aws with the bucket in front' => ['https://bucket.s3.us-east-1.amazonaws.com', 'bucket', 'https://s3.us-east-1.amazonaws.com'],
            'bucket named like the host' => ['https://s3.example.com', 's3', 'https://s3.example.com'],
            'self hosted with a port' => ['http://minio.local:9000', 'minio', 'http://minio.local:9000'],
            'r2 account address' => ['https://abc123.r2.cloudflarestorage.com', 'content', 'https://abc123.r2.cloudflarestorage.com'],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_bucket_in_front_of_the_endpoint_is_dropped(string $endpoint, string $bucket, string $expected): void
    {
        $this->assertSame($expected, StorageClient::apiEndpoint($endpoint, $bucket));
    }
}
