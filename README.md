# FastDL Sync for Pelican

A [Pelican](https://pelican.dev) panel plugin that syncs the folders you pick on a
Source engine game server to S3-compatible storage, ready to be used as
`sv_downloadurl` (FastDL). Garry's Mod is the first supported game.

- You tick the folders and files that hold your custom content. Anything left
  unticked is never uploaded, so stock game content stays out of the bucket.
- Files land under the game's short name, for example `gmod/materials/...` and
  `gmod/models/...`. Content inside `addons/<name>/` is flattened the same way
  the game mounts it.
- Files are bzip2 compressed. Only new and changed files are uploaded on later runs.
- Uploads go straight from the node to the bucket through a small agent, so
  large content never passes through the panel.
- Works with any S3-compatible service (AWS S3, Cloudflare R2, Backblaze B2,
  MinIO and others). Server owners can add their own storage, and admins can
  offer shared storage.

Supported games: Garry's Mod, Counter-Strike: Source, Team Fortress 2,
Counter-Strike: Global Offensive, Left 4 Dead 2, Half-Life 2: Deathmatch and
Day of Defeat: Source. More can be added in `fastdl/config/fastdl.php`.

## Repository layout

| Folder    | What it is                                               |
|-----------|----------------------------------------------------------|
| `fastdl/` | The panel plugin. This is the folder you install.        |
| `agent/`  | The node agent (Go), shipped as a Docker image.          |

## Requirements

- Pelican panel v1.0.0-rc.5 or newer, with a working queue worker and scheduler
- PHP `bz2` extension on the panel (included in the official Docker image). It is
  only needed for nodes without an agent.
- Docker on each node that should upload directly

## Install the plugin

Easiest: in the admin area open **Plugins**, choose **Import**, and give it the
URL of the latest release archive:

```
https://github.com/GabeHirakawa/fastdl-pelican/releases/latest/download/fastdl.zip
```

Then install **FastDL Sync** from the list.

By hand: copy the `fastdl` folder into the panel's `plugins` directory, so that
`plugins/fastdl/plugin.json` exists, then install it on the Plugins page or run
`php artisan p:plugin:install fastdl`. With the official Docker compose file:

```sh
docker compose cp fastdl panel:/var/www/html/plugins/fastdl
docker compose exec -u root panel chown -R www-data:www-data /var/www/html/plugins/fastdl
docker compose exec panel php artisan p:plugin:install fastdl
```

## Update the plugin

The panel checks the latest GitHub release. When there is a newer version, the
Plugins page shows an **Update** button, and `php artisan p:plugin:update fastdl`
does the same from a shell. Nothing updates on its own. After a plugin update,
pull the new agent image on each node and restart the agent.

## Install the node agent

Without an agent a node still works, but files are relayed through the panel
and each run stops after 2 GB. For real content, install the agent:

1. In the admin area open **FastDL → Node agents** and add an agent for the node.
2. Run the `docker run` command it shows on that node. The token is shown once.
   You can rotate it later.

The agent mounts the server volumes read-only, makes outbound connections only
(to the panel and to the bucket) and never receives your storage keys. The panel
hands it short-lived upload links instead.

The command uses `ghcr.io/gabehirakawa/fastdl-agent:latest`. To use your own
build instead, run `docker build -t fastdl-agent agent` and set `FASTDL_AGENT_IMAGE`.

Agent settings (environment variables):

| Variable                  | Default    | Meaning                                              |
|---------------------------|------------|------------------------------------------------------|
| `PANEL_URL`               | required   | Address of the panel                                 |
| `AGENT_TOKEN`             | required   | Token from the Node agents page                      |
| `VOLUMES_DIR`             | `/volumes` | Where the server volumes are mounted                 |
| `TMP_DIR`                 | system tmp | Scratch space for compressed files                   |
| `ALLOW_PRIVATE_ENDPOINTS` | `false`    | Allow uploads to private addresses (self-hosted MinIO) |
| `ALLOW_INSECURE_PANEL`    | `false`    | Allow a panel address that is not https              |

## Use it

1. Add storage. Admins add shared storage under **FastDL → Storage**. Server
   owners can add their own on the server's **FastDL** page. You need the bucket,
   endpoint, region, an access key pair and the public base URL players download from.
   Setting up that public URL (bucket website, CDN, custom domain) is up to you.
2. On the server's **FastDL** page pick the game and the storage, then tick the
   folders and files to sync. Every folder can be expanded.
3. Use **Preview changes** to see what a sync would do, then **Sync now**.
4. Put the `sv_downloadurl` line shown at the top of the page in your `server.cfg`.

### Optional extras

All three are off until you turn them on in the server's FastDL settings:

- **Sync automatically** runs a sync every 1, 3, 6, 12 or 24 hours. The panel's
  scheduler checks every five minutes.
- **Set sv_downloadurl for me** keeps one managed `sv_downloadurl` line in
  `cfg/server.cfg` and comments out other `sv_downloadurl` lines in that file.
  Turning it off removes the managed line again.
- **Write the Lua download list** (Garry's Mod) rewrites
  `lua/autorun/server/fastdl_resources.lua` after every sync with one
  `resource.AddSingleFile` line per uploaded file. Maps are left out, because
  the game sends the current map by itself. Leave it off if your addons or a
  workshop collection already tell clients what to download.

If a sync would remove a large share of what is in the bucket (25% by default)
while those paths are still ticked, it pauses and asks first.

Subusers need the FastDL permissions (view, change folders and settings, run
syncs, choose storage) to use the page.

### Folder layout in the bucket

Each storage has a layout:

- One shared folder per game, for example `gmod/`. Several servers can share
  files, and a file is only removed when no server uses it any more.
- One folder per server, for example `gmod/1a2b3c4d/`.

### What is never uploaded

For Garry's Mod, for example: `lua`, `cfg`, `data`, `gamemodes`, `bin`, `cache`, `downloads`
and similar folders, and file types the game refuses to download or that should
stay private (`.lua`, `.cfg`, `.db`, `.dll`, `.so`, `.exe` and others). See
`fastdl/config/fastdl.php`.

## Settings

These can be changed in the plugin settings or in the panel's `.env`:

| Variable                           | Default | Meaning                                         |
|------------------------------------|---------|-------------------------------------------------|
| `FASTDL_MAX_FILE_SIZE_MB`          | 512     | Larger files are skipped                        |
| `FASTDL_DELETION_THRESHOLD_PERCENT`| 25      | Pause when more than this share would be removed |
| `FASTDL_RELAY_CAP_MB`              | 2048    | Limit per run for nodes without an agent        |
| `FASTDL_ALLOW_OWNER_STORAGE`       | true    | Let server owners add their own storage         |
| `FASTDL_ALLOW_PRIVATE_ENDPOINTS`   | false   | Allow storage on private addresses              |
| `FASTDL_AGENT_IMAGE`               | ghcr image | Image used in the install command            |

## Development

```sh
# Plugin unit tests (no panel needed)
phpunit -c fastdl/phpunit.xml

# Agent
cd agent && go test ./...
```

The protocol between the panel and the agent is described in `agent/PROTOCOL.md`.

### Releasing

1. Raise `version` in `fastdl/plugin.json` (and `Version` in `agent/main.go`) and merge to `master`.
2. Push a tag with the same number, for example `git tag v0.2.0 && git push origin v0.2.0`.

The release workflow attaches `fastdl.zip` and `update.json` to a GitHub release,
which is what panels read for updates. The CI workflow publishes the agent image
with the same version tag and moves `latest` on `master`.
