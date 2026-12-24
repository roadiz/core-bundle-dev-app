package main

import (
	"context"
	"encoding/json"
	"fmt"
	"maps"
	"net/http"
	"regexp"
	"slices"
	"strings"
	"text/tabwriter"
)

type specification struct {
	Paths      map[string]map[string]json.RawMessage `json:"paths"`
	Components struct {
		Schemas map[string]json.RawMessage `json:"schemas"`
	} `json:"components"`
}

var methods = []string{"get", "post", "put", "patch", "delete"}

func loadSpecification(ctx context.Context, opts options, s streams) (specification, error) {
	var spec specification
	_, p, err := resolveProfile(opts.profile, false)
	if err != nil {
		return spec, err
	}
	err = newClient(p, s.err).json(ctx, request{method: http.MethodGet, target: "docs.jsonopenapi"}, &spec)
	return spec, err
}

func listOperations(ctx context.Context, opts options, s streams) error {
	spec, err := loadSpecification(ctx, opts, s)
	if err != nil {
		return err
	}
	table := tabwriter.NewWriter(s.out, 0, 0, 2, ' ', 0)
	for _, path := range slices.Sorted(maps.Keys(spec.Paths)) {
		for _, method := range methods {
			raw, found := spec.Paths[path][method]
			if !found {
				continue
			}
			var operation struct {
				Summary string `json:"summary"`
			}
			if err := json.Unmarshal(raw, &operation); err != nil {
				return err
			}
			line := strings.ToUpper(method) + "\t" + strings.TrimPrefix(path, apiRoot) + "\t" + operation.Summary
			if matches(line, opts.args) {
				fmt.Fprintln(table, clean(line[:len(method)])+"\t"+clean(strings.TrimPrefix(path, apiRoot))+"\t"+clean(operation.Summary))
			}
		}
	}
	return table.Flush()
}

func matches(line string, words []string) bool {
	line = strings.ToLower(line)
	return !slices.ContainsFunc(words, func(word string) bool { return !strings.Contains(line, strings.ToLower(word)) })
}

// PHP escapes slashes in JSON.
var schemaReference = regexp.MustCompile(`"#\\?/components\\?/schemas\\?/([^"]+)"`)

// describe prints one operation with every schema it needs, and nothing else: the whole document is too long to read.
func describe(ctx context.Context, opts options, s streams) error {
	if len(opts.args) != 2 {
		return usageError("usage: roadiz describe <method> <path>, e.g. roadiz describe patch nodes/{id}")
	}
	method, path := strings.ToLower(opts.args[0]), opts.args[1]
	if !strings.HasPrefix(path, "/") {
		path = apiRoot + path
	}
	spec, err := loadSpecification(ctx, opts, s)
	if err != nil {
		return err
	}
	operation, documented := spec.find(method, path)
	if operation == nil {
		return usageError(fmt.Sprintf("no operation %s %s, see `roadiz operations`", strings.ToUpper(method), path))
	}
	schemas := map[string]json.RawMessage{}
	spec.collect(operation, schemas)
	content, err := json.Marshal(struct {
		Method    string                     `json:"method"`
		Path      string                     `json:"path"`
		Operation json.RawMessage            `json:"operation"`
		Schemas   map[string]json.RawMessage `json:"schemas,omitempty"`
	}{strings.ToUpper(method), documented, operation, schemas})
	if err != nil {
		return err
	}
	return printJSON(s.out, content, s.pretty)
}

// find accepts the documented path (nodes/{id}) or a real one (nodes/12).
func (spec specification) find(method, path string) (json.RawMessage, string) {
	if operation, found := spec.Paths[path][method]; found {
		return operation, path
	}
	parts := strings.Split(path, "/")
	for _, candidate := range slices.Sorted(maps.Keys(spec.Paths)) {
		documented := strings.Split(candidate, "/")
		same := slices.EqualFunc(documented, parts, func(a, b string) bool { return a == b || strings.HasPrefix(a, "{") })
		if operation, found := spec.Paths[candidate][method]; same && found {
			return operation, candidate
		}
	}
	return nil, ""
}

func (spec specification) collect(content json.RawMessage, schemas map[string]json.RawMessage) {
	for _, match := range schemaReference.FindAllSubmatch(content, -1) {
		name := string(match[1])
		schema, found := spec.Components.Schemas[name]
		if _, known := schemas[name]; known || !found {
			continue
		}
		schemas[name] = schema
		spec.collect(schema, schemas)
	}
}
