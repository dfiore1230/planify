package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"math"
	"net"
	"net/http"
	"net/url"
	"os"
	"sort"
	"strconv"
	"strings"
	"time"
)

const maxSources = 20
const maxPages = 50

type event struct {
	ID          string   `json:"id"`
	Name        string   `json:"name"`
	StartsAt    string   `json:"starts_at"`
	Timezone    string   `json:"timezone"`
	URL         string   `json:"url"`
	City        *string  `json:"city"`
	State       *string  `json:"state"`
	CountryCode *string  `json:"country_code"`
	Latitude    *float64 `json:"latitude"`
	Longitude   *float64 `json:"longitude"`
	Source      string   `json:"source"`
	DistanceKM  *float64 `json:"distance_km,omitempty"`
}

type sourcePage struct {
	Data []event `json:"data"`
	Meta struct {
		Page     int `json:"page"`
		LastPage int `json:"last_page"`
	} `json:"meta"`
}

type directory struct {
	sources []*url.URL
	client  *http.Client
}

func parseSources(raw string) ([]*url.URL, error) {
	if strings.TrimSpace(raw) == "" {
		return nil, nil
	}
	var sources []*url.URL
	seen := map[string]bool{}
	for _, entry := range strings.Split(raw, ",") {
		u, err := url.Parse(strings.TrimSpace(entry))
		if err != nil || u == nil || u.Scheme != "https" || u.Hostname() == "" ||
			u.User != nil || u.RawQuery != "" || u.Fragment != "" || u.Path != "/api/discovery/events" {
			return nil, errors.New("each source must be an HTTPS /api/discovery/events URL without credentials or query")
		}
		if seen[u.String()] {
			return nil, errors.New("duplicate discovery source")
		}
		seen[u.String()] = true
		sources = append(sources, u)
	}
	if len(sources) > maxSources {
		return nil, fmt.Errorf("at most %d sources are supported", maxSources)
	}
	return sources, nil
}

func (d *directory) fetch(ctx context.Context, source *url.URL) ([]event, error) {
	var all []event
	for page := 1; page <= maxPages; page++ {
		u := *source
		u.RawQuery = url.Values{"page": {strconv.Itoa(page)}}.Encode()
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, u.String(), nil)
		if err != nil {
			return nil, err
		}
		req.Header.Set("Accept", "application/json")
		resp, err := d.client.Do(req)
		if err != nil {
			return nil, err
		}
		var payload sourcePage
		if resp.StatusCode != http.StatusOK {
			resp.Body.Close()
			return nil, fmt.Errorf("source returned HTTP %d", resp.StatusCode)
		}
		body, readErr := io.ReadAll(io.LimitReader(resp.Body, (2<<20)+1))
		resp.Body.Close()
		err = json.Unmarshal(body, &payload)
		if readErr != nil || len(body) > 2<<20 || err != nil || payload.Data == nil ||
			payload.Meta.Page != page || payload.Meta.LastPage < page || payload.Meta.LastPage > maxPages || len(payload.Data) > 100 {
			return nil, errors.New("invalid or oversized source response")
		}
		for _, item := range payload.Data {
			link, err := url.Parse(item.URL)
			start, timeErr := time.Parse(time.RFC3339, item.StartsAt)
			if err != nil || link.Scheme != "https" || link.Hostname() == "" || link.User != nil ||
				timeErr != nil || !start.After(time.Now()) || item.ID == "" || item.Name == "" {
				continue
			}
			item.Source = source.Host
			all = append(all, item)
		}
		if payload.Meta.LastPage == page {
			return all, nil
		}
	}
	return nil, errors.New("source exceeded page limit")
}

func distanceKM(lat1, lon1, lat2, lon2 float64) float64 {
	const radius = 6371.0
	radians := math.Pi / 180
	dLat := (lat2 - lat1) * radians
	dLon := (lon2 - lon1) * radians
	a := math.Pow(math.Sin(dLat/2), 2) + math.Cos(lat1*radians)*math.Cos(lat2*radians)*math.Pow(math.Sin(dLon/2), 2)
	return radius * 2 * math.Atan2(math.Sqrt(a), math.Sqrt(math.Max(0, 1-a)))
}

