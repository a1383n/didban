"""Controlled local HTTP and TCP target. Set DIDBAN_DELAY_MS for a slow response."""
import os
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

delay_ms = int(os.environ.get("DIDBAN_DELAY_MS", "0"))
if not 0 <= delay_ms <= 60000:
    raise ValueError("DIDBAN_DELAY_MS must be between 0 and 60000")


class Target(BaseHTTPRequestHandler):
    def do_GET(self):
        time.sleep(delay_ms / 1000)
        self.send_response(200)
        self.send_header("Content-Type", "text/plain")
        self.end_headers()
        self.wfile.write(b"healthy\n")


ThreadingHTTPServer(("127.0.0.1", 19090), Target).serve_forever()
