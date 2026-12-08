<?php

namespace GabeHirakawa\Fastdl\Services;

use App\Models\Server;
use GabeHirakawa\Fastdl\Sync\GameProfile;

class ProfileRepository
{
    /** @return array<string, GameProfile> */
    public function all(): array
    {
        $profiles = [];
        foreach ((array) config('fastdl.profiles', []) as $id => $data) {
            $profiles[(string) $id] = GameProfile::fromArray((string) $id, (array) $data);
        }

        return $profiles;
    }

    public function find(?string $id): ?GameProfile
    {
        return $id === null ? null : ($this->all()[$id] ?? null);
    }

    /**
     * Guess the game from the server's egg name and tags.
     */
    public function detect(Server $server): ?GameProfile
    {
        $egg = $server->egg;
        if ($egg === null) {
            return null;
        }

        $haystack = array_map('strtolower', array_filter([$egg->name, ...($egg->tags ?? [])], 'is_string'));

        foreach ($this->all() as $profile) {
            if ($profile->matchesEgg($haystack)) {
                return $profile;
            }
        }

        return null;
    }

    /** @return array<string, string> id => name, for select fields */
    public function options(): array
    {
        return array_map(fn (GameProfile $profile) => $profile->name, $this->all());
    }
}