func (d *directory) serveEvents(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}
	query := r.URL.Query()
	city := strings.ToLower(strings.TrimSpace(query.Get("city")))
	if len(city) > 100 {
		http.Error(w, "city is too long", http.StatusBadRequest)
		return
	}
	var lat, lon, radius float64
	hasLocation := query.Has("lat") || query.Has("lon")
	if hasLocation {
		var err1, err2, err3 error
		lat, err1 = strconv.ParseFloat(query.Get("lat"), 64)
		lon, err2 = strconv.ParseFloat(query.Get("lon"), 64)
		radius = 50
		if query.Has("radius_km") {
			radius, err3 = strconv.ParseFloat(query.Get("radius_km"), 64)
		}
		if err1 != nil || err2 != nil || err3 != nil || math.IsNaN(lat) || math.IsNaN(lon) || math.IsNaN(radius) ||
			lat < -90 || lat > 90 || lon < -180 || lon > 180 || radius <= 0 || radius > 500 {
			http.Error(w, "invalid location or radius", http.StatusBadRequest)
			return
		}
	} else if query.Has("radius_km") {
		http.Error(w, "radius requires latitude and longitude", http.StatusBadRequest)
		return
	}

	type result struct {
		events []event
		err    error
	}
	results := make(chan result, len(d.sources))
	ctx, cancel := context.WithTimeout(r.Context(), 15*time.Second)
	defer cancel()
	for _, source := range d.sources {
		go func(source *url.URL) {
			events, err := d.fetch(ctx, source)
			results <- result{events, err}
		}(source)
	}
	events := make([]event, 0)
	unavailable := 0
	for range d.sources {
		result := <-results
		if result.err != nil {
			unavailable++
			log.Printf("discovery source failed: %v", result.err)
			continue
		}
		for _, item := range result.events {
			if city != "" && (item.City == nil || !strings.Contains(strings.ToLower(*item.City), city)) {
				continue
			}
			if hasLocation {
				if item.Latitude == nil || item.Longitude == nil || *item.Latitude < -90 || *item.Latitude > 90 ||
					*item.Longitude < -180 || *item.Longitude > 180 {
					continue
				}
				distance := distanceKM(lat, lon, *item.Latitude, *item.Longitude)
				if distance > radius {
					continue
				}
				item.DistanceKM = &distance
			}
			events = append(events, item)
		}
	}
	sort.Slice(events, func(i, j int) bool {
		if hasLocation && *events[i].DistanceKM != *events[j].DistanceKM {
			return *events[i].DistanceKM < *events[j].DistanceKM
		}
		first, _ := time.Parse(time.RFC3339, events[i].StartsAt)
		second, _ := time.Parse(time.RFC3339, events[j].StartsAt)
		return first.Before(second)
	})
	truncated := len(events) > 100
	if truncated {
		events = events[:100]
	}
	w.Header().Set("Content-Type", "application/json")
	w.Header().Set("Cache-Control", "no-store")
	if err := json.NewEncoder(w).Encode(map[string]any{
		"data": events,
		"meta": map[string]any{"sources": len(d.sources), "unavailable_sources": unavailable, "truncated": truncated},
	}); err != nil {
		log.Printf("failed to write discovery response: %v", err)
	}
}

func main() {
	sources, err := parseSources(os.Getenv("DIRECTORY_SOURCES"))
	if err != nil {
		log.Fatal(err)
	}
	port := os.Getenv("PORT")
	if port == "" {
		port = "8080"
	}
	d := &directory{sources: sources, client: &http.Client{
		Timeout: 10 * time.Second,
		CheckRedirect: func(*http.Request, []*http.Request) error {
			return http.ErrUseLastResponse
		},
	}}
	mux := http.NewServeMux()
	sem := make(chan struct{}, 8)
	mux.HandleFunc("/events", func(w http.ResponseWriter, r *http.Request) {
		select {
		case sem <- struct{}{}:
			defer func() { <-sem }()
			d.serveEvents(w, r)
		default:
			http.Error(w, "directory busy, please retry", http.StatusServiceUnavailable)
		}
	})
	mux.HandleFunc("/health", func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusNoContent)
	})
	server := &http.Server{
		Addr: net.JoinHostPort("", port), Handler: mux,
		ReadHeaderTimeout: 5 * time.Second, ReadTimeout: 10 * time.Second, WriteTimeout: 20 * time.Second,
	}
	log.Fatal(server.ListenAndServe())
}
