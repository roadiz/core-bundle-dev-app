package main

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/http/httptest"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/zalando/go-keyring"
)

// sandbox isolates the profiles and the keyring of the computer running the tests.
func sandbox(t *testing.T) {
	t.Helper()
	dir := t.TempDir()
	for _, name := range []string{"HOME", "XDG_CONFIG_HOME", "AppData"} {
		t.Setenv(name, dir)
	}
	for _, name := range []string{"ROADIZ_URL", "ROADIZ_TOKEN", "ROADIZ_PROFILE"} {
		t.Setenv(name, "")
	}
	keyring.MockInit()
}

func roadiz(t *testing.T, stdin string, args ...string) (string, error) {
	t.Helper()
	var out bytes.Buffer
	err := run(context.Background(), args, streams{in: strings.NewReader(stdin), out: &out, err: io.Discard})
	return out.String(), err
}

func site(t *testing.T, handlers map[string]http.HandlerFunc) *httptest.Server {
	t.Helper()
	mux := http.NewServeMux()
	mux.HandleFunc("GET /api/admin/me", func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer rzp_test" {
			problem(w, http.StatusUnauthorized, "Unauthorized")
			return
		}
		answer(w, `{"username":"jane","token":{"id":7,"readOnly":true,"expiresAt":"2027-01-01T00:00:00+00:00"}}`)
	})
	for pattern, handler := range handlers {
		mux.HandleFunc(pattern, handler)
	}
	server := httptest.NewServer(mux)
	t.Cleanup(server.Close)
	return server
}

func answer(w http.ResponseWriter, body string) {
	w.Header().Set("Content-Type", "application/ld+json; charset=utf-8")
	_, _ = io.WriteString(w, body)
}

