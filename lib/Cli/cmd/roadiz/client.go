package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"mime"
	"mime/multipart"
	"net/http"
	"net/url"
	"os"
	"path"
	"path/filepath"
	"strconv"
	"strings"
	"time"
	"unicode"
)

const (
	apiRoot    = "/api/admin/"
	maxRetries = 3
	maxWait    = time.Minute
)

type client struct {
	profile
	http *http.Client
	log  io.Writer
}

func newClient(p profile, log io.Writer) *client {
	return &client{p, &http.Client{
		// No overall timeout: exports and uploads may be long. Interrupt with Ctrl+C.
		Transport: &http.Transport{
			Proxy:                 http.ProxyFromEnvironment,
			TLSHandshakeTimeout:   10 * time.Second,
			ResponseHeaderTimeout: 2 * time.Minute,
		},
		// The API never redirects: following one could take the token elsewhere or turn a write into a read.
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}, log}
}

// apiError is an answer of the API other than a success.
type apiError struct {
	Status     int
	Title      string `json:"title"`
	Detail     string `json:"detail"`
	Violations []struct {
		PropertyPath string `json:"propertyPath"`
		Message      string `json:"message"`
	} `json:"violations"`
}

func (e *apiError) Error() string {
	message := e.Detail
	if message == "" {
		message = e.Title
	}
	if message == "" {
		message = http.StatusText(e.Status)
	}
	lines := []string{fmt.Sprintf("%d %s", e.Status, message)}
	for _, violation := range e.Violations {
		if violation.PropertyPath != "" {
			lines = append(lines, "  "+violation.PropertyPath+": "+violation.Message)
		}
	}
	if e.Status == http.StatusUnauthorized {
		lines = append(lines, "  The token is invalid, expired or revoked: run `roadiz auth login` again.")
	}
	return strings.Join(lines, "\n")
}

// endpoint resolves `nodes/12` as `/api/admin/nodes/12`, and refuses any path outside of the API.
func (c *client) endpoint(target string, query url.Values) (string, error) {
	u, err := url.Parse(target)
	if err != nil || u.IsAbs() || u.Host != "" || u.Fragment != "" {
		return "", usageError(fmt.Sprintf("invalid path %q: give one such as nodes/12 or /api/admin/nodes/12", target))
	}
	if !strings.HasPrefix(u.Path, "/") {
		u.Path, u.RawPath = apiRoot+u.Path, ""
	}
	if path.Clean(u.Path) != strings.TrimSuffix(u.Path, "/") || !strings.HasPrefix(u.Path, "/api/") {
		return "", usageError(fmt.Sprintf("path %q is not in the API", target))
	}
	values := u.Query()
	for key, list := range query {
		values[key] = append(values[key], list...)
	}
	u.RawQuery = values.Encode()
	return c.URL + u.String(), nil
}

type request struct {
	method, target string
	query          url.Values
	body           []byte
	contentType    string
	ifMatch        string
}

// do sends the request, waiting when the API asks to: a request answered `429` was not processed.
func (c *client) do(ctx context.Context, r request) (*http.Response, error) {
	address, err := c.endpoint(r.target, r.query)
	if err != nil {
		return nil, err
	}
	for try := 0; ; try++ {
		req, err := http.NewRequestWithContext(ctx, r.method, address, bytes.NewReader(r.body))
		if err != nil {
			return nil, err
		}
		if c.Token != "" {
			req.Header.Set("Authorization", "Bearer "+c.Token)
		}
		req.Header.Set("Accept", "application/ld+json, application/json;q=0.9, */*;q=0.8")
		req.Header.Set("User-Agent", "roadiz-cli/"+version)
		if len(r.body) > 0 {
			req.Header.Set("Content-Type", r.contentType)
		}
		if r.ifMatch != "" {
			req.Header.Set("If-Match", r.ifMatch)
		}
		res, err := c.http.Do(req)
		if err != nil {
			return nil, err
		}
		if res.StatusCode >= 200 && res.StatusCode < 300 {
			return res, nil
		}
		content, _ := io.ReadAll(io.LimitReader(res.Body, 1<<20))
		res.Body.Close()
		if res.StatusCode == http.StatusTooManyRequests && try < maxRetries {
			if wait, err := strconv.Atoi(res.Header.Get("Retry-After")); err == nil && wait >= 0 && time.Duration(wait)*time.Second <= maxWait {
				fmt.Fprintf(c.log, "roadiz: rate limited, waiting %d s\n", wait)
				select {
				case <-ctx.Done():
					return nil, ctx.Err()
				case <-time.After(time.Duration(wait) * time.Second):
				}
				continue
			}
		}
		failure := &apiError{Status: res.StatusCode}
		_ = json.Unmarshal(content, failure) // a proxy may answer HTML: the status is enough
		failure.Status = res.StatusCode
		return nil, failure
	}
}

