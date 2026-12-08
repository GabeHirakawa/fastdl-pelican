package main

import (
	"compress/bzip2"
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"os"
	"os/exec"
	"path/filepath"
	"sort"
	"strings"
	"sync"
	"testing"
)

const testUUID = "0b1c2d3e-aaaa-bbbb-cccc-1234567890ab"

func writeFile(t *testing.T, base, rel, content string) {
	t.Helper()
	full := filepath.Join(base, filepath.FromSlash(rel))
	if err := os.MkdirAll(filepath.Dir(full), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(full, []byte(content), 0o644); err != nil {
		t.Fatal(err)
	}
}

// serverFixture builds a small Garry's Mod style server volume.
func serverFixture(t *testing.T) (volumes string) {
	t.Helper()
	volumes = t.TempDir()
	server := filepath.Join(volumes, testUUID)

	writeFile(t, server, "garrysmod/materials/darkrp/logo.vmt", "logo")
	writeFile(t, server, "garrysmod/materials/darkrp/hud/wallet.vtf", strings.Repeat("wallet", 500))
	writeFile(t, server, "garrysmod/materials/vgui/stock.vtf", "stock")
	writeFile(t, server, "garrysmod/maps/rp_downtown_v4c.bsp", strings.Repeat("map", 1000))
	writeFile(t, server, "garrysmod/maps/gm_construct.bsp", "construct")
	writeFile(t, server, "garrysmod/addons/m9k/models/weapons/v_m9.mdl", "model")
	writeFile(t, server, "garrysmod/addons/m9k/lua/autorun/m9k.lua", "secret lua")
	writeFile(t, server, "garrysmod/lua/autorun/config.lua", "secret")
	writeFile(t, server, "garrysmod/cfg/server.cfg", "rcon_password hunter2")
	writeFile(t, volumes, "other-server/garrysmod/materials/private.vtf", "other tenant")
	writeFile(t, volumes, "secret.txt", "host secret")

	// Links a server owner could plant to read outside their own volume.
	mustSymlink(t, filepath.Join(volumes, "secret.txt"), filepath.Join(server, "garrysmod/materials/darkrp/escape.vtf"))
	mustSymlink(t, filepath.Join(volumes, "other-server"), filepath.Join(server, "garrysmod/materials/linked"))

	return volumes
}

func mustSymlink(t *testing.T, target, link string) {
	t.Helper()
	if err := os.Symlink(target, link); err != nil {
		t.Skipf("symlinks are not available: %v", err)
	}
}

func gmodJob(roots ...string) *Job {
	return &Job{
		RunID:      7,
		Phase:      "scan",
		ServerUUID: testUUID,
		GameDir:    "garrysmod",
		Roots:      roots,
		Never:      []string{"lua", "cfg", "data"},
		AddonDir:   "addons",
	}
}

func scan(t *testing.T, volumes string, job *Job) []string {
	t.Helper()
	root, err := OpenServerRoot(volumes, job.ServerUUID)
	if err != nil {
		t.Fatal(err)
	}
	defer root.Close()

	var paths []string
	doneCalls := 0
	_, err = ScanAndSend(context.Background(), root, job, func(batch []FileInfo, done bool) (string, error) {
		if done {
			doneCalls++
		}
		for _, file := range batch {
			if file.Size <= 0 || file.Mtime <= 0 {
				t.Errorf("%s has size %d and mtime %d", file.Path, file.Size, file.Mtime)
			}
			paths = append(paths, file.Path)
		}
		return "uploading", nil
	})
	if err != nil {
		t.Fatal(err)
	}
	if doneCalls != 1 {
		t.Fatalf("expected exactly one final batch, got %d", doneCalls)
	}
	sort.Strings(paths)
	return paths
}

func TestScanListsOnlySelectedRoots(t *testing.T) {
	volumes := serverFixture(t)

	got := scan(t, volumes, gmodJob("materials/darkrp", "maps/rp_downtown_v4c.bsp", "addons/m9k", "missing/folder"))
	want := []string{
		"addons/m9k/models/weapons/v_m9.mdl",
		"maps/rp_downtown_v4c.bsp",
		"materials/darkrp/hud/wallet.vtf",
		"materials/darkrp/logo.vmt",
	}

	if strings.Join(got, "\n") != strings.Join(want, "\n") {
		t.Fatalf("scan returned\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
}

func TestScanNeverLeavesTheServerOrEntersNeverFolders(t *testing.T) {
	volumes := serverFixture(t)

	// Even when the panel asks for them, never-folders, links and paths outside the server stay unread.
	got := scan(t, volumes, gmodJob("lua", "cfg", "addons/m9k/lua", "materials", "../other-server", "materials/linked", "materials/darkrp/escape.vtf", "/etc"))

	for _, path := range got {
		lower := strings.ToLower(path)
		if strings.Contains(lower, "lua") || strings.Contains(lower, "cfg") || strings.Contains(lower, "private") || strings.Contains(lower, "escape") || strings.Contains(lower, "linked") {
			t.Errorf("scan returned a path it must never return: %s", path)
		}
	}
	if len(got) != 3 {
		t.Fatalf("expected the 3 real material files, got %v", got)
	}
}

func TestScanRefusesStrangeServerIDs(t *testing.T) {
	volumes := serverFixture(t)
	for _, id := range []string{"..", "../" + testUUID, "other-server", "", "a/b"} {
		if _, err := OpenServerRoot(volumes, id); err == nil {
			t.Errorf("server id %q was accepted", id)
		}
	}
}

func TestScanSendsLargeListingsInBatches(t *testing.T) {
	volumes := t.TempDir()
	server := filepath.Join(volumes, testUUID)
	for i := 0; i < scanBatchSize+25; i++ {
		writeFile(t, server, filepath.Join("garrysmod/sound/pack", "s"+strings.Repeat("x", i%7)+"_"+itoa(i)+".wav"), "x")
	}

	root, _ := OpenServerRoot(volumes, testUUID)
	defer root.Close()

	var sizes []int
	_, err := ScanAndSend(context.Background(), root, gmodJob("sound"), func(batch []FileInfo, done bool) (string, error) {
		sizes = append(sizes, len(batch))
		return "uploading", nil
	})
	if err != nil {
		t.Fatal(err)
	}
	if len(sizes) != 2 || sizes[0] != scanBatchSize || sizes[1] != 25 {
		t.Fatalf("unexpected batch sizes %v", sizes)
	}
}

func itoa(i int) string {
	data, _ := json.Marshal(i)
	return string(data)
}

func TestIsPublicAddr(t *testing.T) {
	public := []string{"93.184.216.34", "2606:4700::1111", "1.1.1.1"}
	private := []string{"127.0.0.1", "10.1.2.3", "172.16.0.9", "192.168.1.1", "169.254.169.254", "100.64.0.1", "::1", "fd00::1", "fe80::1", "0.0.0.0", "::ffff:10.0.0.1"}

	for _, address := range public {
		if !isPublicAddr(netip.MustParseAddr(address)) {
			t.Errorf("%s should be allowed", address)
		}
	}
	for _, address := range private {
		if isPublicAddr(netip.MustParseAddr(address)) {
			t.Errorf("%s should be refused", address)
		}
	}
}

func TestStorageRefusesPrivateAddressesByDefault(t *testing.T) {
	hits := 0
	server := httptest.NewTLSServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { hits++ }))
	defer server.Close()

	client := NewStorageClient(false)
	_, err := client.Put(context.Background(), server.URL+"/bucket/key", nil, 1, func() (io.ReadCloser, error) {
		return io.NopCloser(strings.NewReader("x")), nil
	})
	if err == nil || hits != 0 {
		t.Fatalf("a loopback storage address was contacted (hits %d, err %v)", hits, err)
	}

	if _, err := client.Put(context.Background(), "http://example.com/key", nil, 1, nil); err == nil {
		t.Fatal("a plain http link was accepted")
	}
}

// fakeWorld plays both the panel and the bucket for an end-to-end run of the agent.
type fakeWorld struct {
	mu        sync.Mutex
	t         *testing.T
	storage   *httptest.Server
	objects   map[string][]byte
	headers   map[string]http.Header
	uploads   []Upload
	leased    bool
	results   []Result
	scanned   []string
	multipart map[int64]int64
	partSize  int64
}

func newFakeWorld(t *testing.T) (*fakeWorld, *httptest.Server) {
	world := &fakeWorld{t: t, objects: map[string][]byte{}, headers: map[string]http.Header{}, multipart: map[int64]int64{}, partSize: 1024}

	world.storage = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPut || r.URL.Query().Get("signature") != "ok" {
			http.Error(w, "<Error><Code>SignatureDoesNotMatch</Code></Error>", http.StatusForbidden)
			return
		}
		body, _ := io.ReadAll(r.Body)
		if int64(len(body)) != r.ContentLength {
			http.Error(w, "length mismatch", http.StatusBadRequest)
			return
		}
		key := r.URL.Path
		if part := r.URL.Query().Get("partNumber"); part != "" {
			key += "#" + part
		}
		world.mu.Lock()
		world.objects[key] = body
		world.headers[key] = r.Header.Clone()
		world.mu.Unlock()
		w.Header().Set("ETag", `"etag-`+r.URL.Query().Get("partNumber")+`"`)
	}))
	t.Cleanup(world.storage.Close)

	panel := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer fdl_test.secret" {
			http.Error(w, `{"error":"Invalid agent token."}`, http.StatusUnauthorized)
			return
		}
		var body map[string]json.RawMessage
		_ = json.NewDecoder(r.Body).Decode(&body)

		world.mu.Lock()
		defer world.mu.Unlock()

		reply := map[string]any{"status": "uploading", "uploads": []Upload{}}
		switch {
		case strings.HasSuffix(r.URL.Path, "/files"):
			var files [][]any
			_ = json.Unmarshal(body["files"], &files)
			for _, file := range files {
				world.scanned = append(world.scanned, file[0].(string))
			}
		case strings.HasSuffix(r.URL.Path, "/next"):
			if !world.leased {
				world.leased = true
				reply["uploads"] = world.uploads
			} else {
				reply["status"] = "completed"
			}
		case strings.HasSuffix(r.URL.Path, "/multipart"):
			var id, size int64
			_ = json.Unmarshal(body["id"], &id)
			_ = json.Unmarshal(body["size"], &size)
			world.multipart[id] = size
			var urls []string
			for part := int64(1); (part-1)*world.partSize < size; part++ {
				urls = append(urls, world.storage.URL+"/bucket/multi?signature=ok&partNumber="+itoa(int(part)))
			}
			reply = map[string]any{"part_size": world.partSize, "urls": urls}
		case strings.HasSuffix(r.URL.Path, "/results"):
			var results []Result
			_ = json.Unmarshal(body["results"], &results)
			world.results = append(world.results, results...)
		}
		_ = json.NewEncoder(w).Encode(reply)
	}))
	t.Cleanup(panel.Close)

	return world, panel
}