func problem(w http.ResponseWriter, status int, detail string) {
	w.Header().Set("Content-Type", "application/problem+json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(map[string]any{"detail": detail, "violations": []map[string]string{{"propertyPath": "title", "message": "Too short"}}})
}

func environment(t *testing.T, server *httptest.Server) {
	t.Helper()
	sandbox(t)
	t.Setenv("ROADIZ_URL", server.URL)
	t.Setenv("ROADIZ_TOKEN", "rzp_test")
}

func TestBrowserLoginStoresTheTokenInTheKeyring(t *testing.T) {
	sandbox(t)
	var asked url.Values
	revoked := false
	server := site(t, map[string]http.HandlerFunc{
		"POST /api/cli/token/exchange": func(w http.ResponseWriter, r *http.Request) {
			var body map[string]string
			_ = json.NewDecoder(r.Body).Decode(&body)
			challenge := sha256.Sum256([]byte(body["code_verifier"]))
			if body["code"] != "abc" || body["redirect_uri"] != asked.Get("redirect_uri") ||
				base64.RawURLEncoding.EncodeToString(challenge[:]) != asked.Get("code_challenge") || r.Header.Get("Authorization") != "" {
				problem(w, http.StatusBadRequest, "Invalid code.")
				return
			}
			w.Header().Set("Content-Type", "application/json")
			w.WriteHeader(http.StatusCreated)
			_, _ = io.WriteString(w, `{"token":"rzp_test","id":7}`)
		},
		"DELETE /api/admin/me/tokens/7": func(w http.ResponseWriter, _ *http.Request) {
			revoked = true
			w.WriteHeader(http.StatusNoContent)
		},
	})
	open := openBrowser
	t.Cleanup(func() { openBrowser = open })
	openBrowser = func(address string) {
		u, _ := url.Parse(address)
		asked = u.Query()
		// Another page calls the port first: ignored.
		for _, query := range []string{"?code=evil&state=wrong", "?code=abc&state=" + url.QueryEscape(asked.Get("state"))} {
			res, err := http.Get(asked.Get("redirect_uri") + query)
			if err != nil {
				t.Error(err)
				return
			}
			res.Body.Close()
		}
	}

	if out, err := roadiz(t, "", "auth", "login", server.URL+"/rz-admin", "--profile", "local"); err != nil || !strings.Contains(out, "jane") {
		t.Fatalf("login: %q, %v", out, err)
	}
	if asked.Get("read_only") != "1" {
		t.Error("a login must be read-only by default")
	}
	path, _ := profilesPath()
	content, err := os.ReadFile(path)
	if err != nil || bytes.Contains(content, []byte("rzp_test")) {
		t.Errorf("the token must only be in the keyring: %s, %v", content, err)
	}
	if out, err := roadiz(t, "", "get", "me"); err != nil || !strings.Contains(out, "jane") {
		t.Errorf("get: %q, %v", out, err)
	}
	if _, err := roadiz(t, "", "auth", "logout", "--profile", "local"); err != nil || !revoked {
		t.Errorf("logout must revoke the token: %v", err)
	}
	if _, err := keyring.Get(keyringService, "local"); !errors.Is(err, keyring.ErrNotFound) {
		t.Errorf("token still in the keyring: %v", err)
	}
}

func TestTokenWhichCannotBeStoredIsRevoked(t *testing.T) {
	sandbox(t)
	revoked := false
	server := site(t, map[string]http.HandlerFunc{
		"POST /api/cli/token/exchange": func(w http.ResponseWriter, _ *http.Request) {
			// The configuration directory becomes unusable while the browser is open.
			path, _ := profilesPath()
			_ = os.WriteFile(filepath.Dir(path), nil, 0o600)
			answer(w, `{"token":"rzp_test","id":7}`)
		},
		"DELETE /api/admin/me/tokens/7": func(w http.ResponseWriter, _ *http.Request) {
			revoked = true
			w.WriteHeader(http.StatusNoContent)
		},
	})
	open := openBrowser
	t.Cleanup(func() { openBrowser = open })
	openBrowser = func(address string) {
		u, _ := url.Parse(address)
		if res, err := http.Get(u.Query().Get("redirect_uri") + "?code=abc&state=" + url.QueryEscape(u.Query().Get("state"))); err == nil {
			res.Body.Close()
		}
	}
	if _, err := roadiz(t, "", "auth", "login", server.URL, "--profile", "local"); err == nil || !revoked {
		t.Errorf("revoked: %t, %v", revoked, err)
	}
}

func TestFailedStoreKeepsTheFormerToken(t *testing.T) {
	sandbox(t)
	path, _ := profilesPath()
	if err := os.MkdirAll(path, 0o700); err != nil { // a directory cannot be replaced by the file
		t.Fatal(err)
	}
	for _, former := range []string{"", "rzp_old"} {
		if former != "" {
			_ = keyring.Set(keyringService, "local", former)
		}
		if _, err := (profiles{}).store("local", profile{Token: "rzp_new"}); err == nil {
			t.Fatal("the profiles must not be saved")
		}
		if token, _ := keyring.Get(keyringService, "local"); token != former {
			t.Errorf("token in the keyring: %q, expected %q", token, former)
		}
	}
}

func TestTokenIsStoredInAPrivateFileWithoutKeyring(t *testing.T) {
	sandbox(t)
	keyring.MockInitWithError(errors.New("no keyring"))
	server := site(t, nil)
	if _, err := roadiz(t, "rzp_test\n", "auth", "login", server.URL, "--profile", "local", "--with-token"); err != nil {
		t.Fatal(err)
	}
	path, _ := profilesPath()
	if info, err := os.Stat(path); err != nil || info.Mode().Perm() != 0o600 {
		t.Errorf("unexpected permissions: %v, %v", info, err)
	}
	if _, err := roadiz(t, "", "get", "me"); err != nil {
		t.Error(err)
	}
}

func TestLoginAgainRevokesThePreviousToken(t *testing.T) {
	sandbox(t)
	revoked := ""
	server := site(t, map[string]http.HandlerFunc{
		"DELETE /api/admin/me/tokens/6": func(w http.ResponseWriter, r *http.Request) {
			revoked = r.Header.Get("Authorization")
			w.WriteHeader(http.StatusNoContent)
		},
	})
	if _, err := (profiles{}).store("local", profile{URL: server.URL, TokenID: 6, Token: "rzp_old"}); err != nil {
		t.Fatal(err)
	}
	for range 2 { // the second login brings the same token: kept
		if _, err := roadiz(t, "rzp_test", "auth", "login", server.URL, "--profile", "local", "--with-token"); err != nil {
			t.Fatal(err)
		}
	}
	if token, _ := keyring.Get(keyringService, "local"); revoked != "Bearer rzp_old" || token != "rzp_test" {
		t.Errorf("revoked %q, kept %q", revoked, token)
	}
}

func TestProfileIsNeverGuessedForAWrite(t *testing.T) {
	sandbox(t)
	if err := (profiles{"one": {URL: "https://one.test", Token: "a"}}).save(); err != nil {
		t.Fatal(err)
	}
	if name, _, err := resolveProfile("", false); err != nil || name != "one" {
		t.Errorf("the only profile is used to read: %q, %v", name, err)
	}
	if _, _, err := resolveProfile("", true); err == nil {
		t.Error("a write needs an explicit profile")
	}
	if name, _, err := resolveProfile("one", true); err != nil || name != "one" {
		t.Errorf("explicit profile: %q, %v", name, err)
	}
	if err := (profiles{"one": {Token: "a"}, "two": {Token: "b"}}).save(); err != nil {
		t.Fatal(err)
	}
	if _, _, err := resolveProfile("", false); err == nil {
		t.Error("two profiles: one must be chosen")
	}
	t.Setenv("ROADIZ_TOKEN", "alone")
	if _, _, err := resolveProfile("", false); err == nil {
		t.Error("a token without its site must be refused")
	}
}

func TestTokenIsNeverSentElsewhere(t *testing.T) {
	c := newClient(profile{URL: "https://site.test", Token: "secret"}, io.Discard)
	for _, target := range []string{"https://evil.test/api/admin/me", "//evil.test/api/admin/me", "/rz-admin", "../../rz-admin", "/api/admin/../../x", "/api/%2e%2e/x"} {
		if address, err := c.endpoint(target, nil); err == nil {
			t.Errorf("%s accepted as %s", target, address)
		}
	}
	address, err := c.endpoint("nodes?page=2", url.Values{"order[title]": {"asc"}})
	if err != nil || address != "https://site.test/api/admin/nodes?order%5Btitle%5D=asc&page=2" {
		t.Errorf("%s, %v", address, err)
	}
	for _, address := range []string{"http://site.test", "ftp://site.test", "https://user:pass@site.test", ""} {
		if _, err := normalizeURL(address); err == nil {
			t.Errorf("%q accepted", address)
		}
	}
}

func TestRedirectIsNotFollowed(t *testing.T) {
	elsewhere := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { t.Error("redirect followed") }))
	defer elsewhere.Close()
	environment(t, site(t, map[string]http.HandlerFunc{
		"GET /api/admin/nodes": func(w http.ResponseWriter, r *http.Request) { http.Redirect(w, r, elsewhere.URL, http.StatusFound) },
	}))
	if _, err := roadiz(t, "", "get", "nodes"); err == nil {
		t.Error("a redirect is not a success")
	}
}

