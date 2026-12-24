package main

import (
	"crypto"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"html/template"
	"io"
	"log"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"

	"golang.org/x/crypto/bcrypt"
)

const sessionLifetime = 30 * time.Minute

type session struct {
	csrf    string
	expires time.Time
}

type portal struct {
	username string
	hash     []byte
	key      *rsa.PrivateKey
	dataDir  string
	mu       sync.Mutex
	sessions map[string]session
	attempts []time.Time
}

type claims struct {
	Version      int    `json:"version"`
	Installation string `json:"installation"`
	LicenseID    string `json:"license_id"`
	RoleID       int64  `json:"role_id"`
	Plan         string `json:"plan"`
	IssuedAt     int64  `json:"issued_at"`
	ExpiresAt    *int64 `json:"expires_at"`
}

var licenseIDPattern = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$`)

func randomToken(n int) (string, error) {
	b := make([]byte, n)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return base64.RawURLEncoding.EncodeToString(b), nil
}

func newLicenseID() (string, error) {
	b := make([]byte, 16)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	b[6] = (b[6] & 0x0f) | 0x40
	b[8] = (b[8] & 0x3f) | 0x80
	s := hex.EncodeToString(b)
	return s[:8] + "-" + s[8:12] + "-" + s[12:16] + "-" + s[16:20] + "-" + s[20:], nil
}

func issue(key *rsa.PrivateKey, installation, role, expiry string, now time.Time) (string, claims, error) {
	installation = strings.TrimSpace(installation)
	id, err := strconv.ParseInt(role, 10, 64)
	if installation == "" || len(installation) > 255 || err != nil || id < 1 {
		return "", claims{}, errors.New("Enter an installation ID and a positive numeric organization ID.")
	}
	var expires *int64
	if expiry != "" {
		day, err := time.Parse("2006-01-02", expiry)
		if err != nil || day.Year() > 9999 {
			return "", claims{}, errors.New("Enter a valid last day in YYYY-MM-DD format.")
		}
		end := day.AddDate(0, 0, 1).Unix()
		if end <= now.Unix() || end > 253402300799 {
			return "", claims{}, errors.New("The last day must not be in the past or beyond the supported range.")
		}
		expires = &end
	}
	licenseID, err := newLicenseID()
	if err != nil {
		return "", claims{}, err
	}
	payload := claims{1, installation, licenseID, id, "management", now.Unix(), expires}
	data, err := json.Marshal(payload)
	if err != nil {
		return "", claims{}, err
	}
	encoded := base64.RawURLEncoding.EncodeToString(data)
	digest := sha256.Sum256([]byte(encoded))
	signature, err := rsa.SignPKCS1v15(rand.Reader, key, crypto.SHA256, digest[:])
	if err != nil {
		return "", claims{}, err
	}
	return encoded + "." + base64.RawURLEncoding.EncodeToString(signature), payload, nil
}

func (p *portal) currentSession(r *http.Request) (session, bool) {
	cookie, err := r.Cookie("planify_license_session")
	if err != nil {
		return session{}, false
	}
	p.mu.Lock()
	defer p.mu.Unlock()
	s, ok := p.sessions[cookie.Value]
	if !ok || !time.Now().Before(s.expires) {
		delete(p.sessions, cookie.Value)
		return session{}, false
	}
	return s, true
}

func (p *portal) loginAllowed(now time.Time) bool {
	p.mu.Lock()
	defer p.mu.Unlock()
	var recent []time.Time
	for _, attempt := range p.attempts {
		if now.Sub(attempt) < time.Minute {
			recent = append(recent, attempt)
		}
	}
	p.attempts = recent
	if len(recent) >= 5 {
		return false
	}
	p.attempts = append(p.attempts, now)
	return true
}

var page = template.Must(template.New("page").Parse(`<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Planify license administration</title></head><body>
<main><h1>Planify license administration</h1>
{{if .Error}}<p role="alert">{{.Error}}</p>{{end}}
{{if not .LoggedIn}}
<form method="post" action="/login">
<p><label>Username <input name="username" autocomplete="username" required></label></p>
<p><label>Password <input type="password" name="password" autocomplete="current-password" required></label></p>
<button>Sign in</button></form>
{{else}}
<p>Licenses grant management features and cannot be revoked centrally. An installation administrator can remove an imported license locally. Confirm the installation, organization and term.</p>
{{if .Token}}<p>License {{.ID}} created. Copy it or <a href="/download?id={{.ID}}">download it</a> for import in Planify.</p>
<textarea rows="8" cols="80" readonly aria-label="Signed license">{{.Token}}</textarea>{{end}}
<form method="post" action="/issue">
<input type="hidden" name="csrf" value="{{.CSRF}}">
<p><label>Installation ID <input name="installation" maxlength="255" required></label></p>
<p><label>Organization ID <input name="role" inputmode="numeric" pattern="[0-9]+" required></label></p>
<p><label>Last valid UTC date (blank for perpetual) <input name="expiry" type="date"></label></p>
<p><label><input type="checkbox" name="confirm" value="yes" required> I confirmed these details.</label></p>
<button>Create license</button></form>
<h2>Issued licenses</h2><ul>{{range .IDs}}<li><a href="/download?id={{.}}">{{.}}</a></li>{{else}}<li>None yet.</li>{{end}}</ul>
<form method="post" action="/logout"><input type="hidden" name="csrf" value="{{.CSRF}}"><button>Sign out</button></form>
{{end}}</main></body></html>`))

type pageData struct {
	LoggedIn bool
	CSRF     string
	Error    string
	Token    string
	ID       string
	IDs      []string
}

func (p *portal) render(w http.ResponseWriter, data pageData) {
	if data.LoggedIn {
		entries, err := os.ReadDir(p.dataDir)
		if err != nil {
			log.Printf("read license history: %v", err)
			http.Error(w, "License history is unavailable.", http.StatusInternalServerError)
			return
		}
		for i := len(entries) - 1; i >= 0; i-- {
			name := entries[i].Name()
			id := strings.TrimSuffix(name, ".license")
			if !entries[i].IsDir() && name == id+".license" && licenseIDPattern.MatchString(id) {
				data.IDs = append(data.IDs, id)
			}
		}
	}
	if err := page.Execute(w, data); err != nil {
		log.Printf("render portal: %v", err)
	}
}

func (p *portal) handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/" || r.Method != http.MethodGet {
			http.NotFound(w, r)
			return
		}
		s, ok := p.currentSession(r)
		data := pageData{LoggedIn: ok, CSRF: s.csrf}
		if id := r.URL.Query().Get("issued"); ok && id != "" {
			if !licenseIDPattern.MatchString(id) {
				http.NotFound(w, r)
				return
			}
			token, err := os.ReadFile(filepath.Join(p.dataDir, id+".license"))
			if err != nil {
				log.Printf("read license %s: %v", id, err)
				http.Error(w, "License is unavailable.", http.StatusInternalServerError)
				return
			}
			data.ID, data.Token = id, strings.TrimSpace(string(token))
		}
		p.render(w, data)
	})
	mux.HandleFunc("/login", func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPost {
			http.Error(w, "Method not allowed", http.StatusMethodNotAllowed)
			return
		}
		if !p.loginAllowed(time.Now()) {
			http.Error(w, "Too many sign-in attempts. Try again in a minute.", http.StatusTooManyRequests)
			return
		}
		if err := r.ParseForm(); err != nil {
			http.Error(w, "Invalid form", http.StatusBadRequest)
			return
		}
		err := bcrypt.CompareHashAndPassword(p.hash, []byte(r.FormValue("password")))
		if r.FormValue("username") != p.username || err != nil {
			w.WriteHeader(http.StatusUnauthorized)
			p.render(w, pageData{Error: "Invalid username or password."})
			return
		}
		id, err := randomToken(32)
		if err != nil {
			http.Error(w, "Unable to start session.", http.StatusInternalServerError)
			return
		}
		csrf, err := randomToken(32)
		if err != nil {
			http.Error(w, "Unable to start session.", http.StatusInternalServerError)
			return
		}
		p.mu.Lock()
		now := time.Now()
		for id, s := range p.sessions {
			if !now.Before(s.expires) {
				delete(p.sessions, id)
			}
		}
		if len(p.sessions) >= 100 {
			p.mu.Unlock()
			http.Error(w, "Too many sessions.", http.StatusServiceUnavailable)
			return
		}
		p.sessions[id] = session{csrf: csrf, expires: now.Add(sessionLifetime)}
		p.mu.Unlock()
		http.SetCookie(w, &http.Cookie{Name: "planify_license_session", Value: id, Path: "/", Secure: true, HttpOnly: true, SameSite: http.SameSiteStrictMode, MaxAge: int(sessionLifetime.Seconds())})
		http.Redirect(w, r, "/", http.StatusSeeOther)
	})
	protected := func(fn func(http.ResponseWriter, *http.Request, session)) http.HandlerFunc {
		return func(w http.ResponseWriter, r *http.Request) {
			s, ok := p.currentSession(r)
			if !ok {
				http.Error(w, "Sign in required.", http.StatusUnauthorized)
				return
			}
			if r.Method == http.MethodPost {
				if err := r.ParseForm(); err != nil || r.FormValue("csrf") != s.csrf {
					http.Error(w, "Invalid form.", http.StatusForbidden)
					return
				}
			}
			fn(w, r, s)
		}
	}
	mux.HandleFunc("/issue", protected(func(w http.ResponseWriter, r *http.Request, s session) {
		if r.Method != http.MethodPost {
			http.Error(w, "Method not allowed", http.StatusMethodNotAllowed)
			return
		}
		if r.FormValue("confirm") != "yes" {
			http.Error(w, "Confirmation required.", http.StatusBadRequest)
			return
		}
		token, payload, err := issue(p.key, r.FormValue("installation"), r.FormValue("role"), r.FormValue("expiry"), time.Now())
		if err != nil {
			w.WriteHeader(http.StatusBadRequest)
			p.render(w, pageData{LoggedIn: true, CSRF: s.csrf, Error: err.Error()})
			return
		}
		path := filepath.Join(p.dataDir, payload.LicenseID+".license")
		file, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0600)
		if err == nil {
			_, err = io.WriteString(file, token+"\n")
			if err == nil {
				err = file.Sync()
			}
			if closeErr := file.Close(); err == nil {
				err = closeErr
			}
			if err != nil {
				if removeErr := os.Remove(path); removeErr != nil {
					log.Printf("remove incomplete license %s: %v", payload.LicenseID, removeErr)
				}
			}
		}
		if err != nil {
			log.Printf("store license %s: %v", payload.LicenseID, err)
			http.Error(w, "License could not be saved; contact the administrator.", http.StatusInternalServerError)
			return
		}
		log.Printf("issued license %s for installation %q organization %d", payload.LicenseID, payload.Installation, payload.RoleID)
		http.Redirect(w, r, "/?issued="+payload.LicenseID, http.StatusSeeOther)
	}))
	mux.HandleFunc("/download", protected(func(w http.ResponseWriter, r *http.Request, _ session) {
		id := r.URL.Query().Get("id")
		if r.Method != http.MethodGet || !licenseIDPattern.MatchString(id) {
			http.NotFound(w, r)
			return
		}
		data, err := os.ReadFile(filepath.Join(p.dataDir, id+".license"))
		if err != nil {
			if os.IsNotExist(err) {
				http.NotFound(w, r)
			} else {
				log.Printf("read license %s: %v", id, err)
				http.Error(w, "License is unavailable.", http.StatusInternalServerError)
			}
			return
		}
		w.Header().Set("Content-Type", "application/octet-stream")
		w.Header().Set("Content-Disposition", `attachment; filename="`+id+`.license"`)
		if _, err := w.Write(data); err != nil {
			log.Printf("download license: %v", err)
		}
	}))
	mux.HandleFunc("/logout", protected(func(w http.ResponseWriter, r *http.Request, _ session) {
		if r.Method != http.MethodPost {
			http.Error(w, "Method not allowed", http.StatusMethodNotAllowed)
			return
		}
		cookie, _ := r.Cookie("planify_license_session")
		p.mu.Lock()
		delete(p.sessions, cookie.Value)
		p.mu.Unlock()
		http.SetCookie(w, &http.Cookie{Name: "planify_license_session", Path: "/", Secure: true, HttpOnly: true, SameSite: http.SameSiteStrictMode, MaxAge: -1})
		http.Redirect(w, r, "/", http.StatusSeeOther)
	}))
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Cache-Control", "no-store")
		w.Header().Set("Content-Security-Policy", "default-src 'none'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'")
		w.Header().Set("X-Content-Type-Options", "nosniff")
		w.Header().Set("Referrer-Policy", "no-referrer")
		r.Body = http.MaxBytesReader(w, r.Body, 8192)
		mux.ServeHTTP(w, r)
	})
}

func main() {
	if len(os.Args) == 2 && os.Args[1] == "hash-password" {
		password, err := io.ReadAll(io.LimitReader(os.Stdin, 1024))
		password = []byte(strings.TrimSuffix(string(password), "\n"))
		if err != nil || len(password) < 14 || len(password) > 72 {
			log.Fatal("Password must contain 14 to 72 bytes.")
		}
		hash, err := bcrypt.GenerateFromPassword(password, 12)
		if err != nil {
			log.Fatal(err)
		}
		fmt.Println(string(hash))
		return
	}
	username := os.Getenv("LICENSE_ADMIN_USERNAME")
	hash, err := os.ReadFile(os.Getenv("LICENSE_ADMIN_HASH_FILE"))
	if err != nil || username == "" {
		log.Fatal("LICENSE_ADMIN_USERNAME and a readable LICENSE_ADMIN_HASH_FILE are required")
	}
	hash = []byte(strings.TrimSpace(string(hash)))
	cost, err := bcrypt.Cost(hash)
	if err != nil || cost < 12 {
		log.Fatal("Administrator password hash must be bcrypt with cost at least 12")
	}
	keyPEM, err := os.ReadFile(os.Getenv("LICENSE_PRIVATE_KEY_FILE"))
	if err != nil {
		log.Fatal("LICENSE_PRIVATE_KEY_FILE must be readable")
	}
	block, _ := pem.Decode(keyPEM)
	if block == nil {
		log.Fatal("Invalid private key PEM")
	}
	var key *rsa.PrivateKey
	if parsed, err := x509.ParsePKCS8PrivateKey(block.Bytes); err == nil {
		key, _ = parsed.(*rsa.PrivateKey)
	} else {
		key, _ = x509.ParsePKCS1PrivateKey(block.Bytes)
	}
	if key == nil || key.N.BitLen() < 2048 || key.Validate() != nil {
		log.Fatal("An unencrypted RSA private key of at least 2048 bits is required")
	}
	dataDir := os.Getenv("LICENSE_DATA_DIR")
	info, err := os.Stat(dataDir)
	if err != nil || !info.IsDir() {
		log.Fatal("LICENSE_DATA_DIR must be an existing writable directory")
	}
	port := os.Getenv("PORT")
	if port == "" {
		port = "8081"
	}
	p := &portal{username: username, hash: hash, key: key, dataDir: dataDir, sessions: make(map[string]session)}
	server := &http.Server{Addr: net.JoinHostPort("", port), Handler: p.handler(),
		ReadHeaderTimeout: 5 * time.Second, ReadTimeout: 10 * time.Second, WriteTimeout: 20 * time.Second}
	log.Fatal(server.ListenAndServe())
}
