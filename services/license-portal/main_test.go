package main

import (
	"crypto"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"encoding/pem"
	"io"
	"net/http"
	"net/http/httptest"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"golang.org/x/crypto/bcrypt"
)

func TestIssueCompatibleClaimsAndSignature(t *testing.T) {
	key, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		t.Fatal(err)
	}
	now := time.Date(2026, 12, 22, 12, 0, 0, 0, time.UTC)
	token, payload, err := issue(key, " installation ", "42", "2026-12-22", now)
	if err != nil {
		t.Fatal(err)
	}
	parts := strings.Split(token, ".")
	data, err := base64.RawURLEncoding.DecodeString(parts[0])
	if err != nil {
		t.Fatal(err)
	}
	var decoded claims
	if err := json.Unmarshal(data, &decoded); err != nil {
		t.Fatal(err)
	}
	wantExpiry := time.Date(2026, 12, 23, 0, 0, 0, 0, time.UTC).Unix()
	if decoded.Installation != "installation" || decoded.RoleID != 42 || decoded.Plan != "management" ||
		decoded.ExpiresAt == nil || *decoded.ExpiresAt != wantExpiry || !licenseIDPattern.MatchString(payload.LicenseID) {
		t.Fatalf("unexpected claims: %+v", decoded)
	}
	sig, err := base64.RawURLEncoding.DecodeString(parts[1])
	if err != nil {
		t.Fatal(err)
	}
	digest := sha256.Sum256([]byte(parts[0]))
	if err := rsa.VerifyPKCS1v15(&key.PublicKey, crypto.SHA256, digest[:], sig); err != nil {
		t.Fatal(err)
	}
	if php, err := exec.LookPath("php"); err == nil {
		public, err := x509.MarshalPKIXPublicKey(&key.PublicKey)
		if err != nil {
			t.Fatal(err)
		}
		publicFile := filepath.Join(t.TempDir(), "public.pem")
		if err := os.WriteFile(publicFile, pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: public}), 0600); err != nil {
			t.Fatal(err)
		}
		script := `$p=explode('.',stream_get_contents(STDIN)); $s=base64_decode(strtr($p[1],'-_','+/')); exit(openssl_verify($p[0],$s,file_get_contents($argv[1]),OPENSSL_ALGO_SHA256)===1?0:1);`
		command := exec.Command(php, "-r", script, publicFile)
		command.Stdin = strings.NewReader(token)
		if output, err := command.CombinedOutput(); err != nil {
			t.Fatalf("PHP OpenSSL rejected the license: %v: %s", err, output)
		}
	}
	for _, invalid := range []struct{ installation, role, expiry string }{
		{"", "1", ""}, {"site", "0", ""}, {"site", "1", "2026-12-21"}, {"site", "1", "9999-12-31"},
	} {
		if _, _, err := issue(key, invalid.installation, invalid.role, invalid.expiry, now); err == nil {
			t.Errorf("accepted invalid request: %+v", invalid)
		}
	}
}

func TestPortalLoginIssueAndDownload(t *testing.T) {
	key, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		t.Fatal(err)
	}

	hash, err := bcrypt.GenerateFromPassword([]byte("correct horse battery"), bcrypt.MinCost)
	if err != nil {
		t.Fatal(err)
	}
	p := &portal{username: "admin", hash: hash, key: key, dataDir: t.TempDir(), sessions: make(map[string]session)}
	handler := p.handler()
	request := func(method, path string, form url.Values, cookie *http.Cookie) *httptest.ResponseRecorder {
		t.Helper()
		r := httptest.NewRequest(method, path, strings.NewReader(form.Encode()))
		r.Header.Set("Content-Type", "application/x-www-form-urlencoded")
		if cookie != nil {
			r.AddCookie(cookie)
		}
		w := httptest.NewRecorder()
		handler.ServeHTTP(w, r)
		return w
	}
	if got := request("POST", "/issue", nil, nil).Code; got != http.StatusUnauthorized {
		t.Fatalf("unauthenticated issuance returned %d", got)
	}
	w := request("POST", "/login", url.Values{"username": {"admin"}, "password": {"wrong"}}, nil)
	if w.Code != http.StatusUnauthorized {
		t.Fatalf("invalid credentials returned %d", w.Code)
	}
	w = request("POST", "/login", url.Values{"username": {"admin"}, "password": {"correct horse battery"}}, nil)
	if w.Code != http.StatusSeeOther || len(w.Result().Cookies()) != 1 {
		t.Fatalf("login failed: %d %s", w.Code, w.Body.String())
	}
	cookie := w.Result().Cookies()[0]
	if !cookie.Secure || !cookie.HttpOnly || cookie.SameSite != http.SameSiteStrictMode {
		t.Fatal("session cookie lacks expected security attributes")
	}
	form := url.Values{"installation": {"site"}, "role": {"42"}, "confirm": {"yes"}}
	if got := request("POST", "/issue", form, cookie).Code; got != http.StatusForbidden {
		t.Fatalf("missing CSRF token returned %d", got)
	}
	form.Set("csrf", p.sessions[cookie.Value].csrf)
	w = request("POST", "/issue", form, cookie)
	if w.Code != http.StatusSeeOther {
		t.Fatalf("issue failed: %d %s", w.Code, w.Body.String())
	}
	entries, err := os.ReadDir(p.dataDir)
	if err != nil || len(entries) != 1 {
		t.Fatalf("issued license was not saved: %v %v", entries, err)
	}
	id := strings.TrimSuffix(entries[0].Name(), ".license")
	w = request("GET", "/?issued="+id, nil, cookie)
	if w.Code != http.StatusOK || !strings.Contains(w.Body.String(), "created") {
		t.Fatal("issued license confirmation is unavailable")
	}
	saved, err := os.ReadFile(filepath.Join(p.dataDir, entries[0].Name()))
	if err != nil {
		t.Fatal(err)
	}
	w = request("GET", "/download?id="+id, nil, cookie)
	body, _ := io.ReadAll(w.Result().Body)
	if w.Code != http.StatusOK || string(body) != string(saved) {
		t.Fatalf("download failed: %d", w.Code)
	}
	w = request("POST", "/logout", url.Values{"csrf": {form.Get("csrf")}}, cookie)
	if w.Code != http.StatusSeeOther || request("GET", "/download?id="+id, nil, cookie).Code != http.StatusUnauthorized {
		t.Fatal("logout did not end session")
	}
}

func TestLoginLimitAndSessionExpiry(t *testing.T) {
	p := &portal{sessions: make(map[string]session)}
	now := time.Now()
	for i := 0; i < 5; i++ {
		if !p.loginAllowed(now) {
			t.Fatal("attempt rejected before the limit")
		}
	}
	if p.loginAllowed(now) || !p.loginAllowed(now.Add(time.Minute)) {
		t.Fatal("login rate limit did not expire")
	}
	p.sessions["expired"] = session{csrf: "token", expires: now.Add(-time.Second)}
	r := httptest.NewRequest(http.MethodGet, "/", nil)
	r.AddCookie(&http.Cookie{Name: "planify_license_session", Value: "expired"})
	if _, ok := p.currentSession(r); ok || len(p.sessions) != 0 {
		t.Fatal("expired session remained valid")
	}
}
