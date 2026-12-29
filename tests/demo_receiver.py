"""Local SMTP receiver and relay that simulates a lost result receipt."""
import http.client
import json
import pathlib
import socketserver
import sys
import threading
from http.server import BaseHTTPRequestHandler, HTTPServer

directory = pathlib.Path(sys.argv[1])


class Mail(socketserver.StreamRequestHandler):
    def handle(self):
        self.wfile.write(b"220 localhost SMTP\r\n")
        while line := self.rfile.readline():
            command = line.strip().upper()
            if command == b"QUIT":
                self.wfile.write(b"221 bye\r\n")
                return
            if command == b"DATA":
                self.wfile.write(b"354 go ahead\r\n")
                with (directory / "messages").open("ab") as output:
                    while content := self.rfile.readline():
                        if content == b".\r\n":
                            break
                        output.write(content)
                    output.write(b"END-OF-MAIL\n")
            self.wfile.write(b"250 OK\r\n")


class Relay(BaseHTTPRequestHandler):
    def do_POST(self):
        if not self.path.startswith("/api/v1/agents/"):
            self.send_error(404)
            return
        body = self.rfile.read(int(self.headers["Content-Length"]))
        conn = http.client.HTTPConnection("127.0.0.1", 18080, timeout=5)
        conn.request("POST", self.path, body, {k: self.headers[k] for k in
                     ("Authorization", "Accept", "Content-Type")})
        response = conn.getresponse()
        payload = response.read()
        conn.close()
        marker = directory / "dropped"
        if self.path.endswith("/results") and response.status == 200 and not marker.exists():
            if "accepted" in json.loads(payload)["status"].values():
                marker.touch()
                self.send_error(503)
                return
        self.send_response(response.status)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(payload)


class Sink(socketserver.ThreadingTCPServer):
    allow_reuse_address = True


sink = Sink(("127.0.0.1", 19091), Mail)
threading.Thread(target=sink.serve_forever, daemon=True).start()
HTTPServer(("127.0.0.1", 18081), Relay).serve_forever()
