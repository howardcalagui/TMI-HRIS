package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestParseConfig(t *testing.T) {
	c := parseConfig("\ufeff; c\r\nUrl= https://h/hris-php/kiosk.php \r\nBrowser=\r\nKeepOpen=no\r\nWaitForServer=999\r\nCertPin=abc=\r\n", "x")
	if c.URL != "https://h/hris-php/kiosk.php" || c.Browser != "auto" || c.KeepOpen || c.WaitForServer != 60 || c.CertPin != "abc=" {
		t.Fatalf("%+v", c)
	}
	d := parseConfig(defaultIni(), "x")
	if d.URL != placeholderURL || !d.KeepOpen || d.WaitForServer != 60 || d.CertPin != "" {
		t.Fatalf("default %+v", d)
	}
}

func TestSetIniValueKeepsComments(t *testing.T) {
	p := filepath.Join(t.TempDir(), "kiosk.ini")
	os.WriteFile(p, []byte(defaultIni()), 0o644)
	if err := setIniValue(p, "CertPin", "PIN+/="); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(p)
	s := string(b)
	if !strings.Contains(s, "\r\nCertPin=PIN+/=\r\n") || !strings.Contains(s, "; CertPin: filled in") || strings.Count(s, "CertPin=") != 1 {
		t.Fatal(s)
	}
	if parseConfig(s, p).CertPin != "PIN+/=" || parseConfig(s, p).URL != placeholderURL {
		t.Fatal("reparse")
	}
}

func TestURLs(t *testing.T) {
	cases := map[string]string{
		"https://192.168.1.61/hris-php/kiosk.php":  "https://192.168.1.61/hris-php/kiosk.php?app=1",
		"https://58.69.200.6:8443/hris-php/":       "https://58.69.200.6:8443/hris-php/kiosk.php?app=1",
		"https://58.69.200.6:8443/hris-php":        "https://58.69.200.6:8443/hris-php/kiosk.php?app=1",
		"http://localhost/hris/kiosk.php?x=1#frag": "http://localhost/hris/kiosk.php?app=1&x=1",
	}
	for in, want := range cases {
		u, err := kioskURL(in)
		if err != nil || u.String() != want {
			t.Fatalf("%s -> %v %v", in, u, err)
		}
	}
	for _, bad := range []string{"", "ftp://x/kiosk.php", "192.168.1.61/hris-php", placeholderURL} {
		if _, err := kioskURL(bad); err == nil {
			t.Fatalf("accepted %q", bad)
		}
	}
	u, _ := kioskURL("https://58.69.200.6:8443/hris-php/kiosk.php")
	if setupURL(u) != "https://58.69.200.6:8443/hris-php/kiosks.php" || hostPort(u) != "58.69.200.6:8443" {
		t.Fatal(setupURL(u), hostPort(u))
	}
	u2, _ := kioskURL("https://192.168.1.61/hris-php/kiosk.php")
	u3, _ := kioskURL("http://192.168.1.61/hris-php/kiosk.php")
	if hostPort(u2) != "192.168.1.61:443" || hostPort(u3) != "192.168.1.61:80" {
		t.Fatal("ports")
	}
}

func TestFindBrowser(t *testing.T) {
	env := map[string]string{"ProgramFiles": `C:\Program Files`, "ProgramFiles(x86)": `C:\Program Files (x86)`, "LOCALAPPDATA": `C:\Users\k\AppData\Local`}
	get := func(k string) string { return env[k] }
	has := func(set ...string) func(string) bool {
		return func(p string) bool {
			for _, s := range set {
				if strings.Contains(p, s) {
					return true
				}
			}
			return false
		}
	}
	if _, k := findBrowser("auto", get, has("msedge.exe", "chrome.exe")); k != edge {
		t.Fatal("auto should prefer Edge")
	}
	if _, k := findBrowser("auto", get, has("chrome.exe")); k != chrome {
		t.Fatal("auto falls back to Chrome")
	}
	if _, k := findBrowser("chrome", get, has("msedge.exe", "chrome.exe")); k != chrome {
		t.Fatal("chrome pref")
	}
	if p, _ := findBrowser("edge", get, has("chrome.exe")); p != "" {
		t.Fatal("edge missing should fail")
	}
	if p, k := findBrowser(`D:\Apps\msedge.exe`, get, has("Apps")); k != edge || p == "" {
		t.Fatal("custom path")
	}
}

func TestBrowserArgs(t *testing.T) {
	a := strings.Join(browserArgs(edge, `C:\p`, "https://h/k.php?app=1", true, "PIN"), " ")
	for _, want := range []string{"--user-data-dir=C:\\p", "--kiosk", "--edge-kiosk-type=fullscreen", "--ignore-certificate-errors-spki-list=PIN", "--no-first-run"} {
		if !strings.Contains(a, want) {
			t.Fatalf("edge kiosk missing %s: %s", want, a)
		}
	}
	if !strings.HasSuffix(a, "https://h/k.php?app=1") {
		t.Fatal("url last")
	}
	c := strings.Join(browserArgs(chrome, `C:\p`, "https://h/k.php", true, ""), " ")
	if strings.Contains(c, "edge-kiosk") || strings.Contains(c, "spki") || !strings.Contains(c, "--kiosk") {
		t.Fatal(c)
	}
	s := strings.Join(browserArgs(edge, `C:\p`, "https://h/kiosks.php", false, ""), " ")
	if strings.Contains(s, "--kiosk") || !strings.Contains(s, "--new-window") {
		t.Fatal(s)
	}
	for _, x := range browserArgs(edge, `C:\p`, "u", true, "") {
		if strings.Contains(x, "ignore-certificate-errors") && !strings.Contains(x, "spki-list") {
			t.Fatal("must never disable all certificate checks")
		}
	}
}

// Needs the local test server (self-signed certificate on 127.0.0.1:8443); skipped elsewhere.
func TestCertSelfSigned(t *testing.T) {
	if !waitForServer("127.0.0.1:8443", 0) {
		t.Skip("no local https server")
	}
	st := checkCert("127.0.0.1:8443", "127.0.0.1")
	if st.Trusted || st.Cert == nil {
		t.Fatalf("expected untrusted self-signed with cert, got %+v", st)
	}
	if want := os.Getenv("WANT_PIN"); want != "" && spkiPin(st.Cert) != want {
		t.Fatalf("pin %s want %s", spkiPin(st.Cert), want)
	}
	t.Logf("pin=%s fp=%s", spkiPin(st.Cert), fingerprint(st.Cert)[:23])
}
