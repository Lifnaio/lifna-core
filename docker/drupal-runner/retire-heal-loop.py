"""Retire only the legacy entrypoint's background poller on installed sites."""
import os
from pathlib import Path
import signal


def is_installer_loop(process):
    try:
        command = (process / "cmdline").read_bytes().split(b"\0")
        status = (process / "status").read_text().splitlines()
        parent = next(line.split()[1] for line in status if line.startswith("PPid:"))
        return (
            process.name != "1"
            and parent == "1"
            and command[:3] == [b"bash", b"/usr/local/bin/lifna-entrypoint", b"apache2-foreground"]
            and all(not arg for arg in command[3:])
        )
    except (OSError, StopIteration, IndexError):
        return False


def retire(proc_root=Path("/proc"), pending=Path("/var/www/html/.lifna-install-pending")):
    if pending.exists():
        print("Installer still pending; its polling loop is retained.")
        return
    for process in proc_root.iterdir():
        if not process.name.isdigit() or not is_installer_loop(process):
            continue
        try:
            # The descriptor pins the process identity even if its PID is reused.
            descriptor = os.pidfd_open(int(process.name))
            try:
                if is_installer_loop(process) and not pending.exists():
                    signal.pidfd_send_signal(descriptor, signal.SIGTERM)
                    print("Stopped legacy installer loop " + process.name)
            finally:
                os.close(descriptor)
        except ProcessLookupError:
            pass


if __name__ == "__main__":
    retire()
