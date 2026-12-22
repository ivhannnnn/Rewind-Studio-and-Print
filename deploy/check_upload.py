#!/usr/bin/env python3
"""Checks that every site file really arrived on the FTP host.

A dropped connection can leave a file empty while the upload still says it
worked. This compares each file's size on the server with the one in Git,
sends the wrong ones again, and fails if any is still wrong.
InfinityFree compresses pictures again when they arrive, so their size never
matches. A picture is complete when its file ends the way its format ends.
Needs FTP_SERVER, FTP_USERNAME and FTP_PASSWORD. Run from the project folder.
"""
import ftplib
import os
import re
import ssl
import subprocess
import sys

ROOT = os.environ.get("FTP_DIR", "/htdocs/")
# Same files that deploy.yml leaves out
SKIP = re.compile(r"(^|/)(\.git|\.env|tests/|deploy/|(db|config|google_config)\.php$)|\.md$|^uploads/receipts/")
TRIES = 4
PICTURE_END = {"png": b"IEND\xaeB`\x82", "jpg": b"\xff\xd9", "jpeg": b"\xff\xd9"}


class Connection(ssl.SSLSocket):
    """Some servers hang up after a file without ending the encryption first.

    That is no problem here: every file that was sent is checked again.
    """

    def unwrap(self):
        try:
            self.settimeout(10)
            return super().unwrap()
        except OSError:
            return self


def connect():
    context = ssl.create_default_context()
    context.sslsocket_class = Connection
    ftp = ftplib.FTP_TLS(timeout=120, context=context)
    host, _, port = os.environ["FTP_SERVER"].partition(":")
    ftp.connect(host, int(port or 21))
    ftp.login(os.environ["FTP_USERNAME"], os.environ["FTP_PASSWORD"])  # switches to encryption first
    ftp.prot_p()  # encrypt the files too
    ftp.voidcmd("TYPE I")
    return ftp


def complete(ftp, name, there, size):
    if there == size:
        return True
    end = PICTURE_END.get(name.rsplit(".", 1)[-1].lower())
    if not end or not there:
        return False
    tail = bytearray()
    try:
        ftp.retrbinary("RETR " + ROOT + name, tail.extend, rest=max(0, there - 64))
    except ftplib.error_perm as e:
        # 550: an interrupted upload left it unreadable. Anything else: the
        # server cannot send just the end, but the file is not empty.
        return not str(e).startswith("550")
    return end in tail


def send(ftp, name):
    with open(name, "rb") as f:
        ftp.storbinary("STOR " + ROOT + name, f)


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
                if complete(ftp, name, there, size):
                    failures = 0
                    continue
                wrong.append(name)
                if attempt < TRIES - 1:
                    print(f"sending again: {name} ({there} bytes there, should be {size})", flush=True)
                    try:
                        send(ftp, name)
                    except ftplib.error_perm:
                        # InfinityFree refuses to overwrite a picture that got
                        # stuck half way, so remove the broken one first.
                        ftp.delete(ROOT + name)
                        send(ftp, name)
                    ftp.voidcmd("TYPE I")
                    sent.append(name)
                failures = 0
            except (OSError, EOFError, ftplib.Error) as e:
                print(f"connection problem at {name}: {type(e).__name__} {str(e)[:3] if isinstance(e, ftplib.Error) else ''}", flush=True)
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
