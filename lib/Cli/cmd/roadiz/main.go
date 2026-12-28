// Command roadiz drives Roadiz sites through their administration API.
package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"os/signal"
	"runtime/debug"
	"strings"
	"text/tabwriter"

	"golang.org/x/term"
)

var version = "dev" // set by the release build

const usage = `Drive Roadiz sites through their administration API.

Usage:
  roadiz auth login <url>               Log in with your browser, one profile per site
  roadiz auth list                      Known sites
  roadiz auth status                    Current user, roles and token
  roadiz auth logout --profile <name>   Revoke and forget the token
  roadiz operations [text]              Operations of the site, from its OpenAPI document
  roadiz describe <method> <path>       Parameters and schemas of an operation
  roadiz get <path> [key=value…]        Read: roadiz get nodes itemsPerPage=5 'order[title]=asc'
  roadiz post|put|patch|delete <path>   Write
  roadiz version

<path> is relative to /api/admin/: nodes/12. key=value pairs go to the query string.

Sites:
  --profile <name>      Site to use (or ROADIZ_PROFILE). Optional to read when there is only one,
                        always required to write
  ROADIZ_URL and ROADIZ_TOKEN replace the profiles, for CI jobs

auth login:
  --write               Ask for a token able to write: tokens are read-only by default
  --no-admin            Ask for a token without administration rights (users, settings…)
  --expires <days>      Lifetime of the token
  --with-token          Read an existing token from the standard input

auth logout:
  --force               Forget the token even when the site cannot revoke it

get:
  --all                 Every page of a collection, as one JSON array

Writes:
  --data <json>         Body, @file to read a file, - for the standard input
  --file <name=path>    Upload a file (multipart), --field <name=value> for its other fields
  --dry-run             Check and report the changes, write nothing (allowed to read-only tokens)
  --if-match <etag>     Refuse to write when the item changed since this ETag

Output:
  --include             Wrap the answer: {"status": 200, "etag": "…", "body": …}
  --output <file>       Write the answer to a new file (exports, archives)

Exit codes: 0 success, 1 refused by the site, 2 wrong usage or failure.
`

// usageError is a mistake of the caller, found before any request.
type usageError string

func (e usageError) Error() string { return string(e) }

type streams struct {
	in       io.Reader
	out, err io.Writer
	pretty   bool
}

type list []string

func (l *list) String() string     { return strings.Join(*l, " ") }
func (l *list) Set(v string) error { *l = append(*l, v); return nil }

type options struct {
	args                                                   []string
	profile, data, ifMatch, output                         string
	fields, files                                          list
	write, noAdmin, withToken, force, all, dryRun, include bool
	expires                                                int
}

func main() {
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt)
	defer stop()

	s := streams{os.Stdin, os.Stdout, os.Stderr, term.IsTerminal(int(os.Stdout.Fd()))}
	err := run(ctx, os.Args[1:], s)
	if err == nil {
		return
	}
	fmt.Fprintln(os.Stderr, "roadiz:", clean(err.Error()))
	var refused *apiError
	if errors.As(err, &refused) {
		os.Exit(1)
	}
	os.Exit(2)
}

// flagsOf lists the flags of each command: one given to the wrong command is an error, never ignored.
var flagsOf = map[string]string{
	"auth login":  "profile write no-admin expires with-token",
	"auth logout": "profile force",
	"auth status": "profile",
	"auth list":   "",
	"operations":  "profile",
	"describe":    "profile",
	"get":         "profile all include output",
	"post":        "profile data file field dry-run if-match include output",
	"put":         "profile data file field dry-run if-match include output",
	"patch":       "profile data dry-run if-match include output",
	"delete":      "profile data dry-run if-match include output",
	"version":     "",
}

func run(ctx context.Context, args []string, s streams) error {
	if len(args) == 0 || args[0] == "help" || args[0] == "--help" || args[0] == "-h" {
		_, err := io.WriteString(s.out, usage)
		return err
	}
	command, args := args[0], args[1:]
	if command == "auth" {
		if len(args) == 0 {
			return usageError("usage: roadiz auth login|list|status|logout")
		}
		command, args = "auth "+args[0], args[1:]
	}
	if command == "--version" {
		command = "version"
	}
	allowed, found := flagsOf[command]
	if !found {
		return usageError(fmt.Sprintf("unknown command %q, see `roadiz help`", command))
	}
	opts, err := parseOptions(allowed, args)
	if errors.Is(err, flag.ErrHelp) {
		_, err := io.WriteString(s.out, usage)
		return err
	}
	if err != nil {
		return usageError(command + ": " + err.Error())
	}

	switch command {
	case "version":
		if info, ok := debug.ReadBuildInfo(); ok && version == "dev" && info.Main.Version != "" {
			version = info.Main.Version // go install
		}
		_, err := fmt.Fprintln(s.out, "roadiz", version)
		return err
	case "auth login":
		return login(ctx, opts, s)
	case "auth logout":
		return logout(ctx, opts, s)
	case "auth list":
		return listProfiles(s)
	case "auth status":
		return call(ctx, http.MethodGet, options{profile: opts.profile, args: []string{"me"}}, s)
	case "operations":
		return listOperations(ctx, opts, s)
	case "describe":
		return describe(ctx, opts, s)
	}
	return call(ctx, strings.ToUpper(command), opts, s)
}

