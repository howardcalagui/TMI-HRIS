// HRIS Kiosk launcher — opens the HRIS attendance kiosk (kiosk.php) full screen on a Windows PC.
//
//	HRIS-Kiosk.exe                 open the kiosk full screen (Microsoft Edge, or Chrome)
//	HRIS-Kiosk.exe --setup         HR: open a normal window to register this PC as a kiosk (kiosks.php)
//	                               (holding Shift while opening the program does the same)
//	HRIS-Kiosk.exe --autostart     open the kiosk automatically when this Windows user signs in
//	HRIS-Kiosk.exe --no-autostart  stop opening it automatically
//
// Settings are in kiosk.ini next to the program. The kiosk uses its own browser profile
// (%LOCALAPPDATA%\HRIS-Kiosk), so the kiosk key and the camera permission stay with the kiosk and do not
// mix with anyone's normal browser. Nothing is installed and no HRIS data is stored on this PC.
//
// Build (from this folder, on any OS with Go 1.21+):
//
//	x86_64-w64-mingw32-windres -O coff -o rsrc_windows_amd64.syso app.rc      (icon + version, optional)
//	GOOS=windows GOARCH=amd64 go build -trimpath -ldflags "-H windowsgui -s -w" -o HRIS-Kiosk.exe
package main

