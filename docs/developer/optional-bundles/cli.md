# Command line (`roadiz`)

`roadiz` drives one or many Roadiz sites through their [administration API](./api-bundle.md), from a terminal, a CI job
or an agent. Each site needs Roadiz 2.8 with the [administration surface enabled](./api-bundle.md#enabling-the-administration-surface).

Download the binary of your system from the
[latest release of Roadiz](https://github.com/roadiz/core-bundle-dev-app/releases/latest) (Linux, macOS and Windows),
check it against `roadiz_checksums.txt`, then put it in your `PATH`:

```shell
curl -LO 'https://github.com/roadiz/core-bundle-dev-app/releases/latest/download/roadiz_linux_amd64'
curl -LO 'https://github.com/roadiz/core-bundle-dev-app/releases/latest/download/roadiz_checksums.txt'
sha256sum --check --ignore-missing roadiz_checksums.txt
install -m 755 roadiz_linux_amd64 ~/.local/bin/roadiz
```

## Log in

```shell
roadiz auth login https://example.com --profile example
```

Your browser opens the back-office, where you approve the access (see [Browser login](./api-bundle.md#browser-login)):
the command line never sees your password. The token is kept in the system keyring, or in a file only you can read when
there is none.

- **Tokens are read-only by default.** Add `--write` to edit content, and `--no-admin` to leave out users, settings and
  other [administration rights](./api-bundle.md#tokens-without-administration).
- Keep two profiles for a production site: `example` to read, `example-write` when you need to edit.
- `--with-token` reads an existing token from the standard input.
- `roadiz auth logout --profile example` revokes the token, then forgets it. Logging in again on a profile revokes its
  previous token.

A CI job sets `ROADIZ_URL` and `ROADIZ_TOKEN` instead, with a token
[created from the console](./api-bundle.md#creating-a-token-from-the-console).

## Find an operation

The command line knows no operation by itself: it reads the OpenAPI document of the site, bundles included.

```shell
roadiz operations translate          # search
roadiz describe post nodes/12/translate   # parameters, body and answers
```

## Read

```shell
roadiz get nodes itemsPerPage=5 'order[nodeName]=asc' 'properties[]=nodeName'
roadiz get tags --all                # every page, as one JSON array
roadiz get nodes/12 --include        # {"status": 200, "etag": "…", "body": …}
```

Answers are JSON, indented in a terminal only. `--output` saves an export or an archive to a new file.

## Write

A write always names its site, with `--profile` or `ROADIZ_PROFILE`, even when you have only one.

```shell
roadiz patch nodes/12 --profile example-write --data '{"visible": false}' --dry-run
roadiz patch nodes/12 --profile example-write --data '{"visible": false}' --if-match '"Xr1zQ0mH2qk5d9tLw3c8aB"'
roadiz post documents --profile example-write --file file=photo.jpg --field folder=3
```

- `--dry-run` runs the checks and reports the changes without writing. Read-only tokens may use it.
- `--if-match` refuses the write (`412`) when the item changed since you read this ETag.
- `--data` takes JSON, `@file` or `-` for the standard input.

When the site limits the rate of requests, the command waits up to one minute, then tries again.

| Exit code | Meaning                                              |
|-----------|------------------------------------------------------|
| `0`       | Success                                              |
| `1`       | Refused by the site: the message is on standard error |
| `2`       | Wrong usage, or the site cannot be reached           |
