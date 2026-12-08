package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"strings"
	"syscall"
	"time"
)

// StorageClient sends file data to signed links. The links come from the panel, but the
// storage address in them was typed by a server owner, so by default the agent refuses to
// connect to private, loopback and link-local addresses on the node's network.
type StorageClient struct {
	http         *http.Client
	allowPrivate bool
}

var errPrivateAddress = errors.New("the storage address is private or local, which this agent does not allow")

func NewStorageClient(allowPrivate bool) *StorageClient {
	dialer := &net.Dialer{Timeout: 15 * time.Second, KeepAlive: 30 * time.Second}
	if !allowPrivate {
		// Control runs after DNS resolution with the address that is really being dialed,
		// so a host name cannot be used to sneak in a private address.
		dialer.Control = func(network, address string, _ syscall.RawConn) error {
			addrPort, err := netip.ParseAddrPort(address)
			if err != nil || !isPublicAddr(addrPort.Addr()) {
				return errPrivateAddress
			}
			return nil
		}
	}

	transport := &http.Transport{
		Proxy:                 nil,
		DialContext:           dialer.DialContext,
		ForceAttemptHTTP2:     false,
		MaxIdleConnsPerHost:   16,
		TLSHandshakeTimeout:   15 * time.Second,
		ResponseHeaderTimeout: 2 * time.Minute,
		ExpectContinueTimeout: 2 * time.Second,
	}

	return &StorageClient{
		allowPrivate: allowPrivate,
		http: &http.Client{
			Transport: transport,
			// A signed link must be answered by the storage itself.
			CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		},
	}
}

func isPublicAddr(addr netip.Addr) bool {
	addr = addr.Unmap()
	if !addr.IsValid() || addr.IsLoopback() || addr.IsPrivate() || addr.IsLinkLocalUnicast() ||
		addr.IsLinkLocalMulticast() || addr.IsMulticast() || addr.IsUnspecified() || addr.IsInterfaceLocalMulticast() {
		return false
	}
	// Carrier-grade NAT, which some hosting networks use internally.
	return !netip.MustParsePrefix("100.64.0.0/10").Contains(addr)
}

func (s *StorageClient) checkURL(raw string) error {
	parsed, err := url.Parse(raw)
	if err != nil || parsed.Host == "" {
		return errors.New("the upload link is not a valid address")
	}
	if parsed.Scheme != "https" && !(parsed.Scheme == "http" && s.allowPrivate) {
		return errors.New("the upload link must use https")
	}
	return nil
}

// Put uploads size bytes from body to a signed link and returns the ETag header of the answer.
// newBody is called again for every attempt.
func (s *StorageClient) Put(ctx context.Context, link string, headers map[string]string, size int64, newBody func() (io.ReadCloser, error)) (string, error) {
	if err := s.checkURL(link); err != nil {
		return "", err
	}

	var last error
	for attempt := 1; attempt <= 3; attempt++ {
		if attempt > 1 {
			sleep(ctx, time.Duration(attempt*2)*time.Second)
		}
		if ctx.Err() != nil {
			return "", ctx.Err()
		}

		etag, retry, err := s.put(ctx, link, headers, size, newBody)
		if err == nil {
			return etag, nil
		}
		last = err
		if !retry {
			break
		}
	}
	return "", last
}

func (s *StorageClient) put(ctx context.Context, link string, headers map[string]string, size int64, newBody func() (io.ReadCloser, error)) (etag string, retry bool, err error) {
	body, err := newBody()
	if err != nil {
		return "", false, err
	}
	defer body.Close()

	req, err := http.NewRequestWithContext(ctx, http.MethodPut, link, body)
	if err != nil {
		return "", false, err
	}
	req.ContentLength = size
	for name, value := range headers {
		req.Header.Set(name, value)
	}
	req.Header.Set("User-Agent", "fastdl-agent/"+Version)

	resp, err := s.http.Do(req)
	if err != nil {
		if errors.Is(err, errPrivateAddress) {
			return "", false, errPrivateAddress
		}
		return "", true, describeNetError(err)
	}
	defer resp.Body.Close()

	data, _ := io.ReadAll(io.LimitReader(resp.Body, 4096))
	if resp.StatusCode < 200 || resp.StatusCode > 299 {
		message := strings.Join(strings.Fields(string(data)), " ")
		if len(message) > 300 {
			message = message[:300]
		}
		return "", resp.StatusCode >= 500 || resp.StatusCode == http.StatusTooManyRequests,
			fmt.Errorf("storage answered %d: %s", resp.StatusCode, message)
	}

	return resp.Header.Get("ETag"), false, nil
}

// describeNetError strips the signed link out of transport errors so it never reaches a log.
func describeNetError(err error) error {
	var urlErr *url.Error
	if errors.As(err, &urlErr) {
		return fmt.Errorf("upload failed: %w", urlErr.Err)
	}
	return err
}
