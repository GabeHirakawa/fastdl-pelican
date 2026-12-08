<?php

namespace GabeHirakawa\Fastdl\Models;

use App\Models\Node;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $node_id
 * @property Node $node
 * @property string $token_id
 * @property string $token_hash
 * @property ?string $version
 * @property ?Carbon $last_seen_at
 */
class Agent extends Model
{
    public const TOKEN_PREFIX = 'fdl_';

    /** An agent that has not polled for this long is treated as offline. */
    public const ONLINE_SECONDS = 90;

    protected $table = 'fastdl_agents';

    protected $fillable = ['node_id', 'token_id', 'token_hash', 'version', 'last_seen_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds(self::ONLINE_SECONDS));
    }

    /**
     * Replace this agent's token. The plain token is returned once and never stored.
     */
    public function rotateToken(): string
    {
        $tokenId = Str::lower(Str::random(16));
        $secret = Str::random(48);

        $this->token_id = $tokenId;
        $this->token_hash = hash('sha256', $secret);

        return self::TOKEN_PREFIX . $tokenId . '.' . $secret;
    }

    public static function findByToken(?string $token): ?self
    {
        if ($token === null || !str_starts_with($token, self::TOKEN_PREFIX)) {
            return null;
        }

        $parts = explode('.', substr($token, strlen(self::TOKEN_PREFIX)), 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        $agent = self::query()->where('token_id', $parts[0])->first();
        if ($agent === null || !hash_equals($agent->token_hash, hash('sha256', $parts[1]))) {
            return null;
        }

        return $agent;
    }
}
