package main

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"os"
	"os/exec"
	"runtime"
	"strconv"
	"strings"
	"time"
)

const loginTimeout = 5 * time.Minute

type issuedToken struct {
	Token     string `json:"token"`
	ID        int    `json:"id"`
	ReadOnly  bool   `json:"readOnly"`
	ExpiresAt string `json:"expiresAt"`
}

type me struct {
	Username string `json:"username"`
	Token    struct {
		ID        int    `json:"id"`
		ReadOnly  bool   `json:"readOnly"`
		ExpiresAt string `json:"expiresAt"`
	} `json:"token"`
}

func login(ctx context.Context, opts options, s streams) error {
	if len(opts.args) != 1 {
		return usageError("usage: roadiz auth login <url> [--profile <name>] [--write]")
	}
	site, err := normalizeURL(opts.args[0])
	if err != nil {
		return err
	}
	name := opts.profile
	if name == "" {
		u, _ := url.Parse(site)
		name = strings.TrimPrefix(u.Hostname(), "www.")
	}
	if !profileName.MatchString(name) {
		return usageError(fmt.Sprintf("invalid profile name %q: lowercase letters, digits, dots, dashes", name))
	}
	all, err := loadProfiles()
	if err != nil {
		return err
	}
	if existing, found := all[name]; found && existing.URL != site {
		return usageError(fmt.Sprintf("profile %q is %s: choose another name with --profile, or log out first", name, existing.URL))
	}

	p, stored := profile{URL: site}, false
	if opts.withToken {
		content, err := io.ReadAll(io.LimitReader(s.in, 4096))
		if err != nil {
			return err
		}
		if p.Token = strings.TrimSpace(string(content)); p.Token == "" {
			return usageError("--with-token reads the token from the standard input")
		}
	} else {
		issued, err := browserLogin(ctx, site, opts, s)
		if err != nil {
			return err
		}
		p.Token, p.TokenID = issued.Token, issued.ID
		// Whatever fails below, a token which is not stored must not stay active.
		defer func() {
			if stored {
				return
			}
			ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 10*time.Second)
			defer cancel()
			if err := p.revoke(ctx, s); err != nil {
				fmt.Fprintf(s.err, "roadiz: token %d not revoked, do it in the back-office: %s\n", issued.ID, clean(err.Error()))
			}
		}()
	}

	var user me
	if err := newClient(p, s.err).json(ctx, request{method: http.MethodGet, target: "me"}, &user); err != nil {
		return err
	}
	p.User, p.TokenID, p.ReadOnly, p.ExpiresAt = user.Username, user.Token.ID, user.Token.ReadOnly, user.Token.ExpiresAt
	// Read again: another login may have ended while the browser was open.
	if all, err = loadProfiles(); err != nil {
		return err
	}
	previous, replaced := all[name]
	if replaced && previous.URL != site {
		return fmt.Errorf("profile %q was just taken by %s: log in again with another name", name, previous.URL)
	}
	if replaced && previous.TokenID != p.TokenID {
		if previous, err = previous.withToken(name); err != nil {
			fmt.Fprintf(s.err, "roadiz: previous token %d not found here, revoke it in the back-office\n", previous.TokenID)
			replaced = false
		}
	} else {
		replaced = false
	}
	inKeyring, err := all.store(name, p)
	if err != nil {
		return err
	}
	stored = true
	if replaced {
		if err := previous.revoke(ctx, s); err != nil {
			fmt.Fprintf(s.err, "roadiz: previous token %d not revoked, do it in the back-office: %s\n", previous.TokenID, clean(err.Error()))
		}
	}
	if !inKeyring {
		fmt.Fprintln(s.err, "roadiz: no system keyring, the token is stored in a file only you can read")
	}
	_, err = fmt.Fprintf(s.out, "Logged in to %s as %s, profile %s (%s)\n", site, clean(p.User), name, p.access())
	return err
}

func (p profile) access() string {
	if p.ReadOnly {
		return "read-only"
	}
	return "read and write"
}

func randomText() string {
	secret := make([]byte, 32)
	_, _ = rand.Read(secret) // never fails since Go 1.24
	return base64.RawURLEncoding.EncodeToString(secret)
}

