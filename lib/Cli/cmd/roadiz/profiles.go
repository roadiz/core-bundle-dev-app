package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"maps"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"

	"github.com/zalando/go-keyring"
)

const keyringService = "roadiz-cli"

var profileName = regexp.MustCompile(`^[a-z0-9][a-z0-9._-]{0,63}$`)

// profile is one site. The token lives in the system keyring, or in this file (0600) when there is none.
type profile struct {
	URL       string `json:"url"`
	User      string `json:"user,omitempty"`
	TokenID   int    `json:"tokenId,omitempty"`
	ReadOnly  bool   `json:"readOnly"`
	ExpiresAt string `json:"expiresAt,omitempty"`
	Token     string `json:"token,omitempty"`
}

type profiles map[string]profile

func profilesPath() (string, error) {
	dir, err := os.UserConfigDir()
	if err != nil {
		return "", err
	}
	return filepath.Join(dir, "roadiz", "profiles.json"), nil
}

func loadProfiles() (profiles, error) {
	path, err := profilesPath()
	if err != nil {
		return nil, err
	}
	content, err := os.ReadFile(path)
	if errors.Is(err, fs.ErrNotExist) {
		return profiles{}, nil
	}
	if err != nil {
		return nil, err
	}
	all := profiles{}
	if err := json.Unmarshal(content, &all); err != nil {
		return nil, fmt.Errorf("invalid file %s: %w", path, err)
	}
	return all, nil
}

func (all profiles) save() error {
	path, err := profilesPath()
	if err != nil {
		return err
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	content, err := json.MarshalIndent(all, "", "  ")
	if err != nil {
		return err
	}
	// Written aside then renamed: permissions apply even when the file already exists.
	tmp, err := os.CreateTemp(filepath.Dir(path), "profiles-*") // 0600
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	_, err = tmp.Write(content)
	if err := errors.Join(err, tmp.Close()); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), path)
}

func (all profiles) names() []string {
	return slices.Sorted(maps.Keys(all))
}

// store saves the profile and tells whether its token went to the system keyring.
func (all profiles) store(name string, p profile) (inKeyring bool, err error) {
	former, formerErr := keyring.Get(keyringService, name)
	if keyring.Set(keyringService, name, p.Token) == nil {
		inKeyring, p.Token = true, ""
	} else {
		// A token left by an earlier login must not outlive this one.
		_ = keyring.Delete(keyringService, name)
	}
	all[name] = p
	if err := all.save(); err != nil {
		// The file still describes the former profile: give it its token back.
		if formerErr == nil {
			_ = keyring.Set(keyringService, name, former)
		} else {
			_ = keyring.Delete(keyringService, name)
		}
		return false, err
	}
	return inKeyring, nil
}

func (all profiles) forget(name string) error {
	if all[name].Token == "" {
		if err := keyring.Delete(keyringService, name); err != nil && !errors.Is(err, keyring.ErrNotFound) {
			return fmt.Errorf("token of %q not removed from the system keyring: %w", name, err)
		}
	}
	delete(all, name)
	return all.save()
}

func (p profile) withToken(name string) (profile, error) {
	if p.Token != "" {
		return p, nil
	}
	token, err := keyring.Get(keyringService, name)
	if err != nil {
		return p, fmt.Errorf("token of %q not found in the system keyring (%w): run `roadiz auth login %s --profile %s`", name, err, p.URL, name)
	}
	p.Token = token
	return p, nil
}

// resolveProfile picks the site of a request. A write never guesses it: with several sites at hand, the wrong one is
// a command away.
func resolveProfile(name string, write bool) (string, profile, error) {
	siteURL, token := os.Getenv("ROADIZ_URL"), os.Getenv("ROADIZ_TOKEN")
	if name == "" && (siteURL != "" || token != "") {
		if siteURL == "" || token == "" {
			return "", profile{}, usageError("ROADIZ_URL and ROADIZ_TOKEN go together")
		}
		siteURL, err := normalizeURL(siteURL)
		return "environment", profile{URL: siteURL, Token: token}, err
	}
	all, err := loadProfiles()
	if err != nil {
		return "", profile{}, err
	}
	if name == "" {
		name = os.Getenv("ROADIZ_PROFILE")
	}
	known := strings.Join(all.names(), ", ")
	switch {
	case len(all) == 0:
		return "", profile{}, usageError("not logged in: run `roadiz auth login <url>`")
	case name == "" && write:
		return "", profile{}, usageError("a write needs an explicit --profile (" + known + ")")
	case name == "" && len(all) > 1:
		return "", profile{}, usageError("several profiles, choose one with --profile: " + known)
	case name == "":
		name = known
	}
	p, found := all[name]
	if !found {
		return "", profile{}, usageError(fmt.Sprintf("unknown profile %q, known profiles: %s", name, known))
	}
	p, err = p.withToken(name)
	return name, p, err
}

// normalizeURL keeps the origin of a site, and refuses to send a token in clear except to this computer.
func normalizeURL(site string) (string, error) {
	if !strings.Contains(site, "://") {
		site = "https://" + site
	}
	u, err := url.Parse(site)
	if err != nil || u.Hostname() == "" || u.User != nil {
		return "", usageError(fmt.Sprintf("invalid URL %q", site))
	}
	local := u.Hostname() == "localhost" || u.Hostname() == "127.0.0.1" || u.Hostname() == "::1"
	if u.Scheme != "https" && !(u.Scheme == "http" && local) {
		return "", usageError(fmt.Sprintf("%q must use https", site))
	}
	return u.Scheme + "://" + u.Host, nil
}
