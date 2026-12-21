package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"testing"
)

func TestParseSources(t *testing.T) {
	for _, invalid := range []string{
		"http://example.org/api/discovery/events",
		"https://user:pass@example.org/api/discovery/events",
		"https://example.org/api/discovery/events?anything=1",
		"https://example.org/other",
	} {
		if _, err := parseSources(invalid); err == nil {
			t.Errorf("accepted invalid source %q", invalid)
		}
	}
	if _, err := parseSources("https://example.org/api/discovery/events"); err != nil {
		t.Fatal(err)
	}
}

func TestDiscoveryLocationAndPartialFailure(t *testing.T) {
	source := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/api/discovery/events" {
			http.NotFound(w, r)
			return
		}
		if r.URL.Query().Get("page") != "1" {
			t.Errorf("unexpected source page %s", r.URL)
		}
		w.Header().Set("Content-Type", "application/json")
		fmt.Fprint(w, `{"data":[{"id":"a","name":"Near","starts_at":"2099-01-01T10:00:00Z","url":"https://events.example/near","city":"New York","latitude":40.71,"longitude":-74.0},{"id":"b","name":"Far","starts_at":"2099-01-01T10:00:00Z","url":"https://events.example/far","city":"Boston","latitude":42.36,"longitude":-71.06},{"id":"c","name":"Unsafe","starts_at":"2099-01-01T10:00:00Z","url":"javascript:alert(1)"}],"meta":{"page":1,"last_page":1}}`)
	}))
	defer source.Close()
	u, _ := url.Parse(source.URL + "/api/discovery/events")
	bad := *u
	bad.Path = "/missing"
	d := &directory{sources: []*url.URL{u, &bad}, client: source.Client()}
	recorder := httptest.NewRecorder()
	d.serveEvents(recorder, httptest.NewRequest(http.MethodGet, "/events?lat=40.71&lon=-74&radius_km=30", nil))
	var response struct {
		Data []event `json:"data"`
		Meta struct {
			Unavailable int `json:"unavailable_sources"`
		} `json:"meta"`
	}
	if recorder.Code != http.StatusOK || json.Unmarshal(recorder.Body.Bytes(), &response) != nil {
		t.Fatalf("unexpected response: %d %s", recorder.Code, recorder.Body.String())
	}
	if len(response.Data) != 1 || response.Data[0].Name != "Near" || response.Meta.Unavailable != 1 {
		t.Fatalf("unexpected results: %+v", response)
	}
	if recorder.Header().Get("Cache-Control") != "no-store" {
		t.Fatal("location response should not be cached")
	}
}

func TestManualCityAndInvalidLocation(t *testing.T) {
	d := &directory{}
	for _, target := range []string{"/events?lat=NaN&lon=2", "/events?lat=1", "/events?radius_km=10", "/events?city=" + strings.Repeat("x", 101)} {
		recorder := httptest.NewRecorder()
		d.serveEvents(recorder, httptest.NewRequest(http.MethodGet, target, nil))
		if recorder.Code != http.StatusBadRequest {
			t.Errorf("%s returned %d", target, recorder.Code)
		}
	}
}

func TestPaginationFailureAndWithdrawal(t *testing.T) {
	published := true
	failSecondPage := false
	source := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if !published {
			fmt.Fprint(w, `{"data":[],"meta":{"page":1,"last_page":1}}`)
			return
		}
		if r.URL.Query().Get("page") == "2" {
			if failSecondPage {
				fmt.Fprint(w, `{"data":[]} trailing`)
			} else {
				fmt.Fprint(w, `{"data":[],"meta":{"page":2,"last_page":2}}`)
			}
			return
		}
		fmt.Fprint(w, `{"data":[{"id":"a","name":"Event","starts_at":"2099-01-01T10:00:00Z","url":"https://events.example/event","city":"York"}],"meta":{"page":1,"last_page":2}}`)
	}))
	defer source.Close()
	u, _ := url.Parse(source.URL + "/api/discovery/events")
	d := &directory{sources: []*url.URL{u}, client: source.Client()}
	check := func(wantName bool, wantUnavailable bool) {
		t.Helper()
		w := httptest.NewRecorder()
		d.serveEvents(w, httptest.NewRequest(http.MethodGet, "/events?city=york", nil))
		if strings.Contains(w.Body.String(), `"name":"Event"`) != wantName ||
			strings.Contains(w.Body.String(), `"unavailable_sources":1`) != wantUnavailable {
			t.Fatalf("unexpected result: %s", w.Body.String())
		}
	}
	check(true, false)
	failSecondPage = true
	check(false, true)
	published = false
	check(false, false)
}
