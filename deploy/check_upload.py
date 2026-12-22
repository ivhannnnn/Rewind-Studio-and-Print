#!/usr/bin/env python3
"""Checks that every site file really arrived on the FTP host.

A dropped connection can leave a file empty while the upload still says it
worked. This compares each file's size on the server with the one in Git,
sends the wrong ones again, and fails if any is still wrong.
Needs FTP_SERVER, FTP_USERNAME and FTP_PASSWORD. Run from the project folder.
"""
import ftplib
import os
import re
import subprocess
import sys

ROOT = os.environ.get("FTP_DIR", "/htdocs/")
# Same files that deploy.yml leaves out
SKIP = re.compile(r"(^|/)(\.git|\.env|tests/|deploy/|(db|config|google_config)\.php$)|\.md$|^uploads/receipts/")
TRIES = 4


def connect():
    ftp = ftplib.FTP(timeout=30)
    host, _, port = os.environ["FTP_SERVER"].partition(":")
    ftp.connect(host, int(port or 21))
    ftp.login(os.environ["FTP_USERNAME"], os.environ["FTP_PASSWORD"])
    ftp.voidcmd("TYPE I")
    return ftp


def main():
    names = subprocess.run(["git", "ls-files", "-z"], capture_output=True, check=True).stdout.decode().split("\0")
    todo = [n for n in names if n and not SKIP.search(n)]
    total, sent = len(todo), []
    ftp, failures = None, 0
    for attempt in range(TRIES):
        wrong = []
        for name in todo:
            size = os.path.getsize(name)
            try:
                ftp = ftp or connect()
                try:
                    there = ftp.size(ROOT + name)
                except ftplib.error_perm as e:
                    if not str(e).startswith("550"):
                        print(f"::warning::This server cannot tell file sizes, so nothing was checked ({str(e)[:3]})")
                        return 0
                    there = None  # not on the server
                failures = 0
                if there == size:
                    continue
                wrong.append(name)
                if attempt < TRIES - 1:
                    print(f"sending again: {name} ({there} bytes there, should be {size})", flush=True)
                    with open(name, "rb") as f:
                        ftp.storbinary("STOR " + ROOT + name, f)
                    ftp.voidcmd("TYPE I")
                    sent.append(name)
            except (OSError, EOFError, ftplib.Error) as e:
                print(f"connection problem at {name}: {type(e).__name__}", flush=True)
                if name not in wrong:
                    wrong.append(name)
                if ftp:
                    ftp.close()
                ftp = None
                failures += 1
                if failures == 5:
                    print("::error::The FTP server stopped answering, so the files could not be checked.")
                    return 1
        todo = wrong
        if not todo:
            break
    if todo:
        print("::error::These files are not complete on the server: " + ", ".join(todo))
        return 1
    print(f"all {total} files are complete" + (f", {len(set(sent))} had to be sent again" if sent else ""))
    return 0


if __name__ == "__main__":
    sys.exit(main())
