#!/usr/bin/env python3
"""Single-connection loopback SMTP fixture for synthetic transport tests."""

import argparse
import base64
import binascii
import json
import re
import socket
import ssl


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--cert", required=True)
    parser.add_argument("--key", required=True)
    parser.add_argument("--mode", required=True, choices=(
        "starttls", "implicit", "downgrade", "no-auth", "bad-auth",
        "temporary", "permanent", "uncertain", "probe", "temporary-auth", "temporary-hello", "xoauth",
    ))
    parser.add_argument("--report", required=True)
    args = parser.parse_args()

    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(args.cert, args.key)
    report = {
        "commands": [], "tls": False, "authenticated": False,
        "mail_from": "", "recipients": [], "data": "",
    }

    def decode(value):
        try:
            return base64.b64decode(value, validate=True).decode("utf-8")
        except (ValueError, UnicodeDecodeError, binascii.Error):
            return ""

    def serve(conn):
        stream = None
        current_recipients = 0

        def reply(message):
            conn.sendall((message + "\r\n").encode("ascii"))

        def read_line():
            line = stream.readline(1048577)
            if len(line) > 1048576:
                raise ValueError("SMTP line too long")
            return line

        try:
            conn.settimeout(15)
            if args.mode == "implicit":
                conn = context.wrap_socket(conn, server_side=True)
                report["tls"] = True
            stream = conn.makefile("rb")
            reply("220 localhost ESMTP fixture")
            while True:
                line = read_line()
                if not line:
                    break
                words = line.decode("utf-8", errors="replace").strip().split(None, 1)
                if not words:
                    reply("500 Invalid command")
                    continue
                verb = words[0].upper()
                argument = words[1] if len(words) > 1 else ""
                report["commands"].append(verb)

                if args.mode == "temporary-hello" and verb == "EHLO":
                    reply("421 Service temporarily unavailable")
                    continue
                if args.mode == "temporary-auth" and verb == "AUTH":
                    reply("454 Authentication temporarily unavailable")
                    continue
                if args.mode == "probe" and verb not in ("EHLO", "STARTTLS", "AUTH", "QUIT"):
                    reply("550 Command prohibited private@example.test")
                    continue

                if verb in ("EHLO", "HELO"):
                    if verb == "HELO":
                        reply("250 localhost")
                        continue
                    features = ["250-localhost"]
                    if not report["tls"] and args.mode != "downgrade":
                        features.append("250-STARTTLS")
                    if (report["tls"] and args.mode != "no-auth") or args.mode == "downgrade":
                        features.append("250-AUTH XOAUTH2" if args.mode == "xoauth" else "250-AUTH PLAIN LOGIN")
                    features.append("250 SIZE 10485760")
                    reply("\r\n".join(features))
                elif verb == "STARTTLS":
                    if report["tls"] or args.mode == "downgrade":
                        reply("502 TLS unavailable")
                        continue
                    reply("220 Ready to start TLS")
                    stream.close()
                    stream = None
                    conn = context.wrap_socket(conn, server_side=True)
                    stream = conn.makefile("rb")
                    report["tls"] = True
                    report["authenticated"] = False
                elif verb == "AUTH":
                    if not report["tls"] or args.mode == "no-auth":
                        reply("535 Authentication unavailable private@example.test")
                        continue
                    parts = argument.split()
                    mechanism = parts[0].upper() if parts else ""
                    user = password = ""
                    if mechanism == "XOAUTH2" and len(parts) == 2 and args.mode == "xoauth":
                        if decode(parts[1]) == "user=relay-user\x01auth=Bearer synthetic-access\x01\x01":
                            user, password = "relay-user", "relay-password"
                    elif mechanism == "PLAIN":
                        if len(parts) > 1:
                            token = parts[1]
                        else:
                            reply("334 ")
                            token = read_line().strip().decode("ascii", errors="replace")
                        fields = decode(token).split("\0")
                        if len(fields) == 3 and fields[0] in ("", fields[1]):
                            user, password = fields[1:]
                    elif mechanism == "LOGIN":
                        if len(parts) > 1:
                            user = decode(parts[1])
                        else:
                            reply("334 VXNlcm5hbWU6")
                            user = decode(read_line().strip())
                        reply("334 UGFzc3dvcmQ6")
                        password = decode(read_line().strip())
                    else:
                        reply("504 Unsupported authentication")
                        continue
                    if user == "relay-user" and password == "relay-password" and args.mode != "bad-auth":
                        report["authenticated"] = True
                        reply("235 Authentication successful")
                    else:
                        reply("535 Authentication failed private@example.test")
                elif verb in ("MAIL", "RCPT", "DATA"):
                    if args.mode == "probe":
                        reply("550 Mail prohibited private@example.test")
                        continue
                    if not report["tls"] or not report["authenticated"]:
                        reply("530 TLS and authentication required private@example.test")
                        continue
                    if verb == "MAIL":
                        match = re.match(r"FROM:\s*<([^>]*)>", argument, re.I)
                        if not match:
                            reply("501 Invalid sender")
                            continue
                        report["mail_from"] = match.group(1)
                        current_recipients = 0
                        reply("250 Sender accepted")
                    elif verb == "RCPT":
                        match = re.match(r"TO:\s*<([^>]*)>", argument, re.I)
                        if not match:
                            reply("501 Invalid recipient")
                        elif args.mode == "temporary":
                            reply("451 Temporary failure private@example.test")
                        elif args.mode == "permanent":
                            reply("550 Recipient rejected private@example.test")
                        else:
                            report["recipients"].append(match.group(1))
                            current_recipients += 1
                            reply("250 Recipient accepted")
                    else:
                        if not current_recipients:
                            reply("503 Recipient required")
                            continue
                        reply("354 End data with <CR><LF>.<CR><LF>")
                        chunks = []
                        while True:
                            chunk = read_line()
                            if not chunk:
                                return
                            if chunk in (b".\r\n", b".\n"):
                                break
                            if chunk.startswith(b".."):
                                chunk = chunk[1:]
                            chunks.append(chunk)
                        report["data"] = b"".join(chunks).decode("utf-8", errors="replace")
                        if args.mode == "uncertain":
                            return
                        reply("250 Message accepted")
                elif verb == "RSET":
                    current_recipients = 0
                    reply("250 Reset")
                elif verb == "NOOP":
                    reply("250 OK")
                elif verb == "QUIT":
                    reply("221 Goodbye")
                    break
                else:
                    reply("500 Unknown command")
        finally:
            if stream is not None:
                stream.close()
            conn.close()

    try:
        with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as listener:
            listener.bind(("127.0.0.1", 0))
            listener.listen(1)
            listener.settimeout(30)
            print(listener.getsockname()[1], flush=True)
            try:
                conn, _ = listener.accept()
                serve(conn)
            except (OSError, ValueError):
                # Transport failures and disconnects are expected test outcomes.
                pass
    finally:
        with open(args.report, "w", encoding="utf-8") as output:
            json.dump(report, output, ensure_ascii=False)
            output.write("\n")


if __name__ == "__main__":
    main()