func TestAllFollowsPagesAndWaitsWhenLimited(t *testing.T) {
	limited := false
	environment(t, site(t, map[string]http.HandlerFunc{
		"GET /api/admin/nodes": func(w http.ResponseWriter, r *http.Request) {
			if r.URL.Query().Get("page") != "2" {
				answer(w, `{"hydra:member":[{"id":1},{"id":2}],"hydra:view":{"hydra:next":"/api/admin/nodes?page=2"}}`)
				return
			}
			if !limited {
				limited = true
				w.Header().Set("Retry-After", "0")
				problem(w, http.StatusTooManyRequests, "Slow down")
				return
			}
			answer(w, `{"hydra:member":[{"id":3}],"hydra:view":{}}`)
		},
		"GET /api/admin/tags": func(w http.ResponseWriter, _ *http.Request) { answer(w, `{"hydra:member":[]}`) },
	}))
	for target, expected := range map[string]int{"nodes": 3, "tags": 0} {
		out, err := roadiz(t, "", "get", target, "--all")
		var items []map[string]int
		if err != nil || json.Unmarshal([]byte(out), &items) != nil || len(items) != expected {
			t.Errorf("%s: %q, %v", target, out, err)
		}
	}
	if _, err := roadiz(t, "", "get", "me", "--all"); err == nil {
		t.Error("--all on an item must fail")
	}
}

