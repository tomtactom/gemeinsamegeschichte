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
assert "Datenbank verbinden" in page
assert '<input id="host" name="host" type="text"' in page
request(client, "setup.php", {"action": "install"}, 403)
fields = {"action":"install", "host":os.environ["STORY_DB_HOST"],
          "port":os.environ["STORY_DB_PORT"], "name":os.environ["STORY_DB_NAME"],
          "user":os.environ["STORY_DB_USER"], "password":os.environ["STORY_DB_PASSWORD"],
          "backup":"1"}
page, _ = post(client, "setup.php", page, **{**fields, "password":"incorrect"})
assert "DB-CONNECT" in page
assert not (private / "gemeinsamegeschichte.php").exists()
page, url = post(client, "setup.php", page, **fields)
assert "Installation erfolgreich" in page and "Bereits eingerichtet" in page
config = (private / "gemeinsamegeschichte.php") if private.is_dir() else private.parent / "httpdocs" / "inc" / "database.local.php"
assert config.exists() and config.stat().st_mode & 0o777 == 0o600
if config.name == "database.local.php":
    body, _ = request(other, "inc/database.local.php", expected=404)
    assert fields["password"] not in body
view, _ = request(other, "index.php")
assert "Migrationstest" in view
locked, _ = request(other, "setup.php")
assert "Bereits eingerichtet" in locked and 'name="password"' not in locked
repair, _ = request(other, "setup.php?repair=1")
assert "Bereits eingerichtet" in repair
# A valid CSRF token from the same session proves the setup lock, not just CSRF.
other_create, _ = request(other, "create_story.php")
post(other, "setup.php?repair=1", other_create, 403, **fields)
assert config.exists()
print("Browser setup, private storage, legacy data and post-install lock passed")

# Installation credentials grant service-only maintenance; anonymous writes stay denied.
locked,_=request(other,"setup.php")
post(other,"setup.php",locked,403,action="service_save",pixabay="unauthorized")
locked,_=post(other,"setup.php",locked,action="service_login",setup_password=fields["password"])
assert "Integrationen speichern" in locked
locked,_=post(other,"setup.php",locked,action="service_save",pixabay="test-api-secret",elevenlabs="xi-api-key: \"test-tts-secret-valid\"",elevenvoice="test-voice-123")
assert "API-Einstellungen gespeichert" in locked and "test-api-secret" not in locked and "test-tts-secret" not in locked
assert "Schlüsselquelle: <strong>Setup / Datenbank</strong>" in locked
assert 'value="test-voice-123"' in locked
assert "old-environment-key" not in locked
post(other,"setup.php",locked,422,action="service_save",elevenlabs="short")
locked,_=post(other,"setup.php",locked,action="service_save",remove_elevenlabs="1")
assert "Kein ElevenLabs API-Schlüssel hinterlegt." in locked and "Schlüsselquelle: <strong>Setup / Datenbank</strong>" in locked
locked,_=post(other,"setup.php",locked,action="service_logout")
assert "Integrationen speichern" not in locked
print("Protected post-install integration settings passed")

locked,_=request(other,"setup.php")
post(other,"setup.php",locked,403,action="test_eleven")
post(other,"setup.php",locked,403,action="test_pixabay")
print("Integration test endpoints require setup authorization")