// parseOptions accepts flags before and after the arguments, unlike the flag package alone.
func parseOptions(allowed string, args []string) (options, error) {
	opts := options{}
	all := flag.NewFlagSet("", flag.ContinueOnError)
	all.StringVar(&opts.profile, "profile", "", "")
	all.StringVar(&opts.data, "data", "", "")
	all.StringVar(&opts.ifMatch, "if-match", "", "")
	all.StringVar(&opts.output, "output", "", "")
	all.Var(&opts.fields, "field", "")
	all.Var(&opts.files, "file", "")
	all.BoolVar(&opts.write, "write", false, "")
	all.BoolVar(&opts.noAdmin, "no-admin", false, "")
	all.BoolVar(&opts.withToken, "with-token", false, "")
	all.BoolVar(&opts.force, "force", false, "")
	all.BoolVar(&opts.all, "all", false, "")
	all.BoolVar(&opts.dryRun, "dry-run", false, "")
	all.BoolVar(&opts.include, "include", false, "")
	all.IntVar(&opts.expires, "expires", 0, "")

	flags := flag.NewFlagSet("", flag.ContinueOnError)
	flags.SetOutput(io.Discard)
	for name := range strings.FieldsSeq(allowed) {
		flags.Var(all.Lookup(name).Value, name, "")
	}
	for {
		if err := flags.Parse(args); err != nil {
			return opts, err
		}
		if flags.NArg() == 0 {
			return opts, nil
		}
		opts.args, args = append(opts.args, flags.Arg(0)), flags.Args()[1:]
	}
}

func call(ctx context.Context, method string, opts options, s streams) error {
	if len(opts.args) == 0 {
		return usageError(fmt.Sprintf("usage: roadiz %s <path> [key=value…]", strings.ToLower(method)))
	}
	r := request{method: method, target: opts.args[0], query: url.Values{}, ifMatch: opts.ifMatch}
	for _, pair := range opts.args[1:] {
		key, value, found := strings.Cut(pair, "=")
		if !found {
			return usageError(fmt.Sprintf("unexpected argument %q: query parameters are key=value", pair))
		}
		r.query.Add(key, value)
	}
	if opts.dryRun {
		r.query.Set("dryRun", "1")
	}
	if opts.all && (opts.include || opts.output != "") {
		return usageError("--all goes without --include nor --output")
	}
	if err := r.setBody(opts, s.in); err != nil {
		return err
	}
	_, p, err := resolveProfile(opts.profile, method != http.MethodGet)
	if err != nil {
		return err
	}
	c := newClient(p, s.err)
	if opts.all {
		return c.all(ctx, r, s.out)
	}
	if opts.output == "" {
		return c.send(ctx, r, opts, s)
	}
	// Opened before the request: a write must not succeed on the site, then fail here. O_EXCL never overwrites a file.
	file, err := os.OpenFile(opts.output, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return err
	}
	s.out, s.pretty = file, false
	if err = errors.Join(c.send(ctx, r, opts, s), file.Close()); err != nil {
		_ = os.Remove(opts.output)
	}
	return err
}

func (c *client) send(ctx context.Context, r request, opts options, s streams) error {
	res, err := c.do(ctx, r)
	if err != nil {
		return err
	}
	defer res.Body.Close()
	return write(res, opts, s)
}

func (r *request) setBody(opts options, in io.Reader) (err error) {
	if len(opts.files)+len(opts.fields) > 0 {
		if opts.data != "" {
			return usageError("--data goes without --file nor --field")
		}
		r.body, r.contentType, err = multipartBody(opts.fields, opts.files)
		return err
	}
	switch path, isFile := strings.CutPrefix(opts.data, "@"); {
	case opts.data == "":
		return nil
	case opts.data == "-":
		r.body, err = io.ReadAll(in)
	case isFile:
		r.body, err = os.ReadFile(path)
	default:
		r.body = []byte(opts.data)
	}
	if err != nil {
		return err
	}
	if !json.Valid(r.body) {
		return usageError("--data is not valid JSON")
	}
	r.contentType = "application/json"
	if r.method == http.MethodPatch {
		r.contentType = "application/merge-patch+json"
	}
	return nil
}

func write(res *http.Response, opts options, s streams) error {
	// A file is saved as is: a downloaded document may be JSON.
	if !opts.include && (opts.output != "" || !isJSON(res)) {
		if s.pretty && res.ContentLength != 0 && !strings.HasPrefix(res.Header.Get("Content-Type"), "text/") {
			return usageError("binary answer: save it with --output <file>")
		}
		_, err := io.Copy(s.out, res.Body)
		return err
	}
	body, err := io.ReadAll(res.Body)
	if err != nil {
		return err
	}
	if opts.include {
		wrapped := map[string]any{"status": res.StatusCode, "etag": res.Header.Get("ETag"), "body": nil}
		if isJSON(res) && len(body) > 0 {
			wrapped["body"] = json.RawMessage(body)
		} else if len(body) > 0 {
			wrapped["body"] = string(body)
		}
		if body, err = json.Marshal(wrapped); err != nil {
			return err
		}
	}
	return printJSON(s.out, body, s.pretty)
}

func printJSON(out io.Writer, content []byte, pretty bool) error {
	if pretty {
		var indented bytes.Buffer
		if err := json.Indent(&indented, content, "", "  "); err != nil {
			return err
		}
		content = indented.Bytes()
	}
	_, err := fmt.Fprintf(out, "%s\n", content)
	return err
}

func listProfiles(s streams) error {
	all, err := loadProfiles()
	if err != nil {
		return err
	}
	table := tabwriter.NewWriter(s.out, 0, 0, 2, ' ', 0)
	fmt.Fprintln(table, "PROFILE\tURL\tUSER\tACCESS\tEXPIRES")
	for _, name := range all.names() {
		p := all[name]
		fmt.Fprintf(table, "%s\t%s\t%s\t%s\t%s\n", name, p.URL, clean(p.User), p.access(), clean(p.ExpiresAt))
	}
	return table.Flush()
}