func TestWrite(t *testing.T) {
	environment(t, site(t, map[string]http.HandlerFunc{
		"PATCH /api/admin/nodes/12": func(w http.ResponseWriter, r *http.Request) {
			body, _ := io.ReadAll(r.Body)
			if r.Header.Get("If-Match") != `"v1"` {
				problem(w, http.StatusPreconditionFailed, "Changed\x1b[2J")
				return
			}
			w.Header().Set("ETag", `"v2"`)
			answer(w, `{"sent":`+string(body)+`,"type":"`+r.Header.Get("Content-Type")+`","dryRun":"`+r.URL.Query().Get("dryRun")+`"}`)
		},
		"POST /api/admin/documents": func(w http.ResponseWriter, r *http.Request) {
			file, header, err := r.FormFile("file")
			if err != nil {
				problem(w, http.StatusBadRequest, err.Error())
				return
			}
			content, _ := io.ReadAll(file)
			answer(w, `{"name":"`+header.Filename+`","content":"`+string(content)+`","folder":"`+r.FormValue("folder")+`"}`)
		},
	}))
	out, err := roadiz(t, `{"title":"Hi"}`, "patch", "nodes/12", "--data", "-", "--if-match", `"v1"`, "--dry-run", "--include")
	if err != nil || strings.TrimSpace(out) != `{"body":{"sent":{"title":"Hi"},"type":"application/merge-patch+json","dryRun":"1"},"etag":"\"v2\"","status":200}` {
		t.Errorf("%q, %v", out, err)
	}
	_, err = roadiz(t, "", "patch", "nodes/12", "--data", "{}")
	var refused *apiError
	if !errors.As(err, &refused) || refused.Status != http.StatusPreconditionFailed || !strings.Contains(err.Error(), "title: Too short") {
		t.Errorf("unexpected error: %v", err)
	}
	if strings.Contains(clean(err.Error()), "\x1b") {
		t.Error("an answer must not drive the terminal")
	}
	if _, err = roadiz(t, "", "patch", "nodes/12", "--data", "{"); err == nil {
		t.Error("invalid JSON must not be sent")
	}
	if _, err = roadiz(t, "", "get", "nodes/12", "--dry-run"); err == nil {
		t.Error("a flag given to the wrong command must be refused")
	}

	path := filepath.Join(t.TempDir(), "photo.txt")
	if err := os.WriteFile(path, []byte("pixels"), 0o600); err != nil {
		t.Fatal(err)
	}
	out, err = roadiz(t, "", "post", "documents", "--file", "file="+path, "--field", "folder=3")
	if err != nil || strings.TrimSpace(out) != `{"name":"photo.txt","content":"pixels","folder":"3"}` {
		t.Errorf("%q, %v", out, err)
	}
	if _, err = roadiz(t, "", "post", "documents", "--output", path); err == nil || errors.As(err, &refused) {
		t.Errorf("an existing file must stop the command before the request: %v", err)
	}
	saved := filepath.Join(t.TempDir(), "me.json")
	if _, err = roadiz(t, "", "get", "me", "--output", saved); err != nil {
		t.Error(err)
	}
	if content, _ := os.ReadFile(saved); !bytes.HasSuffix(content, []byte("}}")) {
		t.Errorf("a file must be saved as is: %q", content)
	}
	missing := filepath.Join(t.TempDir(), "missing.json")
	if _, err = roadiz(t, "", "get", "unknown", "--output", missing); err == nil {
		t.Error("unknown path must fail")
	}
	if _, err = os.Stat(missing); err == nil {
		t.Error("a refused request must not leave a file")
	}
}

func TestOperations(t *testing.T) {
	environment(t, site(t, map[string]http.HandlerFunc{
		"GET /api/admin/docs.jsonopenapi": func(w http.ResponseWriter, _ *http.Request) {
			answer(w, `{"paths":{"/api/admin/nodes/{id}":{"parameters":[],"patch":{"summary":"Edits a node","schema":{"$ref":"#/components/schemas/Node"}},"get":{"summary":"Reads a node"}}},
				"components":{"schemas":{"Node":{"children":{"$ref":"#/components/schemas/Node"},"tag":{"$ref":"#\/components\/schemas\/Tag"}},"Tag":{},"Other":{}}}}`)
		},
	}))
	if out, err := roadiz(t, "", "operations", "edits"); err != nil || strings.Join(strings.Fields(out), " ") != "PATCH nodes/{id} Edits a node" {
		t.Errorf("%q, %v", out, err)
	}
	out, err := roadiz(t, "", "describe", "PATCH", "nodes/12")
	var described struct {
		Path    string
		Schemas map[string]any
	}
	if err != nil || json.Unmarshal([]byte(out), &described) != nil || described.Path != "/api/admin/nodes/{id}" || len(described.Schemas) != 2 {
		t.Errorf("%q, %v", out, err)
	}
	if _, err := roadiz(t, "", "describe", "delete", "nodes/12"); err == nil {
		t.Error("unknown operation must fail")
	}
}
