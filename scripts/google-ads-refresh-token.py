#!/usr/bin/env python3
"""Generate a Google OAuth refresh token for Quartermaster server-side
Google Ads conversion uploads (Data Manager API).

Run once, signed in as leon@quartermaster.studio:

    python3 scripts/google-ads-refresh-token.py /path/to/client_secret_....json

It opens Google's consent page (scope: datamanager + adwords, offline
access), catches the redirect on a temporary localhost port, exchanges
the code, and prints ONLY the refresh token plus the config lines to
paste into private/builtbylt.php on the server. Nothing is written to
disk; the client secret is read from the JSON you pass and never stored
in this repo. Delete the downloaded client JSON after pasting config.

Prerequisite: enable the Data Manager API in Google Cloud project
quartermaster-ads (APIs & Services > Library > Data Manager API).
"""
import json
import sys
import threading
import urllib.parse
import urllib.request
import webbrowser
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

SCOPES = (
    "https://www.googleapis.com/auth/datamanager "
    "https://www.googleapis.com/auth/adwords"
)

result = {}


class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        query = urllib.parse.parse_qs(urllib.parse.urlparse(self.path).query)
        # Only record real OAuth responses. Chrome's favicon request
        # otherwise overwrites the code with None.
        if query.get("code"):
            result["code"] = query["code"][0]
        if query.get("error"):
            result["error"] = query["error"][0]
        self.send_response(200)
        self.send_header("Content-Type", "text/html")
        self.end_headers()
        self.wfile.write(b"<h1>Done. Return to your terminal.</h1>")

    def log_message(self, *args):
        pass


def main():
    if len(sys.argv) != 2:
        sys.exit(__doc__)
    with open(sys.argv[1]) as f:
        client = json.load(f)["installed"]
    server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
    redirect_uri = f"http://127.0.0.1:{server.server_port}/"
    auth_url = "https://accounts.google.com/o/oauth2/v2/auth?" + urllib.parse.urlencode({
        "client_id": client["client_id"],
        "redirect_uri": redirect_uri,
        "response_type": "code",
        "scope": SCOPES,
        "access_type": "offline",
        "prompt": "consent",
        "login_hint": "leon@quartermaster.studio",
    })
    print("Opening Google consent. Sign in as leon@quartermaster.studio and approve.")
    print("If the browser does not open, paste this URL manually:\n" + auth_url)
    # Start listening BEFORE opening the browser so the redirect
    # can never arrive before the server is ready.
    threading.Thread(target=server.serve_forever, daemon=True).start()
    print(f"Listening on {redirect_uri} for the Google redirect...")
    webbrowser.open(auth_url)
    import time
    for _ in range(1800):
        if result.get("code") or result.get("error"):
            break
        time.sleep(0.5)
    print("Code received. Exchanging for refresh token...")
    server.shutdown()
    if not result.get("code"):
        sys.exit(f"No authorization code received (error={result.get('error')}).")
    data = urllib.parse.urlencode({
        "code": result["code"],
        "client_id": client["client_id"],
        "client_secret": client["client_secret"],
        "redirect_uri": redirect_uri,
        "grant_type": "authorization_code",
    }).encode()
    with urllib.request.urlopen("https://oauth2.googleapis.com/token", data=data) as resp:
        tokens = json.load(resp)
    refresh = tokens.get("refresh_token")
    if not refresh:
        sys.exit("Google returned no refresh token. Re-run; consent prompt forces a fresh one.")
    print("\nPaste into private/builtbylt.php inside the 'google_ads' array:\n")
    print(f"        'oauth_client_id' => '{client['client_id']}',")
    print("        'oauth_client_secret' => '<from the client JSON>',")
    print(f"        'oauth_refresh_token' => '{refresh}',")
    print("\nThen delete the downloaded client JSON file.")


if __name__ == "__main__":
    main()
