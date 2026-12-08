package main

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"strings"
)

var serverUUIDPattern = regexp.MustCompile(`^[0-9a-fA-F-]{8,64}$`)

const scanBatchSize = 2000

// OpenServerRoot opens the volume of one game server. Everything the agent reads goes through
// the returned root, which refuses any path that would leave the server's folder, including
// through symbolic links a server owner could create.
func OpenServerRoot(volumesDir, serverUUID string) (*os.Root, error) {
	if !serverUUIDPattern.MatchString(serverUUID) {
		return nil, fmt.Errorf("refusing server id %q", serverUUID)
	}

	root, err := os.OpenRoot(filepath.Join(volumesDir, serverUUID))
	if err != nil {
		return nil, fmt.Errorf("server folder not found under the volumes directory: %w", err)
	}
	return root, nil
}

// cleanRelative turns a path from the panel into a safe slash-separated relative path.
func cleanRelative(p string) (string, bool) {
	if p == "" || strings.ContainsAny(p, "\\\x00") {
		return "", false
	}
	cleaned := path.Clean("/" + p)[1:]
	if cleaned == "" || !fs.ValidPath(cleaned) {
		return "", false
	}
	for _, segment := range strings.Split(p, "/") {
		if segment == ".." {
			return "", false
		}
	}
	return cleaned, true
}

// isNever reports whether a path relative to the game directory is inside a folder that must
// never be listed or uploaded (lua, cfg, data and so on), either at the top level or inside an addon.
func isNever(rel string, job *Job) bool {
	segments := strings.Split(rel, "/")
	if len(segments) == 0 {
		return false
	}

	first := strings.ToLower(segments[0])
	if job.AddonDir != "" && first == strings.ToLower(job.AddonDir) {
		if len(segments) < 3 {
			return false
		}
		first = strings.ToLower(segments[2])
	}

	for _, never := range job.Never {
		if first == strings.ToLower(never) {
			return true
		}
	}
	return false
}

// ScanAndSend walks the selected paths and hands the files to send in batches. The last call
// to send has done set to true and returns the run status the panel decided on.
func ScanAndSend(ctx context.Context, root *os.Root, job *Job, send func(batch []FileInfo, done bool) (string, error)) (string, error) {
	gameDir, ok := cleanRelative(job.GameDir)
	if !ok {
		return send(nil, true)
	}

	batch := make([]FileInfo, 0, scanBatchSize)
	flush := func() error {
		if len(batch) < scanBatchSize {
			return nil
		}
		if _, err := send(batch, false); err != nil {
			return err
		}
		batch = make([]FileInfo, 0, scanBatchSize)
		return nil
	}

	add := func(rel string, info fs.FileInfo) error {
		if !info.Mode().IsRegular() {
			return nil
		}
		batch = append(batch, FileInfo{Path: rel, Size: info.Size(), Mtime: info.ModTime().Unix()})
		return flush()
	}

	fsys := root.FS()

	for _, selected := range job.Roots {
		rel, ok := cleanRelative(selected)
		if !ok || isNever(rel, job) {
			continue
		}

		full := path.Join(gameDir, rel)
		info, err := root.Lstat(full)
		if err != nil || info.Mode()&fs.ModeSymlink != 0 {
			continue // a ticked path that no longer exists, or a link, has nothing to upload
		}

		if !info.IsDir() {
			if err := add(rel, info); err != nil {
				return "", err
			}
			continue
		}

		err = fs.WalkDir(fsys, full, func(p string, d fs.DirEntry, walkErr error) error {
			if ctx.Err() != nil {
				return ctx.Err()
			}
			if walkErr != nil {
				if d != nil && d.IsDir() {
					return fs.SkipDir
				}
				return nil
			}

			relative := strings.TrimPrefix(p, gameDir+"/")
			if d.Type()&fs.ModeSymlink != 0 {
				return nil
			}
			if d.IsDir() {
				if isNever(relative, job) {
					return fs.SkipDir
				}
				return nil
			}

			fileInfo, err := d.Info()
			if err != nil {
				return nil
			}
			return add(relative, fileInfo)
		})
		if err != nil {
			if errors.Is(err, context.Canceled) {
				return "", err
			}
			return "", fmt.Errorf("scanning %s: %w", rel, err)
		}
	}

	return send(batch, true)
}