func (c *client) json(ctx context.Context, r request, into any) error {
	res, err := c.do(ctx, r)
	if err != nil {
		return err
	}
	defer res.Body.Close()
	if err := json.NewDecoder(res.Body).Decode(into); err != nil {
		return fmt.Errorf("unexpected answer on %s: %w", r.target, err)
	}
	return nil
}

type collection struct {
	Member      []json.RawMessage `json:"member"`
	HydraMember []json.RawMessage `json:"hydra:member"`
	View        struct {
		Next string `json:"next"`
	} `json:"view"`
	HydraView struct {
		Next string `json:"hydra:next"`
	} `json:"hydra:view"`
}

// all writes the items of every page as one JSON array, page after page.
func (c *client) all(ctx context.Context, r request, out io.Writer) error {
	separator := "["
	for {
		var page collection
		if err := c.json(ctx, r, &page); err != nil {
			return err
		}
		if page.Member == nil && page.HydraMember == nil {
			return errors.New("--all needs a collection")
		}
		for _, item := range append(page.Member, page.HydraMember...) {
			if _, err := fmt.Fprintf(out, "%s%s", separator, item); err != nil {
				return err
			}
			separator = ",\n"
		}
		next := page.View.Next + page.HydraView.Next
		if next == "" {
			if separator == "[" {
				separator = "[]"
			} else {
				separator = "]"
			}
			_, err := fmt.Fprintln(out, separator)
			return err
		}
		if next == r.target {
			return errors.New("the API gives the same page again")
		}
		r.target, r.query = next, nil
	}
}

// multipartBody builds an upload from `name=value` fields and `name=path` files.
func multipartBody(fields, files []string) ([]byte, string, error) {
	var body bytes.Buffer
	form := multipart.NewWriter(&body)
	for _, field := range fields {
		name, value, found := strings.Cut(field, "=")
		if !found {
			return nil, "", usageError("--field expects name=value")
		}
		if err := form.WriteField(name, value); err != nil {
			return nil, "", err
		}
	}
	for _, file := range files {
		name, filename, found := strings.Cut(file, "=")
		if !found {
			return nil, "", usageError("--file expects name=path")
		}
		// ponytail: read in memory, stream it if documents of several GB are ever uploaded this way
		content, err := os.ReadFile(filename)
		if err != nil {
			return nil, "", err
		}
		part, err := form.CreateFormFile(name, filepath.Base(filename))
		if err != nil {
			return nil, "", err
		}
		if _, err := part.Write(content); err != nil {
			return nil, "", err
		}
	}
	if err := form.Close(); err != nil {
		return nil, "", err
	}
	return body.Bytes(), form.FormDataContentType(), nil
}

func isJSON(res *http.Response) bool {
	mediaType, _, _ := mime.ParseMediaType(res.Header.Get("Content-Type"))
	return mediaType == "application/json" || strings.HasSuffix(mediaType, "+json")
}

// clean removes control characters: a text of the site must not drive the terminal.
func clean(text string) string {
	return strings.Map(func(r rune) rune {
		if unicode.IsControl(r) && r != '\n' || unicode.Is(unicode.Cf, r) {
			return -1
		}
		return r
	}, text)
}
