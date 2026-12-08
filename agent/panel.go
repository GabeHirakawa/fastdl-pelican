package main

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"time"
)

// Job is the work the panel hands out. See PROTOCOL.md.
type Job struct {
	RunID              int64    `json:"run_id"`
	Phase              string   `json:"phase"`
	ServerUUID         string   `json:"server_uuid"`
	GameDir            string   `json:"game_dir"`
	Roots              []string `json:"roots"`
	Never              []string `json:"never"`
	AddonDir           string   `json:"addon_dir"`
	Concurrency        int      `json:"concurrency"`
	MultipartThreshold int64    `json:"multipart_threshold"`
}

type PollReply struct {
	Job         *Job `json:"job"`
	PollSeconds int  `json:"poll_seconds"`
}

// FileInfo is one scanned file. It is sent as a compact [path, size, mtime] array.
type FileInfo struct {
	Path  string
	Size  int64
	Mtime int64
}

func (f FileInfo) MarshalJSON() ([]byte, error) {
	return json.Marshal([]any{f.Path, f.Size, f.Mtime})
}

// Upload is one file the panel wants in the bucket, with the signed link to put it there.
type Upload struct {
	ID       int64             `json:"id"`
	Path     string            `json:"path"`
	Key      string            `json:"key"`
	Size     int64             `json:"size"`
	Compress bool              `json:"compress"`
	URL      string            `json:"url"`
	Headers  map[string]string `json:"headers"`
}

type RunReply struct {
	Status  string   `json:"status"`
	Uploads []Upload `json:"uploads"`
}

type Part struct {
	Number int    `json:"number"`
	ETag   string `json:"etag"`
}

type Result struct {
	ID         int64  `json:"id"`
	OK         bool   `json:"ok"`
	StoredSize int64  `json:"stored_size"`
	Error      string `json:"error,omitempty"`
	Parts      []Part `json:"parts,omitempty"`
}

type MultipartReply struct {
	PartSize int64    `json:"part_size"`
	URLs     []string `json:"urls"`
}

// PanelClient speaks the agent API of the FastDL plugin.
type PanelClient struct {
	base  string
	token string
	http  *http.Client
}

func NewPanelClient(base, token string) *PanelClient {
	return &PanelClient{base: base + "/api/fastdl/agent", token: token, http: &http.Client{Timeout: 5 * time.Minute}}
}

func (c *PanelClient) Poll(ctx context.Context) (*PollReply, error) {
	var reply PollReply
	return &reply, c.post(ctx, "/poll", map[string]any{"version": Version}, &reply)
}

func (c *PanelClient) Files(ctx context.Context, run int64, files []FileInfo, done bool) (string, error) {
	if files == nil {
		files = []FileInfo{}
	}
	var reply RunReply
	err := c.post(ctx, fmt.Sprintf("/runs/%d/files", run), map[string]any{"files": files, "done": done}, &reply)
	return reply.Status, err
}

// Fail tells the panel the server's files could not be read, so the run ends
// as failed. Reporting an empty file list instead would look like an emptied
// server and could remove everything from the bucket.
func (c *PanelClient) Fail(ctx context.Context, run int64, reason string) error {
	if len(reason) > 400 {
		reason = reason[:400]
	}
	var reply RunReply
	return c.post(ctx, fmt.Sprintf("/runs/%d/files", run), map[string]any{"files": []FileInfo{}, "done": false, "error": reason}, &reply)
}

func (c *PanelClient) Next(ctx context.Context, run int64, limit int) (*RunReply, error) {
	var reply RunReply
	return &reply, c.post(ctx, fmt.Sprintf("/runs/%d/next", run), map[string]any{"limit": limit}, &reply)
}

func (c *PanelClient) Multipart(ctx context.Context, run, id, size int64) (*MultipartReply, error) {
	var reply MultipartReply
	return &reply, c.post(ctx, fmt.Sprintf("/runs/%d/multipart", run), map[string]any{"id": id, "size": size}, &reply)
}

func (c *PanelClient) Results(ctx context.Context, run int64, results []Result) (string, error) {
	if results == nil {
		results = []Result{}
	}
	var reply RunReply
	err := c.post(ctx, fmt.Sprintf("/runs/%d/results", run), map[string]any{"results": results}, &reply)
	return reply.Status, err
}

// post sends JSON and decodes a JSON reply. Short network trouble is retried a few times.
func (c *PanelClient) post(ctx context.Context, path string, body, out any) error {
	payload, err := json.Marshal(body)
	if err != nil {
		return err
	}

	var last error
	for attempt := 1; attempt <= 4; attempt++ {
		if attempt > 1 {
			sleep(ctx, time.Duration(attempt*attempt)*time.Second)
		}
		if ctx.Err() != nil {
			return ctx.Err()
		}

		retry, err := c.do(ctx, path, payload, out)
		if err == nil {
			return nil
		}
		last = err
		if !retry {
			break
		}
	}
	return last
}

func (c *PanelClient) do(ctx context.Context, path string, payload []byte, out any) (retry bool, err error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.base+path, bytes.NewReader(payload))
	if err != nil {
		return false, err
	}
	req.Header.Set("Authorization", "Bearer "+c.token)
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	req.Header.Set("X-Fastdl-Agent-Version", Version)
	req.Header.Set("User-Agent", "fastdl-agent/"+Version)

	resp, err := c.http.Do(req)
	if err != nil {
		return true, err
	}
	defer resp.Body.Close()

	data, _ := io.ReadAll(io.LimitReader(resp.Body, 32<<20))
	if resp.StatusCode < 200 || resp.StatusCode > 299 {
		message := string(bytes.TrimSpace(data))
		if len(message) > 300 {
			message = message[:300]
		}
		if resp.StatusCode == http.StatusUnauthorized {
			message = "the panel rejected the agent token"
		}
		return resp.StatusCode >= 500 || resp.StatusCode == http.StatusTooManyRequests, fmt.Errorf("panel answered %d on %s: %s", resp.StatusCode, path, message)
	}

	if out == nil {
		return false, nil
	}
	if err := json.Unmarshal(data, out); err != nil {
		return false, fmt.Errorf("panel sent an unreadable answer on %s: %w", path, err)
	}
	return false, nil
}
