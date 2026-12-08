<?php

namespace GabeHirakawa\Fastdl\Tests\Unit;

use GabeHirakawa\Fastdl\Sync\DeletionGuard;
use GabeHirakawa\Fastdl\Sync\EndpointGuard;
use GabeHirakawa\Fastdl\Sync\KeyLayout;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GuardsTest extends TestCase
{
    public function test_deletion_guard_trips_above_the_threshold(): void
    {
        $guard = new DeletionGuard(25);

        $this->assertFalse($guard->needsConfirmation(0, 1000));
        $this->assertFalse($guard->needsConfirmation(250, 1000), 'exactly 25% is allowed');
        $this->assertTrue($guard->needsConfirmation(251, 1000));
        $this->assertTrue($guard->needsConfirmation(1000, 1000));
        $this->assertFalse($guard->needsConfirmation(10, 10), 'tiny manifests are not guarded');
        $this->assertFalse((new DeletionGuard(0))->needsConfirmation(1000, 1000), '0 disables the guard');
    }

    /** @return array<string, array{string, bool, ?string}> */
    public static function endpoints(): array
    {
        return [
            'public https' => ['https://s3.example.com', false, null],
            'public https with path' => ['https://s3.example.com/base', false, null],
            'plain http' => ['http://s3.example.com', false, 'scheme'],
            'other scheme' => ['ftp://s3.example.com', false, 'scheme'],
            'loopback name' => ['https://localhost', false, 'private'],
            'loopback ip' => ['https://127.0.0.1:9000', false, 'private'],
            'private ip' => ['https://10.0.0.5', false, 'private'],
            'link local metadata' => ['https://169.254.169.254', false, 'private'],
            'cgnat' => ['https://100.64.1.1', false, 'private'],
            'ipv6 loopback' => ['https://[::1]', false, 'private'],
            'ipv6 unique local' => ['https://[fd00::1]', false, 'private'],
            'mapped ipv4' => ['https://[::ffff:10.0.0.1]', false, 'private'],
            'mapped ipv4 in hex' => ['https://[::ffff:a9fe:a9fe]', false, 'private'],
            'mapped ipv4 written out' => ['https://[0:0:0:0:0:ffff:7f00:1]', false, 'private'],
            'nat64 private' => ['https://[64:ff9b::a00:1]', false, 'private'],
            'link local upper case' => ['https://[FE80::1]', false, 'private'],
            'mapped public ipv4' => ['https://[::ffff:8.8.8.8]', false, null],
            'name resolving to private' => ['https://internal.example.com', false, 'private'],
            'name with one private record' => ['https://mixed.example.com', false, 'private'],
            'unresolvable' => ['https://nope.example.com', false, 'unresolvable'],
            'credentials in url' => ['https://user:pass@s3.example.com', false, 'invalid'],
            'query string' => ['https://s3.example.com/?x=1', false, 'invalid'],
            'garbage' => ['not a url', false, 'invalid'],
            'private allowed by admin' => ['http://10.0.0.5:9000', true, null],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_endpoint_guard(string $url, bool $allowPrivate, ?string $expected): void
    {
        $resolver = fn (string $host): array => match ($host) {
            's3.example.com' => ['93.184.216.34'],
            'localhost' => ['127.0.0.1'],
            'internal.example.com' => ['192.168.1.20'],
            'mixed.example.com' => ['93.184.216.34', '10.1.1.1'],
            default => [],
        };

        $this->assertSame($expected, (new EndpointGuard($allowPrivate, $resolver))->check($url));
    }

    public function test_key_layout(): void
    {
        $this->assertSame('gmod/', KeyLayout::prefix(KeyLayout::SHARED, 'gmod', '1a2b3c4d'));
        $this->assertSame('gmod/1a2b3c4d/', KeyLayout::prefix(KeyLayout::PER_SERVER, 'gmod', '1a2b3c4d'));
        $this->assertSame('https://fastdl.example.com/gmod/', KeyLayout::downloadUrl('https://fastdl.example.com/', 'gmod/'));
        $this->assertFalse(KeyLayout::isUrlTooLong('https://fastdl.example.com/gmod/'));
        $this->assertTrue(KeyLayout::isUrlTooLong('https://' . str_repeat('a', 120) . '.com/gmod/'));
    }
}