import (
	"bufio"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/base64"
	"errors"
	"fmt"
	"net"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

const version = "1.0.0"
const appName = "HRIS Kiosk"
const placeholderURL = "https://YOUR-SERVER/hris-php/kiosk.php"

// ------------------------------------------------------------------------------------------------ settings

type Config struct {
	URL           string
	Browser       string // auto | edge | chrome | full path to a Chromium browser
	KeepOpen      bool
	WaitForServer int
	CertPin       string
	path          string
}

func defaultIni() string {
	return strings.Join([]string{
		"; HRIS Kiosk — settings (edit with Notepad, then open HRIS-Kiosk.exe again)",
		";",
		"; Url: the kiosk page of your HRIS. Examples:",
		";   https://192.168.1.61/hris-php/kiosk.php",
		";   https://58.69.200.6:8443/hris-php/kiosk.php",
		"Url=" + placeholderURL,
		"",
		"; Browser: auto (Microsoft Edge, else Google Chrome) | edge | chrome | the full path of msedge.exe / chrome.exe",
		"Browser=auto",
		"",
		"; KeepOpen: yes = if the kiosk window is closed (Alt+F4), it opens again after 10 seconds",
		";           (a message lets you stop it). no = closing the window ends the kiosk.",
		"KeepOpen=yes",
		"",
		"; WaitForServer: seconds to wait for the HRIS server at start-up (e.g. while the network starts after boot)",
		"WaitForServer=60",
		"",
		"; CertPin: filled in by Kiosk Setup when the server uses its own (self-signed) certificate and HR trusts it.",
		"; Leave empty otherwise. If the server certificate is replaced, empty this line and run Kiosk Setup again.",
		"CertPin=",
		"",
	}, "\r\n")
}

func parseConfig(text, path string) Config {
	c := Config{Browser: "auto", KeepOpen: true, WaitForServer: 60, path: path}
	sc := bufio.NewScanner(strings.NewReader(strings.TrimPrefix(text, "\ufeff")))
	for sc.Scan() {
		line := strings.TrimSpace(sc.Text())
		if line == "" || strings.HasPrefix(line, ";") || strings.HasPrefix(line, "#") || strings.HasPrefix(line, "[") {
			continue
		}
		k, v, ok := strings.Cut(line, "=")
		if !ok {
			continue
		}
		k, v = strings.ToLower(strings.TrimSpace(k)), strings.TrimSpace(v)
		switch k {
		case "url":
			c.URL = v
		case "browser":
			if v != "" {
				c.Browser = v
			}
		case "keepopen":
			c.KeepOpen = !(strings.EqualFold(v, "no") || strings.EqualFold(v, "false") || v == "0")
		case "waitforserver":
			if n, err := strconv.Atoi(v); err == nil && n >= 0 && n <= 600 {
				c.WaitForServer = n
			}
		case "certpin":
			c.CertPin = v
		}
	}
	return c
}

// setIniValue changes one "Key=value" line in kiosk.ini and keeps every other line (comments included).
func setIniValue(path, key, value string) error {
	b, err := os.ReadFile(path)
	if err != nil {
		return err
	}
	lines := strings.Split(strings.ReplaceAll(string(b), "\r\n", "\n"), "\n")
	done := false
	for i, l := range lines {
		k, _, ok := strings.Cut(strings.TrimSpace(l), "=")
		if ok && !strings.HasPrefix(strings.TrimSpace(l), ";") && strings.EqualFold(strings.TrimSpace(k), key) {
			lines[i] = key + "=" + value
			done = true
			break
		}
	}
	if !done {
		lines = append(lines, key+"="+value)
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, []byte(strings.Join(lines, "\r\n")), 0o644); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

// ------------------------------------------------------------------------------------------------ addresses

// kioskURL checks the address and adds app=1 (the page then hides its HR buttons: no address bar in kiosk mode).
func kioskURL(raw string) (*url.URL, error) {
	u, err := url.Parse(strings.TrimSpace(raw))
	if err != nil || (u.Scheme != "https" && u.Scheme != "http") || u.Host == "" {
		return nil, errors.New("Url in kiosk.ini must start with https:// (or http://) and contain the server address.")
	}
	if strings.Contains(u.Host, "YOUR-SERVER") {
		return nil, errors.New("Set Url in kiosk.ini to the kiosk page of your HRIS.")
	}
	p := u.Path
	if !strings.HasSuffix(strings.ToLower(p), ".php") {
		p = strings.TrimRight(p, "/") + "/kiosk.php"
	}
	u.Path = p
	q := u.Query()
	q.Set("app", "1")
	u.RawQuery = q.Encode()
	u.Fragment = ""
	return u, nil
}

// setupURL is the kiosks.php page next to kiosk.php (HR registers the device there).
func setupURL(k *url.URL) string {
	s := *k
	s.Path = strings.TrimSuffix(s.Path, filepath.Base(s.Path)) + "kiosks.php"
	s.RawQuery = ""
	return s.String()
}

func hostPort(u *url.URL) string {
	if u.Port() != "" {
		return u.Host
	}
	if u.Scheme == "https" {
		return net.JoinHostPort(u.Hostname(), "443")
	}
	return net.JoinHostPort(u.Hostname(), "80")
}

func waitForServer(hp string, seconds int) bool {
	deadline := time.Now().Add(time.Duration(seconds) * time.Second)
	for {
		c, err := net.DialTimeout("tcp", hp, 3*time.Second)
		if err == nil {
			c.Close()
			return true
		}
		if time.Now().After(deadline) {
			return false
		}
		time.Sleep(2 * time.Second)
	}
}

// ------------------------------------------------------------------------------------------------ certificate

// spkiPin is the base64 SHA-256 of the certificate's public key (what --ignore-certificate-errors-spki-list expects).
func spkiPin(cert *x509.Certificate) string {
	h := sha256.Sum256(cert.RawSubjectPublicKeyInfo)
	return base64.StdEncoding.EncodeToString(h[:])
}

func fingerprint(cert *x509.Certificate) string {
	h := sha256.Sum256(cert.Raw)
	parts := make([]string, len(h))
	for i, b := range h {
		parts[i] = fmt.Sprintf("%02X", b)
	}
	return strings.Join(parts, ":")
}

type certState struct {
	Trusted bool              // Windows already trusts it: nothing to do
	Cert    *x509.Certificate // the server certificate (when it could be read)
	Err     error
}

// checkCert connects once with normal verification; if Windows does not trust the certificate, it reads the
// certificate without trusting it, so HR can compare the fingerprint and decide.
func checkCert(hp, serverName string) certState {
	d := &net.Dialer{Timeout: 6 * time.Second}
	conn, err := tls.DialWithDialer(d, "tcp", hp, &tls.Config{ServerName: serverName})
	if err == nil {
		conn.Close()
		return certState{Trusted: true}
	}
	verr := err
	// Read only (no data is sent): get the certificate to show its fingerprint.
	conn2, err2 := tls.DialWithDialer(d, "tcp", hp, &tls.Config{ServerName: serverName, InsecureSkipVerify: true}) // #nosec — read-only, to show the fingerprint
	if err2 != nil {
		return certState{Err: err2}
	}
	defer conn2.Close()
	pcs := conn2.ConnectionState().PeerCertificates
	if len(pcs) == 0 {
		return certState{Err: verr}
	}
	return certState{Cert: pcs[0], Err: verr}
}

// ------------------------------------------------------------------------------------------------ browser

type browserKind string

const (
	edge   browserKind = "edge"
	chrome browserKind = "chrome"
)

func browserCandidates(pref string, env func(string) string) []struct {
	Path string
	Kind browserKind
} {
	type c = struct {
		Path string
		Kind browserKind
	}
	pf, pf86, local := env("ProgramFiles"), env("ProgramFiles(x86)"), env("LOCALAPPDATA")
	edges := []c{}
	chromes := []c{}
	for _, base := range []string{pf86, pf, local} {
		if base == "" {
			continue
		}
		edges = append(edges, c{filepath.Join(base, "Microsoft", "Edge", "Application", "msedge.exe"), edge})
		chromes = append(chromes, c{filepath.Join(base, "Google", "Chrome", "Application", "chrome.exe"), chrome})
	}
	switch strings.ToLower(pref) {
	case "edge":
		return edges
	case "chrome":
		return chromes
	case "", "auto":
		return append(edges, chromes...)
	default: // a full path
		k := chrome
		if strings.Contains(strings.ToLower(filepath.Base(pref)), "msedge") {
			k = edge
		}
		return []c{{pref, k}}
	}
}

func findBrowser(pref string, env func(string) string, exists func(string) bool) (string, browserKind) {
	for _, c := range browserCandidates(pref, env) {
		if exists(c.Path) {
			return c.Path, c.Kind
		}
	}
	return "", ""
}

// browserArgs: kiosk = full screen without address bar or tabs; otherwise a normal window (setup).
func browserArgs(kind browserKind, profile, target string, kiosk bool, pin string) []string {
	a := []string{
		"--user-data-dir=" + profile,
		"--no-first-run",
		"--no-default-browser-check",
		"--disable-features=Translate",
		"--disable-session-crashed-bubble",
		"--autoplay-policy=no-user-gesture-required",
	}
	if pin != "" {
		// trusts only this one certificate key, only in the kiosk's own profile
		a = append(a, "--ignore-certificate-errors-spki-list="+pin)
	}
	if kiosk {
		a = append(a, "--noerrdialogs", "--overscroll-history-navigation=0", "--disable-pinch", "--kiosk")
		if kind == edge {
			a = append(a, "--edge-kiosk-type=fullscreen")
		}
	} else {
		a = append(a, "--new-window")
	}
	return append(a, target)
}

// ------------------------------------------------------------------------------------------------ program

type app struct {
	exeDir, dataDir string
	logf            func(format string, v ...any)
}

func (a *app) iniPath() string { return filepath.Join(a.exeDir, "kiosk.ini") }

func main() {
	args := os.Args[1:]
	setup := hasArg(args, "--setup") || shiftHeld()
	exe, _ := os.Executable()
	a := &app{exeDir: filepath.Dir(exe)}
	a.dataDir = filepath.Join(firstNonEmpty(os.Getenv("LOCALAPPDATA"), a.exeDir), "HRIS-Kiosk")
	_ = os.MkdirAll(a.dataDir, 0o700)
	a.logf = openLog(filepath.Join(a.dataDir, "HRIS-Kiosk.log"))
	a.logf("start v%s args=%q setup=%v", version, args, setup)

	switch {
	case hasArg(args, "--version"):
		msgInfo(appName + " " + version)
		return
	case hasArg(args, "--autostart"):
		if err := setAutostart(true, exe); err != nil {
			msgError("Could not turn on start with Windows:\n" + err.Error())
			return
		}
		msgInfo("The kiosk now opens automatically when this Windows user signs in.\n\nTo stop it: run \"Start with Windows - OFF\".")
		return
	case hasArg(args, "--no-autostart"):
		if err := setAutostart(false, exe); err != nil {
			msgError("Could not turn off start with Windows:\n" + err.Error())
			return
		}
		msgInfo("The kiosk no longer opens automatically when Windows starts.")
		return
	}

	if !singleInstance() {
		a.logf("already running")
		if setup {
			msgInfo("The kiosk is open. Close it first (Alt+F4, then Cancel on the message), then run Kiosk Setup again.")
		}
		return
	}

	// settings
	b, err := os.ReadFile(a.iniPath())
	if errors.Is(err, os.ErrNotExist) {
		_ = os.WriteFile(a.iniPath(), []byte(defaultIni()), 0o644)
		msgInfo("Welcome to " + appName + ".\n\nkiosk.ini opens now: set Url to the kiosk page of your HRIS (for example https://192.168.1.61/hris-php/kiosk.php), save it, then open HRIS-Kiosk.exe again.")
		openNotepad(a.iniPath())
		return
	} else if err != nil {
		msgError("Cannot read kiosk.ini:\n" + err.Error())
		return
	}
	cfg := parseConfig(string(b), a.iniPath())
	ku, err := kioskURL(cfg.URL)
	if err != nil {
		msgError(err.Error() + "\n\nkiosk.ini opens now.")
		openNotepad(a.iniPath())
		return
	}

	browser, kind := findBrowser(cfg.Browser, os.Getenv, fileExists)
	if browser == "" {
		msgError("Microsoft Edge or Google Chrome was not found on this PC.\n\nInstall one of them, or set Browser= in kiosk.ini to the full path of msedge.exe or chrome.exe.")
		return
	}
	profile := filepath.Join(a.dataDir, "profile-"+string(kind))
	a.logf("browser=%s kind=%s url=%s", browser, kind, ku.Redacted())

	hp := hostPort(ku)
	reachable := waitForServer(hp, cfg.WaitForServer)
	if !reachable {
		a.logf("server %s not reachable after %ds", hp, cfg.WaitForServer)
	}

	pin := a.certificate(&cfg, ku, reachable, setup)

	if setup {
		target := setupURL(ku)
		cmd := exec.Command(browser, browserArgs(kind, profile, target, false, pin)...)
		if err := cmd.Start(); err != nil {
			msgError("Could not open the browser:\n" + err.Error())
			return
		}
		a.logf("setup window opened: %s", target)
		msgInfo("Kiosk Setup (for HR)\n\n" +
			"1. In the window that opened, sign in and press \"Register and open kiosk\" (Kiosk devices page).\n" +
			"2. When the kiosk page asks for the camera, choose Allow.\n" +
			"3. Close that window.\n\n" +
			"Then open HRIS-Kiosk.exe: the kiosk opens full screen.")
		return
	}

	a.runKiosk(browser, kind, profile, ku.String(), pin, cfg)
}

// certificate decides whether the kiosk profile may trust the server's own certificate (pinned by key).
func (a *app) certificate(cfg *Config, ku *url.URL, reachable, setup bool) string {
	if ku.Scheme != "https" {
		return ""
	}
	if !reachable {
		return cfg.CertPin // cannot check now: keep what HR approved before
	}
	st := checkCert(hostPort(ku), ku.Hostname())
	switch {
	case st.Trusted:
		a.logf("certificate trusted by Windows")
		return ""
	case st.Cert == nil:
		a.logf("certificate check failed: %v", st.Err)
		return cfg.CertPin
	}
	pin := spkiPin(st.Cert)
	if cfg.CertPin != "" {
		// (when Windows already trusts the certificate we returned above; this is the fallback path)
		if cfg.CertPin == pin {
			return pin
		}
		a.logf("certificate changed: pin %s, server %s", cfg.CertPin, pin)
		msgError("The HRIS server's certificate is not the one HR approved for this kiosk.\n\n" +
			"If IT replaced the certificate, empty CertPin= in kiosk.ini and run Kiosk Setup again.\n" +
			"Otherwise tell IT: this network may not be safe.")
		return ""
	}
	if !setup {
		msgInfo("The HRIS server uses its own (self-signed) certificate, which this PC does not trust yet.\n\n" +
			"Ask HR/IT to run Kiosk Setup once on this PC. Until then the browser shows a security warning.")
		return ""
	}
	q := fmt.Sprintf("The HRIS server at %s uses its own certificate, which Windows does not know.\n\n"+
		"Certificate: %s\nValid until: %s\nSHA-256 fingerprint:\n%s\n\n"+
		"Only if IT confirms this fingerprint is your HRIS server: choose Yes to trust it for this kiosk only.",
		ku.Host, st.Cert.Subject.String(), st.Cert.NotAfter.Format("January 2, 2006"), fingerprint(st.Cert))
	if !msgYesNo(q) {
		return ""
	}
	if err := setIniValue(cfg.path, "CertPin", pin); err != nil {
		msgError("Could not save the certificate in kiosk.ini:\n" + err.Error())
		return pin
	}
	cfg.CertPin = pin
	a.logf("certificate pinned: %s", pin)
	// Preferred: let Windows trust this one certificate for this Windows user (Windows asks to confirm and shows
	// the thumbprint). Then the browser needs no special start-up option. If that is declined or fails, the
	// kiosk profile trusts the pinned key only (fallback).
	if err := trustCertForUser(st.Cert.Raw); err != nil {
		a.logf("Windows certificate store not used: %v", err)
		return pin
	}
	if again := checkCert(hostPort(ku), ku.Hostname()); again.Trusted {
		a.logf("certificate now trusted by Windows")
		return ""
	}
	return pin // e.g. the certificate does not name this address: keep the pinned key
}

func (a *app) runKiosk(browser string, kind browserKind, profile, target, pin string, cfg Config) {
	for {
		start := time.Now()
		cmd := exec.Command(browser, browserArgs(kind, profile, target, true, pin)...)
		if err := cmd.Start(); err != nil {
			msgError("Could not open the browser:\n" + err.Error())
			return
		}
		a.logf("kiosk opened (pid %d)", cmd.Process.Pid)
		_ = cmd.Wait()
		ran := time.Since(start)
		a.logf("kiosk window closed after %s", ran.Round(time.Second))
		if ran < 4*time.Second {
			msgError("The kiosk browser closed right away.\n\nIf the Kiosk Setup window is still open, close it first, then open HRIS-Kiosk.exe again.")
			return
		}
		if !cfg.KeepOpen {
			return
		}
		if !askReopen() {
			a.logf("stopped by user")
			return
		}
		waitForServer(hostPort(mustURL(target)), 30)
	}
}

// ------------------------------------------------------------------------------------------------ helpers

func hasArg(args []string, want string) bool {
	for _, a := range args {
		if strings.EqualFold(a, want) || strings.EqualFold(a, "/"+strings.TrimPrefix(want, "--")) {
			return true
		}
	}
	return false
}

func firstNonEmpty(v ...string) string {
	for _, s := range v {
		if s != "" {
			return s
		}
	}
	return ""
}

func fileExists(p string) bool {
	st, err := os.Stat(p)
	return err == nil && !st.IsDir()
}

func mustURL(s string) *url.URL {
	u, _ := url.Parse(s)
	return u
}

// openLog keeps a small log for troubleshooting (restarted when it passes 512 KB). No personal data is written.
func openLog(path string) func(string, ...any) {
	if st, err := os.Stat(path); err == nil && st.Size() > 512*1024 {
		_ = os.Rename(path, path+".old")
	}
	f, err := os.OpenFile(path, os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o600)
	if err != nil {
		return func(string, ...any) {}
	}
	return func(format string, v ...any) {
		fmt.Fprintf(f, "%s  %s\r\n", time.Now().Format("2006-01-02 15:04:05"), fmt.Sprintf(format, v...))
	}
}
