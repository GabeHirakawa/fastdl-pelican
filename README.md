# FastDL Sync for Pelican

[![CI](https://github.com/GabeHirakawa/fastdl-pelican/actions/workflows/ci.yml/badge.svg)](https://github.com/GabeHirakawa/fastdl-pelican/actions/workflows/ci.yml)
[![Latest release](https://img.shields.io/github/v/release/GabeHirakawa/fastdl-pelican)](https://github.com/GabeHirakawa/fastdl-pelican/releases/latest)

A [Pelican](https://pelican.dev) panel plugin that publishes Source engine server
content to S3-compatible object storage for use as a FastDL (`sv_downloadurl`)
mirror.

## Features

- **Selective sync.** Only the folders and files selected in the panel are
  uploaded. Stock game content stays out of the bucket.
- **Source-compatible layout.** Objects are stored under the game's short name
  (`gmod/materials/...`, `gmod/models/...`). Content under `addons/<name>/` is
  flattened the way the game mounts it.
- **Incremental.** Files are bzip2 compressed, and later runs upload only new
  and changed files.
- **Direct uploads.** A small agent on each node uploads straight to the bucket
  using short-lived presigned URLs. Content does not pass through the panel and
  storage credentials never leave it.
- **Any S3-compatible provider.** AWS S3, Cloudflare R2, DigitalOcean Spaces,
  Backblaze B2, MinIO and others. Admins can provide shared storage, and server
  owners can add their own.
- **Optional automation.** Scheduled syncs, a managed `sv_downloadurl` line and
  a generated `resource.AddSingleFile` list for Garry's Mod.

### Supported games

Garry's Mod, Counter-Strike: Source, Team Fortress 2, Counter-Strike: Global
Offensive, Left 4 Dead 2, Half-Life 2: Deathmatch, Day of Defeat: Source.

Profiles are defined in [`config/fastdl.php`](config/fastdl.php).

## Requirements

- Pelican panel v1.0.0-rc.5 or newer, with the queue worker and scheduler running
- Docker on each node that runs the agent
- PHP `bz2` extension on the panel, for nodes without an agent (included in the
  official Docker image)

## Installation

### Plugin

In the admin area, open **Plugins → Import** and enter the release URL:

```
https://github.com/GabeHirakawa/fastdl-pelican/releases/latest/download/fastdl.zip
```

Then install **FastDL Sync** from the plugin list.

<details>
<summary>Manual installation</summary>

Download and unpack `fastdl.zip` from the latest release, or clone this
repository into a folder named `fastdl`. Copy that folder into the panel's
`plugins` directory so that `plugins/fastdl/plugin.json` exists, then run:

```sh
php artisan p:plugin:install fastdl
```

With the official Docker Compose setup:

```sh
docker compose cp fastdl panel:/var/www/html/plugins/fastdl
docker compose exec -u root panel chown -R www-data:www-data /var/www/html/plugins/fastdl
docker compose exec panel php artisan p:plugin:install fastdl
```

</details>

### Node agent

1. In the admin area, open **FastDL → Node agents** and create an agent for the node.
2. Run the displayed `docker run` command on that node.

The token is shown once and can be rotated from the same page.

The agent mounts server volumes read-only and makes outbound connections only,
to the panel and to the storage endpoint.

Nodes without an agent fall back to relaying files through the panel, limited
to 2 GB per run. This is intended for testing and small servers.

| Variable                  | Default    | Description                                    |
|---------------------------|------------|------------------------------------------------|
| `PANEL_URL`               | required   | Panel base URL                                 |
| `AGENT_TOKEN`             | required   | Token from the Node agents page                |
| `VOLUMES_DIR`             | `/volumes` | Mount point of the server volumes              |
| `TMP_DIR`                 | system tmp | Scratch space for compressed files             |
| `ALLOW_PRIVATE_ENDPOINTS` | `false`    | Allow storage endpoints on private addresses   |
| `ALLOW_INSECURE_PANEL`    | `false`    | Allow a panel URL that is not HTTPS            |

The default image is `ghcr.io/gabehirakawa/fastdl-agent:latest`. To use a custom
build, run `docker build -t fastdl-agent agent` and set `FASTDL_AGENT_IMAGE` on
the panel.

### Updating

Updates are delivered through the [Pelican Hub](https://hub.pelican.dev). When
a newer version is available, the Plugins page shows an **Update** button;
`php artisan p:plugin:update fastdl` does the same. After updating the plugin,
pull the new agent image on each node and restart the agent.

## Usage

1. **Add storage.** Admins add shared storage under **FastDL → Storage**. Server
   owners can add their own from the server's **FastDL** page.
2. **Select content.** On the server's **FastDL** page, choose the game profile
   and storage, then select the folders and files to sync.
3. **Sync.** **Preview changes** lists what a run would upload and remove.
   **Sync now** starts it.
4. **Point the server at the bucket.** Add the `sv_downloadurl` line shown on
   the page to `server.cfg`, or enable the managed option below.

### Storage settings

| Field           | Description                                                          |
|-----------------|----------------------------------------------------------------------|
| Bucket          | Bucket name                                                          |
| Endpoint        | Provider API endpoint without the bucket, e.g. `https://nyc3.digitaloceanspaces.com`. Leave empty for AWS. |
| Region          | Provider region, e.g. `us-east-1`, `nyc3`, `auto`                    |
| Access key pair | Needs list, read, write and delete on the bucket                     |
| Public base URL | URL game clients download from                                       |
| Folder layout   | Shared (`gmod/`) or per server (`gmod/1a2b3c4d/`)                    |
| Cache-Control   | Optional header set on uploaded objects                              |
| Path style      | Enable for providers that require path-style addressing, such as MinIO |

The plugin does not configure public access. The bucket, CDN or custom domain
behind the public base URL must already serve objects to anonymous clients.

With the shared layout, servers on the same storage reuse identical files, and
an object is removed only when no server references it. The per-server layout
keeps each server's files separate.

### Optional features

Disabled by default. Enable them per server in the FastDL settings.

| Feature | Behaviour |
|---------|-----------|
| Scheduled sync | Runs a sync every 1, 3, 6, 12 or 24 hours. |
| Managed `sv_downloadurl` | Maintains one `sv_downloadurl` line in `cfg/server.cfg` and comments out any others. Disabling it removes the line. |
| Lua download list (Garry's Mod) | Rewrites `lua/autorun/server/fastdl_resources.lua` after each sync with one `resource.AddSingleFile` call per uploaded file. Maps are omitted because the game sends the current map itself. |

### Safeguards

- A sync that would remove more than 25% of a server's objects, while those
  paths are still selected, pauses for confirmation.
- Folders and file types that clients cannot download or that should stay
  private are never uploaded. For Garry's Mod this includes `lua`, `cfg`,
  `data`, `gamemodes` and `bin`, and extensions such as `.lua`, `.cfg`, `.db`,
  `.dll`, `.so` and `.exe`. The full lists are in the game profiles.
- Storage endpoints on private or loopback addresses are rejected unless
  explicitly allowed.

### Permissions

Server owners and root admins have full access. Subusers need the following
permissions:

| Permission       | Allows                                               |
|------------------|------------------------------------------------------|
| `fastdl.read`    | View the FastDL page                                 |
| `fastdl.update`  | Change the selection and sync settings               |
| `fastdl.sync`    | Preview, start and cancel syncs                      |
| `fastdl.storage` | Choose the server's storage and manage their own     |

Shared storage and node agents are covered by separate admin role permissions.

## Configuration

Set in the panel's `.env`:

| Variable                            | Default | Description                                            |
|-------------------------------------|---------|--------------------------------------------------------|
| `FASTDL_MAX_FILE_SIZE_MB`           | `512`   | Source files larger than this are skipped              |
| `FASTDL_DELETION_THRESHOLD_PERCENT` | `25`    | Share of objects a sync may remove without confirmation |
| `FASTDL_RELAY_CAP_MB`               | `2048`  | Per-run limit for nodes without an agent; `0` disables the fallback |
| `FASTDL_ALLOW_OWNER_STORAGE`        | `true`  | Let server owners add their own storage                |
| `FASTDL_ALLOW_PRIVATE_ENDPOINTS`    | `false` | Allow HTTP and private-address storage endpoints       |
| `FASTDL_AGENT_IMAGE`                | `ghcr.io/gabehirakawa/fastdl-agent:latest` | Image used in the agent install command |
| `FASTDL_AGENT_CONCURRENCY`          | `2`     | Parallel uploads per sync                              |
| `FASTDL_HISTORY_DAYS`               | `30`    | Retention of sync history                              |

## Development

| Path      | Contents                                   |
|-----------|--------------------------------------------|
| `/`       | Panel plugin (PHP, Filament). `plugin.json` is at the repository root. |
| `agent/`  | Node agent (Go), published as a Docker image. Not part of the plugin archive. |

```sh
# Plugin unit tests (no panel required)
phpunit

# Agent
cd agent && go test ./...
```

The panel–agent protocol is documented in [`agent/PROTOCOL.md`](agent/PROTOCOL.md).

### Releasing

1. Bump `version` in `plugin.json` and `Version` in `agent/main.go`, then merge to `master`.
2. Tag the commit: `git tag v0.2.2 && git push origin v0.2.2`.

The release workflow attaches `fastdl.zip` and `update.json` to the GitHub
release, and CI publishes the agent image under the same version tag. The Hub
picks up the new version from the repository; `update.json` on the release is
kept for installs older than 0.2.1, which still read it.
