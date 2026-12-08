<?php

return [
    /*
     * Largest source file that is uploaded, in megabytes. Bigger files are skipped and reported.
     * Very large bz2 files stall or fail on some Source clients. 0 disables the limit.
     */
    'max_file_size_mb' => (int) env('FASTDL_MAX_FILE_SIZE_MB', 512),

    /*
     * A sync pauses for confirmation when it would remove more than this share of a server's
     * objects. 0 disables the check.
     */
    'deletion_threshold_percent' => (int) env('FASTDL_DELETION_THRESHOLD_PERCENT', 25),

    /*
     * Nodes without an agent fall back to relaying files through the panel. A relayed sync
     * stops after this many megabytes of source files. 0 disables the fallback.
     */
    'relay_cap_mb' => (int) env('FASTDL_RELAY_CAP_MB', 2048),

    /* Let server owners add storage with their own credentials. */
    'allow_owner_storage' => (bool) env('FASTDL_ALLOW_OWNER_STORAGE', true),

    /* Allow http:// endpoints and endpoints on private addresses, for a self-hosted MinIO or Garage. */
    'allow_private_endpoints' => (bool) env('FASTDL_ALLOW_PRIVATE_ENDPOINTS', false),

    /* The agent image shown in the install command under Admin > FastDL > Node agents. */
    'agent_image' => env('FASTDL_AGENT_IMAGE', 'ghcr.io/gabehirakawa/fastdl-agent:latest'),

    /* Files an agent uploads at the same time, per sync. */
    'agent_concurrency' => (int) env('FASTDL_AGENT_CONCURRENCY', 2),

    /* Compressed files larger than this many megabytes are uploaded in 32 MB parts. */
    'multipart_threshold_mb' => (int) env('FASTDL_MULTIPART_THRESHOLD_MB', 64),

    /* Minutes a signed upload link stays valid. */
    'upload_link_minutes' => (int) env('FASTDL_UPLOAD_LINK_MINUTES', 60),

    /* A sync is marked as failed when its agent has been silent for this many minutes. */
    'stale_run_minutes' => (int) env('FASTDL_STALE_RUN_MINUTES', 20),

    /* Sync history older than this many days is removed. */
    'history_days' => (int) env('FASTDL_HISTORY_DAYS', 30),

    /*
     * Intervals a server may pick for automatic syncs, in minutes.
     */
    'schedule_intervals' => [60, 180, 360, 720, 1440],

    /*
     * Game profiles. The key is the short name used as the bucket prefix, so Garry's Mod content
     * ends up under gmod/materials, gmod/models and so on.
     */
    'profiles' => [
        'gmod' => [
            'name' => "Garry's Mod",
            'game_dir' => 'garrysmod',
            'egg_match' => ['garry', 'gmod'],
            'folders' => ['materials', 'models', 'sound', 'maps', 'resource', 'particles'],
            'addon_dir' => 'addons',
            'never' => ['lua', 'cfg', 'data', 'gamemodes', 'cache', 'downloads', 'download', 'bin', 'sv.db', 'settings'],
            'block_ext' => ['lua', 'dll', 'so', 'exe', 'bat', 'sh', 'cfg', 'db', 'txt', 'log', 'sqlite', 'json', 'vdf', 'bz2', 'gma'],
            // Optional extras, both off until a server owner turns them on.
            'resource_list' => 'lua/autorun/server/fastdl_resources.lua',
            'resource_list_skip' => ['maps'],
            'config_file' => 'cfg/server.cfg',
        ],
        'css' => [
            'name' => 'Counter-Strike: Source',
            'game_dir' => 'cstrike',
            'egg_match' => ['counter-strike: source', 'counter strike: source', 'counter-strike source', 'css'],
            'folders' => ['materials', 'models', 'sound', 'maps', 'resource', 'particles'],
            'addon_dir' => 'custom',
            'never' => ['cfg', 'addons', 'bin', 'logs', 'scripts', 'download', 'downloads', 'downloadlists'],
            'block_ext' => ['dll', 'so', 'exe', 'bat', 'sh', 'cfg', 'db', 'txt', 'log', 'sqlite', 'json', 'vdf', 'bz2', 'smx', 'sp', 'vpk'],
            'config_file' => 'cfg/server.cfg',
        ],
        'tf2' => [
            'name' => 'Team Fortress 2',
            'game_dir' => 'tf',
            'egg_match' => ['team fortress', 'tf2'],
            'folders' => ['materials', 'models', 'sound', 'maps', 'resource', 'particles'],
            'addon_dir' => 'custom',
            'never' => ['cfg', 'addons', 'bin', 'logs', 'scripts', 'download', 'downloads', 'downloadlists', 'replay'],
            'block_ext' => ['dll', 'so', 'exe', 'bat', 'sh', 'cfg', 'db', 'txt', 'log', 'sqlite', 'json', 'vdf', 'bz2', 'smx', 'sp', 'vpk'],
            'config_file' => 'cfg/server.cfg',
        ],
        'csgo' => [
            'name' => 'Counter-Strike: Global Offensive',
            'game_dir' => 'csgo',
            'egg_match' => ['global offensive', 'csgo', 'cs:go'],
            'folders' => ['materials', 'models', 'sound', 'maps', 'resource', 'particles'],
            'never' => ['cfg', 'addons', 'bin', 'logs', 'scripts', 'download', 'downloads'],
            'block_ext' => ['dll', 'so', 'exe', 'bat', 'sh', 'cfg', 'db', 'txt', 'log', 'sqlite', 'json', 'vdf', 'bz2', 'smx', 'sp', 'vpk'],
            'config_file' => 'cfg/server.cfg',
        ],
        'l4d2' => [
            'name' => 'Left 4 Dead 2',
            'game_dir' => 'left4dead2',
            'egg_match' => ['left 4 dead 2', 'l4d2'],
            'folders' => ['materials', 'models', 'sound', 'maps', 'resource', 'particles'],
            'never' => ['cfg', 'addons', 'bin', 'logs', 'scripts', 'download', 'downloads'],
            'block_ext' => ['dll', 'so', 'exe', 'bat', 'sh', 'cfg', 'db', 'txt', 'log', 'sqlite', 'json', 'vdf', 'bz2', 'smx', 'sp', 'vpk'],
            'config_file' => 'cfg/server.cfg',
        ],
        'hl2dm' => [
            'name' => 'Half-Life 2: Deathmatch',
            'game_dir' => 'hl2mp',
            'egg_match' => ['half-life 2: deathmatch', 'half-life 2 deathmatch', 'hl2dm', 'hl2mp'],
            'folders' => ['materials', 'models', 'sound', 'maps', 'resource', 'particles'],
            'addon_dir' => 'custom',
            'never' => ['cfg', 'addons', 'bin', 'logs', 'scripts', 'download', 'downloads', 'downloadlists'],
            'block_ext' => ['dll', 'so', 'exe', 'bat', 'sh', 'cfg', 'db', 'txt', 'log', 'sqlite', 'json', 'vdf', 'bz2', 'smx', 'sp', 'vpk'],
            'config_file' => 'cfg/server.cfg',
        ],
        'dods' => [
            'name' => 'Day of Defeat: Source',
            'game_dir' => 'dod',
            'egg_match' => ['day of defeat', 'dods'],
            'folders' => ['materials', 'models', 'sound', 'maps', 'resource', 'particles'],
            'addon_dir' => 'custom',
            'never' => ['cfg', 'addons', 'bin', 'logs', 'scripts', 'download', 'downloads', 'downloadlists'],
            'block_ext' => ['dll', 'so', 'exe', 'bat', 'sh', 'cfg', 'db', 'txt', 'log', 'sqlite', 'json', 'vdf', 'bz2', 'smx', 'sp', 'vpk'],
            'config_file' => 'cfg/server.cfg',
        ],
    ],
];
