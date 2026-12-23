//go:build windows

package main

import (
	"os"
	"os/exec"
	"strings"
	"syscall"
	"unsafe"
)

var (
	user32           = syscall.NewLazyDLL("user32.dll")
	kernel32         = syscall.NewLazyDLL("kernel32.dll")
	procMessageBoxW  = user32.NewProc("MessageBoxW")
	procMessageBoxTO = user32.NewProc("MessageBoxTimeoutW") // in user32 since Windows XP
	procGetKeyState  = user32.NewProc("GetAsyncKeyState")
	procCreateMutexW = kernel32.NewProc("CreateMutexW")
	mutexHandle      uintptr
)

const (
	mbOK              = 0x0
	mbYesNo           = 0x4
	mbRetryCancel     = 0x5
	mbIconError       = 0x10
	mbIconQuestion    = 0x20
	mbIconInformation = 0x40
	mbDefButton2      = 0x100
	mbSetForeground   = 0x10000
	mbTopmost         = 0x40000
	idYes             = 6
	idCancel          = 2
	errorAlreadyExist = 183
	createNoWindow    = 0x08000000
)

func u16(s string) *uint16 { p, _ := syscall.UTF16PtrFromString(s); return p }

func box(text string, flags uintptr) int {
	r, _, _ := procMessageBoxW.Call(0, uintptr(unsafe.Pointer(u16(text))), uintptr(unsafe.Pointer(u16(appName))), flags|mbSetForeground|mbTopmost)
	return int(r)
}

func msgInfo(text string)  { box(text, mbOK|mbIconInformation) }
func msgError(text string) { box(text, mbOK|mbIconError) }
func msgYesNo(text string) bool {
	return box(text, mbYesNo|mbIconQuestion|mbDefButton2) == idYes // "No" is the default: trusting needs a deliberate choice
}

// askReopen: after the kiosk window is closed. No answer in 10 s = open again (a kiosk should stay up).
func askReopen() bool {
	text := "The kiosk window was closed.\n\nIt opens again in 10 seconds.\n\nRetry = open it now\nCancel = stop the kiosk"
	r, _, _ := procMessageBoxTO.Call(0, uintptr(unsafe.Pointer(u16(text))), uintptr(unsafe.Pointer(u16(appName))),
		mbRetryCancel|mbIconInformation|mbSetForeground|mbTopmost, 0, 10000)
	return int(r) != idCancel
}

// singleInstance: only one launcher per Windows user session.
func singleInstance() bool {
	h, _, err := procCreateMutexW.Call(0, 0, uintptr(unsafe.Pointer(u16("Local\\HRIS-Kiosk-Launcher"))))
	if h == 0 {
		return true
	}
	mutexHandle = h // kept open for the life of the program
	if errno, ok := err.(syscall.Errno); ok && errno == errorAlreadyExist {
		return false
	}
	return true
}

func shiftHeld() bool {
	r, _, _ := procGetKeyState.Call(0x10) // VK_SHIFT
	return r&0x8000 != 0
}

func openNotepad(path string) { _ = exec.Command("notepad.exe", path).Start() }

// setAutostart: HKCU Run key — this Windows user only, no administrator rights needed.
func setAutostart(on bool, exe string) error {
	key := `HKCU\Software\Microsoft\Windows\CurrentVersion\Run`
	var cmd *exec.Cmd
	if on {
		cmd = exec.Command("reg.exe", "add", key, "/v", "HRIS Kiosk", "/t", "REG_SZ", "/d", `"`+exe+`"`, "/f")
	} else {
		cmd = exec.Command("reg.exe", "delete", key, "/v", "HRIS Kiosk", "/f")
	}
	cmd.SysProcAttr = &syscall.SysProcAttr{HideWindow: true, CreationFlags: createNoWindow}
	out, err := cmd.CombinedOutput()
	if err != nil && !on {
		return nil // already off
	}
	if err != nil {
		return &regError{string(out)}
	}
	return nil
}

type regError struct{ s string }

func (e *regError) Error() string { return e.s }

// trustCertForUser adds the server certificate to this Windows user's Trusted Root store (no admin rights).
// Windows shows its own security warning with the thumbprint; nothing is added unless the person confirms.
func trustCertForUser(der []byte) error {
	f, err := os.CreateTemp("", "hris-server-*.cer")
	if err != nil {
		return err
	}
	name := f.Name()
	defer os.Remove(name)
	if _, err := f.Write(der); err != nil {
		f.Close()
		return err
	}
	f.Close()
	cmd := exec.Command("certutil.exe", "-user", "-addstore", "Root", name)
	cmd.SysProcAttr = &syscall.SysProcAttr{CreationFlags: createNoWindow}
	if out, err := cmd.CombinedOutput(); err != nil {
		return &regError{strings.TrimSpace(string(out))}
	}
	return nil
}
