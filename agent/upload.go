package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path"
	"sync"
	"time"
)

// Uploader works through the uploads of one run.
type Uploader struct {
	panel     *PanelClient
	storage   *StorageClient
	root      *os.Root
	job       *Job
	tempDir   string
	bzip2Path string
}

// Run asks the panel for uploads until none are left. It returns the final run status.
func (u *Uploader) Run(ctx context.Context) (status string, uploaded, failed int, err error) {
	workers := u.job.Concurrency
	if workers < 1 {
		workers = 1
	}

	for {
		reply, err := u.panel.Next(ctx, u.job.RunID, workers*4)
		if err != nil {
			return "", uploaded, failed, err
		}
		if len(reply.Uploads) == 0 {
			return reply.Status, uploaded, failed, nil
		}

		ok, bad, status, err := u.batch(ctx, reply.Uploads, workers)
		uploaded += ok
		failed += bad
		if err != nil {
			return "", uploaded, failed, err
		}
		if status != "uploading" {
			return status, uploaded, failed, nil // cancelled or failed on the panel side
		}
	}
}

// batch uploads one set of files with a worker pool. Results are reported while it runs, which
// also tells the panel the agent is still alive during long uploads.
func (u *Uploader) batch(ctx context.Context, uploads []Upload, workers int) (ok, bad int, status string, err error) {
	queue := make(chan Upload)
	results := make(chan Result, len(uploads))

	var wg sync.WaitGroup
	for i := 0; i < workers; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for upload := range queue {
				results <- u.one(ctx, upload)
			}
		}()
	}

	go func() {
		defer close(queue)
		for _, upload := range uploads {
			select {
			case queue <- upload:
			case <-ctx.Done():
				return
			}
		}
	}()

	go func() {
		wg.Wait()
		close(results)
	}()

	status = "uploading"
	ticker := time.NewTicker(10 * time.Second)
	defer ticker.Stop()

	var pending []Result
	report := func() error {
		reported, reportErr := u.panel.Results(ctx, u.job.RunID, pending)
		if reportErr != nil {
			return reportErr
		}
		pending = nil
		status = reported
		return nil
	}

	for {
		select {
		case result, open := <-results:
			if !open {
				return ok, bad, status, report()
			}
			if result.OK {
				ok++
			} else {
				bad++
			}
			pending = append(pending, result)
			if len(pending) >= 50 {
				if err := report(); err != nil {
					return ok, bad, status, err
				}
			}
		case <-ticker.C:
			if err := report(); err != nil {
				return ok, bad, status, err
			}
		}
	}
}

// one prepares and uploads a single file. Problems with one file never stop the run.
func (u *Uploader) one(ctx context.Context, upload Upload) Result {
	result := Result{ID: upload.ID}

	stored, parts, err := u.transfer(ctx, upload)
	if err != nil {
		if ctx.Err() != nil {
			result.Error = "the agent was stopped"
		} else {
			result.Error = err.Error()
		}
		return result
	}

	result.OK = true
	result.StoredSize = stored
	result.Parts = parts
	return result
}

func (u *Uploader) transfer(ctx context.Context, upload Upload) (int64, []Part, error) {
	rel, ok := cleanRelative(upload.Path)
	gameDir, gameOK := cleanRelative(u.job.GameDir)
	if !ok || !gameOK || isNever(rel, u.job) {
		return 0, nil, errors.New("the agent refused this path")
	}

	source, err := u.root.Open(path.Join(gameDir, rel))
	if err != nil {
		return 0, nil, fmt.Errorf("could not open the file: %w", unwrapPath(err))
	}
	defer source.Close()

	info, err := source.Stat()
	if err != nil || !info.Mode().IsRegular() {
		return 0, nil, errors.New("not a regular file")
	}

	body := source
	size := info.Size()

	if upload.Compress {
		packed, err := u.compress(ctx, source)
		if err != nil {
			return 0, nil, err
		}
		defer func() {
			packed.Close()
			os.Remove(packed.Name())
		}()

		packedInfo, err := packed.Stat()
		if err != nil {
			return 0, nil, err
		}
		body = packed
		size = packedInfo.Size()
	}

	if u.job.MultipartThreshold > 0 && size > u.job.MultipartThreshold {
		parts, err := u.multipart(ctx, upload, body, size)
		return size, parts, err
	}

	_, err = u.storage.Put(ctx, upload.URL, upload.Headers, size, func() (io.ReadCloser, error) {
		return io.NopCloser(io.NewSectionReader(body, 0, size)), nil
	})
	return size, nil, err
}

// compress writes a bzip2 copy of source to a temporary file, using the reference bzip2
// program at its strongest setting. That is the format Source clients expect.
func (u *Uploader) compress(ctx context.Context, source *os.File) (*os.File, error) {
	packed, err := os.CreateTemp(u.tempDir, "fastdl-*.bz2")
	if err != nil {
		return nil, fmt.Errorf("could not create a temporary file: %w", unwrapPath(err))
	}

	cmd := exec.CommandContext(ctx, u.bzip2Path, "-9", "-c")
	cmd.Stdin = source
	cmd.Stdout = packed

	if err := cmd.Run(); err != nil {
		packed.Close()
		os.Remove(packed.Name())
		return nil, fmt.Errorf("bzip2 failed: %w", err)
	}

	return packed, nil
}

func (u *Uploader) multipart(ctx context.Context, upload Upload, body *os.File, size int64) ([]Part, error) {
	plan, err := u.panel.Multipart(ctx, u.job.RunID, upload.ID, size)
	if err != nil {
		return nil, err
	}
	if plan.PartSize <= 0 || int64(len(plan.URLs))*plan.PartSize < size {
		return nil, errors.New("the panel sent an incomplete multipart plan")
	}

	parts := make([]Part, 0, len(plan.URLs))
	for index, link := range plan.URLs {
		offset := int64(index) * plan.PartSize
		if offset >= size {
			break
		}
		length := min(plan.PartSize, size-offset)

		etag, err := u.storage.Put(ctx, link, nil, length, func() (io.ReadCloser, error) {
			return io.NopCloser(io.NewSectionReader(body, offset, length)), nil
		})
		if err != nil {
			return nil, fmt.Errorf("part %d: %w", index+1, err)
		}
		if etag == "" {
			return nil, fmt.Errorf("part %d: the storage did not return an ETag", index+1)
		}

		parts = append(parts, Part{Number: index + 1, ETag: etag})
	}

	return parts, nil
}

// unwrapPath removes host paths from file errors before they are sent to the panel.
func unwrapPath(err error) error {
	var pathErr *os.PathError
	if errors.As(err, &pathErr) {
		return pathErr.Err
	}
	return err
}
