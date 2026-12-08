package main

import (
	"context"
	"errors"
	"log"
	"time"
)

// Agent polls the panel and works through one job at a time.
type Agent struct {
	cfg     Config
	panel   *PanelClient
	storage *StorageClient
}

func NewAgent(cfg Config) *Agent {
	return &Agent{
		cfg:     cfg,
		panel:   NewPanelClient(cfg.PanelURL, cfg.Token),
		storage: NewStorageClient(cfg.AllowPrivateStorage),
	}
}

// Run blocks until the context is cancelled.
func (a *Agent) Run(ctx context.Context) {
	wait := a.cfg.PollInterval
	failures := 0
	connected := false

	for ctx.Err() == nil {
		reply, err := a.panel.Poll(ctx)
		switch {
		case err != nil:
			if ctx.Err() != nil {
				return
			}
			failures++
			connected = false
			log.Printf("could not reach the panel: %v", err)
			sleep(ctx, backoff(failures, a.cfg.PollInterval))
			continue
		case !connected:
			connected = true
			log.Print("connected to the panel, waiting for work")
		}
		failures = 0

		if reply.PollSeconds > 0 {
			wait = time.Duration(reply.PollSeconds) * time.Second
		}

		if reply.Job == nil {
			sleep(ctx, wait)
			continue
		}

		if err := a.handle(ctx, reply.Job); err != nil && !errors.Is(err, context.Canceled) {
			log.Printf("run %d stopped: %v", reply.Job.RunID, err)
		}
	}
}

func (a *Agent) handle(ctx context.Context, job *Job) error {
	root, err := OpenServerRoot(a.cfg.VolumesDir, job.ServerUUID)
	if err != nil {
		// Tell the panel right away instead of leaving the run to time out.
		_ = a.panel.Fail(ctx, job.RunID, err.Error())
		return err
	}
	defer root.Close()

	status := "uploading"

	if job.Phase == "scan" {
		log.Printf("run %d: scanning %d selected paths of server %s", job.RunID, len(job.Roots), job.ServerUUID)

		count := 0
		status, err = ScanAndSend(ctx, root, job, func(batch []FileInfo, done bool) (string, error) {
			count += len(batch)
			return a.panel.Files(ctx, job.RunID, batch, done)
		})
		if err != nil {
			if !errors.Is(err, context.Canceled) {
				_ = a.panel.Fail(ctx, job.RunID, err.Error())
			}
			return err
		}

		log.Printf("run %d: found %d files, panel says %q", job.RunID, count, status)
	}

	if status != "uploading" {
		return nil
	}

	uploader := &Uploader{
		panel:     a.panel,
		storage:   a.storage,
		root:      root,
		job:       job,
		tempDir:   a.cfg.TempDir,
		bzip2Path: a.cfg.Bzip2Path,
	}

	final, uploaded, failed, err := uploader.Run(ctx)
	if err != nil {
		return err
	}

	log.Printf("run %d: finished as %q, %d uploaded, %d failed", job.RunID, final, uploaded, failed)
	return nil
}

func backoff(failures int, base time.Duration) time.Duration {
	delay := base
	for i := 1; i < failures && delay < 2*time.Minute; i++ {
		delay *= 2
	}
	if delay > 2*time.Minute {
		delay = 2 * time.Minute
	}
	return delay
}

func sleep(ctx context.Context, d time.Duration) {
	timer := time.NewTimer(d)
	defer timer.Stop()
	select {
	case <-ctx.Done():
	case <-timer.C:
	}
}