func TestAgentScansCompressesAndUploads(t *testing.T) {
	bzip2Path, err := exec.LookPath("bzip2")
	if err != nil {
		t.Skip("bzip2 is not installed")
	}

	volumes := serverFixture(t)
	big := strings.Repeat("0123456789abcdef", 4096) // compresses well below the multipart threshold
	writeFile(t, filepath.Join(volumes, testUUID), "garrysmod/sound/radio/big.wav", big)
	random := make([]byte, 5000) // incompressible, so the .bz2 exceeds the tiny test threshold
	state := uint32(2463534242)
	for i := range random {
		state ^= state << 13
		state ^= state >> 17
		state ^= state << 5
		random[i] = byte(state >> 11)
	}
	writeFile(t, filepath.Join(volumes, testUUID), "garrysmod/maps/multi.bsp", string(random))

	world, panel := newFakeWorld(t)
	signed := func(key string) string { return world.storage.URL + "/bucket/" + key + "?signature=ok" }
	world.uploads = []Upload{
		{ID: 1, Path: "materials/darkrp/logo.vmt", Key: "gmod/materials/darkrp/logo.vmt.bz2", Compress: true, URL: signed("gmod/materials/darkrp/logo.vmt.bz2"), Headers: map[string]string{"Content-Type": "application/x-bzip2"}},
		{ID: 2, Path: "sound/radio/big.wav", Key: "gmod/sound/radio/big.wav.bz2", Compress: true, URL: signed("gmod/sound/radio/big.wav.bz2")},
		{ID: 3, Path: "maps/gm_construct.bsp", Key: "gmod/maps/gm_construct.bsp", Compress: false, URL: signed("gmod/maps/gm_construct.bsp")},
		{ID: 4, Path: "materials/missing.vtf", Key: "gmod/materials/missing.vtf.bz2", Compress: true, URL: signed("gmod/materials/missing.vtf.bz2")},
		{ID: 5, Path: "lua/autorun/config.lua", Key: "gmod/lua/autorun/config.lua.bz2", Compress: true, URL: signed("gmod/lua/autorun/config.lua.bz2")},
		{ID: 6, Path: "materials/darkrp/escape.vtf", Key: "gmod/materials/darkrp/escape.vtf.bz2", Compress: true, URL: signed("gmod/materials/darkrp/escape.vtf.bz2")},
		{ID: 7, Path: "materials/vgui/stock.vtf", Key: "gmod/materials/vgui/stock.vtf.bz2", Compress: true, URL: world.storage.URL + "/bucket/denied?signature=bad"},
		{ID: 8, Path: "maps/multi.bsp", Key: "gmod/maps/multi.bsp.bz2", Compress: true, URL: signed("unused")},
	}

	agent := &Agent{
		cfg:     Config{VolumesDir: volumes, TempDir: t.TempDir(), Bzip2Path: bzip2Path},
		panel:   NewPanelClient(panel.URL, "fdl_test.secret"),
		storage: NewStorageClient(true),
	}

	job := gmodJob("materials/darkrp")
	job.Concurrency = 3
	job.MultipartThreshold = 2048
	if err := agent.handle(context.Background(), job); err != nil {
		t.Fatal(err)
	}

	if len(world.scanned) != 2 {
		t.Fatalf("expected 2 scanned files, got %v", world.scanned)
	}

	unpack := func(key string) string {
		data, ok := world.objects["/bucket/"+key]
		if !ok {
			t.Fatalf("%s was not uploaded", key)
		}
		plain, err := io.ReadAll(bzip2.NewReader(strings.NewReader(string(data))))
		if err != nil {
			t.Fatalf("%s is not valid bzip2: %v", key, err)
		}
		return string(plain)
	}

	if unpack("gmod/materials/darkrp/logo.vmt.bz2") != "logo" {
		t.Error("logo.vmt.bz2 does not decompress to the source file")
	}
	if unpack("gmod/sound/radio/big.wav.bz2") != big {
		t.Error("big.wav.bz2 does not decompress to the source file")
	}
	if string(world.objects["/bucket/gmod/maps/gm_construct.bsp"]) != "construct" {
		t.Error("the uncompressed copy differs from the source file")
	}
	if got := world.headers["/bucket/gmod/materials/darkrp/logo.vmt.bz2"].Get("Content-Type"); got != "application/x-bzip2" {
		t.Errorf("signed headers were not sent, Content-Type is %q", got)
	}

	// The multipart file: parts concatenate to a valid bzip2 stream of the source.
	var joined []byte
	for part := 1; ; part++ {
		data, ok := world.objects["/bucket/multi#"+itoa(part)]
		if !ok {
			break
		}
		joined = append(joined, data...)
	}
	if int64(len(joined)) != world.multipart[8] || len(joined) <= 2048 {
		t.Fatalf("multipart upload sent %d bytes, panel was told %d", len(joined), world.multipart[8])
	}
	plain, err := io.ReadAll(bzip2.NewReader(strings.NewReader(string(joined))))
	if err != nil || string(plain) != string(random) {
		t.Fatalf("multipart parts do not decompress to the source file: %v", err)
	}

	byID := map[int64]Result{}
	for _, result := range world.results {
		byID[result.ID] = result
	}
	if len(byID) != len(world.uploads) {
		t.Fatalf("expected a result for each of the %d uploads, got %d", len(world.uploads), len(byID))
	}
	for _, id := range []int64{1, 2, 3, 8} {
		if !byID[id].OK || byID[id].StoredSize <= 0 {
			t.Errorf("upload %d should have succeeded: %+v", id, byID[id])
		}
	}
	for _, id := range []int64{4, 5, 6, 7} {
		if byID[id].OK || byID[id].Error == "" {
			t.Errorf("upload %d should have failed with a reason: %+v", id, byID[id])
		}
	}
	if len(byID[8].Parts) < 2 || byID[8].Parts[0].Number != 1 || byID[8].Parts[0].ETag == "" {
		t.Errorf("multipart result is missing its parts: %+v", byID[8])
	}
	if strings.Contains(byID[7].Error, "signature=") || strings.Contains(byID[4].Error, volumes) {
		t.Errorf("an error message leaks a signed link or a host path: %q / %q", byID[7].Error, byID[4].Error)
	}
	for key := range world.objects {
		if strings.Contains(key, "lua") || strings.Contains(key, "escape") {
			t.Errorf("a forbidden file reached the bucket: %s", key)
		}
	}
}

func TestPanelClientReportsBadToken(t *testing.T) {
	_, panel := newFakeWorld(t)
	_, err := NewPanelClient(panel.URL, "fdl_wrong.token").Poll(context.Background())
	if err == nil || !strings.Contains(err.Error(), "rejected the agent token") {
		t.Fatalf("expected a clear token error, got %v", err)
	}
}
