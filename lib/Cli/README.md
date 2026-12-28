# Roadiz CLI

`roadiz` drives Roadiz sites (2.8 and later) through their administration API, from a terminal, a CI job or an agent.

Binaries for Linux, macOS and Windows are attached to the
[releases of Roadiz](https://github.com/roadiz/core-bundle-dev-app/releases). To build it: `go build ./cmd/roadiz`.

```shell
roadiz auth login https://example.com --profile example
roadiz get nodes itemsPerPage=5
roadiz operations translate
roadiz describe patch nodes/12
```

See the [documentation](https://docs.roadiz.io/developer/optional-bundles/cli) and `roadiz help`.

It handles administrator tokens: keep its dependencies few, and check them with
`go run golang.org/x/vuln/cmd/govulncheck@latest ./...`, also run by the CI and every day.
