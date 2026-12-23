//go:build !windows

// Stand-ins so the launcher logic can be built and tested on Linux / macOS. The real program is Windows-only.
package main

import (
	"fmt"
	"os"
)

func msgInfo(text string)  { fmt.Fprintln(os.Stderr, "[info]", text) }
func msgError(text string) { fmt.Fprintln(os.Stderr, "[error]", text) }
func msgYesNo(text string) bool {
	fmt.Fprintln(os.Stderr, "[yes/no]", text)
	return os.Getenv("KIOSK_TEST_YES") == "1"
}
func askReopen() bool                 { return false }
func singleInstance() bool            { return true }
func shiftHeld() bool                 { return false }
func openNotepad(string)              {}
func setAutostart(bool, string) error { return fmt.Errorf("Windows only") }
func trustCertForUser([]byte) error   { return fmt.Errorf("Windows only") }
