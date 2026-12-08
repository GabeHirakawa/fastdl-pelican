# fastdl-pelican

FastDL Sync is a plugin for the [Pelican](https://pelican.dev) game panel. Server owners tick the
custom content folders on a Source engine server, and the plugin keeps bzip2-compressed copies of
those files mirrored in S3-compatible storage for use with `sv_downloadurl`.

The repository holds two parts:

- `fastdl/` is the panel plugin.
- `agent/` is a small node agent that uploads files straight from the node to the bucket.

Development is in progress. See the open pull requests for the current state.
