"""Browser installation tests against a private temporary deployment."""
import http.cookiejar
import os
import pathlib
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

base = "http://127.0.0.1:8081/"
private = pathlib.Path(sys.argv[1])
client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
other = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

def request(browser, path, data=None, expected=200):
    body = None if data is None else urllib.parse.urlencode(data).encode()
    try:
        response = browser.open(base + path, data=body, timeout=10)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        html = response.read().decode("utf-8")
        assert response.code == expected, (path, response.code, expected, html[:200])
        return html, response.geturl()

def token(html):
    return re.search(r'name="csrf" value="([a-f0-9]{64})"', html).group(1)

def post(browser, path, page, expected=200, **fields):
    return request(browser, path, {"csrf": token(page), **fields}, expected)

for _ in range(40):
    try:
        page, url = request(client, "index.php")
        break
    except OSError:
        time.sleep(0.25)
else:
    raise RuntimeError("Setup server did not start")

assert url.endswith("setup.php")
assert "Serverzugriff bestätigen" in page
request(client, "setup.php", {"action": "verify"}, 403)
post(client, "setup.php", page, 403, action="install")
filename = re.search(r'geschichte-setup-[a-f0-9]{24}\.txt', page).group()
challenge = re.search(r'<code class="setup-code">([a-f0-9]{48})</code>', page).group(1)
proof = private / filename
proof.write_text("invalid")
page, _ = post(client, "setup.php", page, action="verify")
assert "Inhalt stimmt nicht" in page
proof.write_text(challenge)
page, _ = post(client, "setup.php", page, action="verify")
assert "Serverzugriff bestätigt" in page and not proof.exists()
alien, _ = request(other, "setup.php")
post(other, "setup.php", alien, 403, action="install")
fields = {"action":"install", "host":os.environ["STORY_DB_HOST"],
          "port":os.environ["STORY_DB_PORT"], "name":os.environ["STORY_DB_NAME"],
          "user":os.environ["STORY_DB_USER"], "password":os.environ["STORY_DB_PASSWORD"],
          "backup":"1"}
page, _ = post(client, "setup.php", page, **{**fields, "password":"incorrect"})
assert "DB-CONNECT" in page
assert not (private / "gemeinsamegeschichte.php").exists()
page, url = post(client, "setup.php", page, **fields)
assert "Installation erfolgreich" in page and "Bereits eingerichtet" in page
config = private / "gemeinsamegeschichte.php"
assert config.exists() and config.stat().st_mode & 0o777 == 0o600
view, _ = request(other, "index.php")
assert "Migrationstest" in view
locked, _ = request(other, "setup.php")
assert "Bereits eingerichtet" in locked and 'name="password"' not in locked
repair, _ = request(other, "setup.php?repair=1")
assert "Serverzugriff bestätigen" in repair
post(other, "setup.php?repair=1", repair, 403, **fields)
assert config.exists()
print("Setup installation, private storage, legacy data and takeover protection passed")
