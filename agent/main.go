// Command fastdl-agent runs on a Pelican node. It asks the panel for sync work, lists the
// ticked folders of a game server from local disk, compresses new or changed files with bzip2
// and uploads them straight to S3-compatible storage through links the panel signed.
//
// The agent never holds storage credentials and never accepts inbound connections.
package main

import (
	"context"
	"errors"
	"fmt"
	"log"
	"os"
	"os/exec"
	"os/signal"
	"strconv"
	"strings"
	"syscall"
	"time"
)

// Version is reported to the panel. It is overridden at build time with -ldflags.
var Version = "0.2.1"

// Config is read from the environment once at start.
type Config struct {
	PanelURL            string
	Token               string
	VolumesDir          string
	TempDir             string
	AllowPrivateStorage bool
	AllowInsecurePanel  bool
	PollInterval        time.Duration
	Bzip2Path           string
}

func loadConfig() (Config, error) {
	cfg := Config{
		PanelURL:            strings.TrimRight(os.Getenv("PANEL_URL"), "/"),
		Token:               strings.TrimSpace(os.Getenv("AGENT_TOKEN")),
		VolumesDir:          envOr("VOLUMES_DIR", "/volumes"),
		TempDir:             envOr("TMP_DIR", os.TempDir()),
		AllowPrivateStorage: envBool("ALLOW_PRIVATE_ENDPOINTS"),
		AllowInsecurePanel:  envBool("ALLOW_INSECURE_PANEL"),
		PollInterval:        5 * time.Second,
	}

	if cfg.PanelURL == "" {
		return cfg, errors.New("PANEL_URL is not set, for example https://panel.example.com")
	}
	if cfg.Token == "" {
		return cfg, errors.New("AGENT_TOKEN is not set, create one under Admin > FastDL > Node agents")
	}
	if !strings.HasPrefix(cfg.PanelURL, "https://") && !cfg.AllowInsecurePanel {
		return cfg, errors.New("PANEL_URL must start with https:// (set ALLOW_INSECURE_PANEL=true to allow http on a trusted network)")
	}
	if info, err := os.Stat(cfg.VolumesDir); err != nil || !info.IsDir() {
		return cfg, fmt.Errorf("VOLUMES_DIR %q is not a directory, mount the node's volumes folder there", cfg.VolumesDir)
	}

	path, err := exec.LookPath(envOr("BZIP2_PATH", "bzip2"))
	if err != nil {
		return cfg, errors.New("the bzip2 program was not found")
	}
	cfg.Bzip2Path = path

	return cfg, nil
}

func envOr(key, fallback string) string {
	if value := strings.TrimSpace(os.Getenv(key)); value != "" {
		return value
	}
	return fallback
}

func envBool(key string) bool {
	value, _ := strconv.ParseBool(strings.TrimSpace(os.Getenv(key)))
	return value
}

func main() {
	log.SetFlags(log.LstdFlags | log.LUTC)

	cfg, err := loadConfig()
	if err != nil {
		log.Fatalf("configuration error: %v", err)
	}

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	log.Printf("fastdl-agent %s started, panel %s, volumes %s", Version, cfg.PanelURL, cfg.VolumesDir)

	agent := NewAgent(cfg)
	agent.Run(ctx)

	log.Print("fastdl-agent stopped")
}