// browserLogin follows RFC 8252 with PKCE: the password and the second factor only go to the back-office.
func browserLogin(ctx context.Context, site string, opts options, s streams) (issuedToken, error) {
	var issued issuedToken
	ctx, cancel := context.WithTimeout(ctx, loginTimeout)
	defer cancel()

	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		return issued, err
	}
	redirect := fmt.Sprintf("http://%s/callback", listener.Addr())
	verifier, state := randomText(), randomText()
	challenge := sha256.Sum256([]byte(verifier))
	hostname, _ := os.Hostname()
	query := url.Values{
		"response_type":         {"code"},
		"client_name":           {"roadiz CLI " + hostname},
		"redirect_uri":          {redirect},
		"code_challenge":        {base64.RawURLEncoding.EncodeToString(challenge[:])},
		"code_challenge_method": {"S256"},
		"state":                 {state},
	}
	if !opts.write {
		query.Set("read_only", "1")
	}
	if opts.noAdmin {
		query.Set("administration", "0")
	}
	if opts.expires > 0 {
		query.Set("expires_in", strconv.Itoa(opts.expires))
	}

	type answer struct {
		code string
		err  error
	}
	answers := make(chan answer, 1)
	mux := http.NewServeMux()
	mux.HandleFunc("GET /callback", func(w http.ResponseWriter, r *http.Request) {
		got := r.URL.Query()
		// Another page of the browser may call this port: only the expected state ends the login.
		if subtle.ConstantTimeCompare([]byte(got.Get("state")), []byte(state)) != 1 {
			http.Error(w, "Unexpected request.", http.StatusBadRequest)
			return
		}
		result := answer{code: got.Get("code")}
		if result.code == "" {
			result.err = fmt.Errorf("login refused: %s", clean(got.Get("error")))
		}
		w.Header().Set("Content-Type", "text/plain; charset=utf-8")
		fmt.Fprintln(w, "You can close this page and go back to your terminal.")
		select {
		case answers <- result:
		default:
		}
	})
	server := &http.Server{Handler: mux, ReadHeaderTimeout: 10 * time.Second}
	go func() { _ = server.Serve(listener) }()
	defer func() {
		// Lets the browser receive the page above.
		shutdown, cancel := context.WithTimeout(context.Background(), 2*time.Second)
		defer cancel()
		_ = server.Shutdown(shutdown)
	}()

	address := site + "/rz-admin/cli/authorize?" + query.Encode()
	fmt.Fprintf(s.err, "Approve the access in your browser. If it does not open, visit:\n%s\n", address)
	openBrowser(address)

	select {
	case <-ctx.Done():
		if errors.Is(ctx.Err(), context.DeadlineExceeded) {
			return issued, errors.New("no answer from the browser after 5 minutes")
		}
		return issued, ctx.Err()
	case got := <-answers:
		if got.err != nil {
			return issued, got.err
		}
		body, err := json.Marshal(map[string]string{"code": got.code, "code_verifier": verifier, "redirect_uri": redirect})
		if err != nil {
			return issued, err
		}
		err = newClient(profile{URL: site}, s.err).json(ctx, request{
			method: http.MethodPost, target: "/api/cli/token/exchange", body: body, contentType: "application/json",
		}, &issued)
		if err == nil && issued.Token == "" {
			err = errors.New("the site gave no token")
		}
		return issued, err
	}
}

var openBrowser = func(address string) {
	command, args := "xdg-open", []string{address}
	switch runtime.GOOS {
	case "darwin":
		command = "open"
	case "windows":
		command, args = "rundll32", []string{"url.dll,FileProtocolHandler", address}
	}
	cmd := exec.Command(command, args...)
	if cmd.Start() == nil { // the address is printed anyway
		go func() { _ = cmd.Wait() }()
	}
}

// revoke accepts a token already refused by the site.
func (p profile) revoke(ctx context.Context, s streams) error {
	res, err := newClient(p, s.err).do(ctx, request{method: http.MethodDelete, target: "me/tokens/" + strconv.Itoa(p.TokenID)})
	var refused *apiError
	if errors.As(err, &refused) && refused.Status == http.StatusUnauthorized {
		return nil
	}
	if err != nil {
		return err
	}
	return res.Body.Close()
}

// logout revokes the token, then forgets it. A token already refused by the site is only forgotten.
func logout(ctx context.Context, opts options, s streams) error {
	if opts.profile == "" {
		return usageError("usage: roadiz auth logout --profile <name>")
	}
	all, err := loadProfiles()
	if err != nil {
		return err
	}
	p, found := all[opts.profile]
	if !found {
		return usageError(fmt.Sprintf("unknown profile %q", opts.profile))
	}
	if withToken, err := p.withToken(opts.profile); err == nil {
		if err := withToken.revoke(ctx, s); err != nil && !opts.force {
			return fmt.Errorf("token not revoked, still stored (--force to forget it anyway): %w", err)
		}
	}
	if err := all.forget(opts.profile); err != nil {
		return err
	}
	_, err = fmt.Fprintf(s.out, "Logged out of %s\n", p.URL)
	return err
}
