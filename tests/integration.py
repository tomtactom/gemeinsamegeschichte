"""End-to-end tests against a disposable migrated database and local PHP server."""
import http.cookiejar
import re
import time
import urllib.error
import urllib.parse
import urllib.request

BASE = "http://127.0.0.1:8080/"
PART = "participant-test-123"
ADMIN = "administrator-test-456"

def browser():
    return urllib.request.build_opener(
        urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
    )

def request(client, path, data=None, expected=200):
    body = None if data is None else urllib.parse.urlencode(data).encode()
    try:
        response = client.open(BASE + path, data=body, timeout=10)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        html = response.read().decode("utf-8")
        assert response.code == expected, (path, response.code, expected, html[:200])
        return html, response.geturl()

def token(html):
    return re.search(r'name="csrf" value="([a-f0-9]{64})"', html).group(1)

def post(client, path, page, **fields):
    return request(client, path, {"csrf": token(page), **fields})

owner = browser()
for _ in range(30):
    try:
        request(owner, "index.php")
        break
    except (OSError, urllib.error.URLError):
        time.sleep(0.3)
else:
    raise RuntimeError("Server did not start")

create, _ = request(owner, "create_story.php")
request(owner, "create_story.php", {"title": "CSRF"}, expected=403)
title = "Privat <script>äöü</script>"
page, url = post(owner, "create_story.php", create, title=title,
                 participation_password=PART, admin_password=ADMIN, is_private="1")
admin_path = url.split("/")[-1]
story_path = admin_path.replace("admin.php", "story.php")
assert "&lt;script&gt;" in page
guest = browser()
listing, _ = request(guest, "index.php")
assert "Privat &lt;script&gt;" not in listing
private_page, _ = request(guest, story_path)
assert "Privat &lt;script&gt;" not in private_page
request(guest, story_path, {"csrf": token(private_page), "action": "add",
                             "sentence": "Unauthorized"}, expected=403)
page, _ = post(owner, admin_path, page, action="update", title=title,
               max_sentences="2", status="locked")
locked, _ = request(owner, story_path)
assert 'name="sentence"' not in locked
page, _ = post(owner, admin_path, page, action="update", title=title,
               max_sentences="2", status="ongoing")
guest_page, _ = post(guest, story_path, private_page, action="login", password=PART)
assert 'name="sentence"' in guest_page
guest_page, _ = post(guest, story_path, guest_page, action="add", sentence="Erster Beitrag!")
assert "Erster Beitrag!" in guest_page
guest_page, _ = post(guest, story_path, guest_page, action="add", sentence="Zweiter Beitrag")
assert "Die gemeinsame Geschichte" in guest_page
assert "Erster Beitrag!" in guest_page and "Zweiter Beitrag." in guest_page
anonymous = browser()
hidden, _ = request(anonymous, story_path)
assert "Erster Beitrag" not in hidden and "Zweiter Beitrag" not in hidden
admin_login, _ = request(anonymous, admin_path)
request(anonymous, admin_path, {"csrf": token(admin_login), "action": "update",
                               "title": "Unauthorized", "status": "ongoing"}, expected=403)
request(anonymous, admin_path, {"csrf": token(admin_login), "action": "login",
                               "admin_password[]": "invalid"}, expected=400)
for _ in range(8):
    admin_login, _ = post(anonymous, admin_path, admin_login, action="login", admin_password="wrong")
request(anonymous, admin_path, {"csrf": token(admin_login), "action": "login",
                               "admin_password": ADMIN}, expected=429)
print("HTTP integration checks passed")

# Test parallel submissions from distinct sessions at a one-contribution limit.
from concurrent.futures import ThreadPoolExecutor
create, _ = request(owner, "create_story.php")
public_admin, url = post(owner, "create_story.php", create, title="Öffentliche Geschichte",
                         participation_password=PART, admin_password=ADMIN)
public_admin_path = url.split("/")[-1]
public_story_path = public_admin_path.replace("admin.php", "story.php")
post(owner, public_admin_path, public_admin, action="update", title="Öffentliche Geschichte",
     max_sentences="1", status="ongoing")
first, second = browser(), browser()
first_page, _ = request(first, public_story_path)
second_page, _ = request(second, public_story_path)
assert 'name="sentence"' not in first_page
first_page, _ = post(first, public_story_path, first_page, action="login", password=PART)
second_page, _ = post(second, public_story_path, second_page, action="login", password=PART)

def race(client, page, sentence):
    try:
        response = client.open(BASE + public_story_path, data=urllib.parse.urlencode({
            "csrf": token(page), "action": "add", "sentence": sentence
        }).encode(), timeout=10)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        return response.code

with ThreadPoolExecutor(max_workers=2) as pool:
    a = pool.submit(race, first, first_page, "Paralleler Beitrag A")
    b = pool.submit(race, second, second_page, "Paralleler Beitrag B")
    assert sorted([a.result(), b.result()]) == [200, 409]
public_view, _ = request(browser(), public_story_path)
assert "Die gemeinsame Geschichte" in public_view
assert ("Paralleler Beitrag A." in public_view) != ("Paralleler Beitrag B." in public_view)
print("Concurrent contribution checks passed")
