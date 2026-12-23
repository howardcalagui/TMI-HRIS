# HRIS Kiosk launcher (HRIS-Kiosk.exe)

Windows program that opens `kiosk.php` full screen (Microsoft Edge kiosk mode, or Chrome) with its own browser
profile, reopens it if it is closed, waits for the server at start-up, can start with Windows, and handles a
self-signed server certificate safely (HR compares the fingerprint; Windows trusts that one certificate for the
kiosk user, or the kiosk profile trusts only its pinned key — never "ignore all certificate errors").
The page is opened as `kiosk.php?app=1`, which hides the HR buttons (there is no address bar to come back).

User guide: `HOW TO USE.txt` in the HRIS-Kiosk folder (delivered separately as HRIS-Kiosk.zip).

## Build (Linux, macOS or Windows with Go 1.21+; no other modules)

```
x86_64-w64-mingw32-windres --preprocessor=cpp -O coff -o rsrc_windows_amd64.syso app.rc   # only if app.rc / kiosk.ico changed
GOOS=windows GOARCH=amd64 CGO_ENABLED=0 go build -trimpath -ldflags "-H windowsgui -s -w" -o HRIS-Kiosk.exe .
go test ./...        # logic tests (run on Linux; the certificate test uses a local https server if present)
```

| File | |
| --- | --- |
| launcher.go | settings, addresses, certificate check, browser start, reopen loop |
| sys_windows.go | message boxes, single instance, Shift = setup, start with Windows (HKCU Run), certificate trust |
| sys_other.go | stand-ins so the logic builds and tests on Linux |
| app.rc, app.manifest, kiosk.ico, rsrc_windows_amd64.syso | icon, version details, manifest (no admin rights) |
