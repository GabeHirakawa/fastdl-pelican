# Agent protocol

The agent only makes outbound HTTPS requests. Every request goes to
`<PANEL_URL>/api/fastdl/agent`, is a `POST` with a JSON body, and carries
`Authorization: Bearer <agent token>`. A token belongs to one node, and the panel only hands
out work for servers on that node.

| Route | Body | Answer |
| --- | --- | --- |
| `/poll` | `{version}` | `{job, poll_seconds}`. `job` is `null` when there is no work. |
| `/runs/{id}/files` | `{files: [[path, size, mtime], ...], done}`, or `{files: [], done: false, error}` when the files cannot be read | `{status}` |
| `/runs/{id}/next` | `{limit}` | `{status, uploads}` |
| `/runs/{id}/multipart` | `{id, size}` | `{part_size, urls}` |
| `/runs/{id}/results` | `{results: [{id, ok, stored_size, error, parts}]}` | `{status}` |

## A run

1. `poll` returns a job: `run_id`, `phase` (`scan` or `upload`), `server_uuid`, `game_dir`,
   `roots` (the ticked folders and files), `never` (folders that are never read),
   `addon_dir`, `concurrency` and `multipart_threshold`.
2. In the `scan` phase the agent walks `roots` below `<volumes>/<server_uuid>/<game_dir>` and
   sends every regular file to `files` in batches of at most 5000. Paths are relative to the
   game directory. The last batch has `done: true`. The panel then compares the listing with
   its manifest and answers with the run status.
3. While the status is `uploading`, the agent asks `next` for uploads. Each one has the file
   `path`, the object `key`, whether to `compress` with bzip2, a signed `url` and the `headers`
   to send with the `PUT`.
4. A file whose stored size is above `multipart_threshold` is uploaded in parts. The agent asks
   `multipart` for part links, uploads the parts in order and reports each part's `ETag`.
5. Outcomes go to `results`. The agent also calls `results` with an empty list every few
   seconds during long uploads, which tells the panel it is still working.
6. When `next` returns no uploads, the panel removes objects that are no longer wanted and
   closes the run. Any status other than `uploading` means the agent's part is over.

A run that pauses for confirmation, or whose agent restarts, is offered again by `poll` with
`phase: upload`, and continues with step 3.

## What the agent refuses

- A `server_uuid` that is not a plain id, and any path that would leave the server's folder.
  All file access goes through an `os.Root` opened on the server's volume, so symbolic links
  cannot be used to read another server's files or the host.
- Symbolic links inside the ticked folders. They are skipped.
- Anything inside a `never` folder such as `lua`, `cfg` or `data`, at the top level or inside
  an addon, even if the panel asks for it.
- Upload links that are not `https`, and storage addresses that resolve to private, loopback
  or link-local addresses, unless `ALLOW_PRIVATE_ENDPOINTS=true` is set.

The agent never receives storage credentials. It only holds signed links, each valid for one
object key and for a limited time.
