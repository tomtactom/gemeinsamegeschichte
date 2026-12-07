"""End-to-end tests against a disposable migrated database and local PHP server."""
import http.cookiejar
import re
import time
import json
import urllib.error
import urllib.parse
import urllib.request

BASE = "http://127.0.0.1:8080/"
PART = "1"
ADMIN = "administrator-test-" + "ä" * 800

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

def version(page):
    return re.search(r'name="version" value="(\d+)"', page).group(1)

def post(client, path, page, **fields):
    return request(client, path, {"csrf": token(page), **fields})


def legacy_public_fixture(path):
    import subprocess
    sid=int(path.split('story_id=')[1])
    subprocess.run(['php','-r','require "inc/db_connect.php"; $db=connect_database(); if($db->query("SELECT DATABASE() AS db")->fetch_assoc()["db"]!=="stories_test")exit(2); $db->execute_query("UPDATE stories SET is_private=0,access_key=NULL WHERE id=? AND owner_writer IS NULL",[(int)$argv[1]]);',str(sid)],check=True)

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
assert 'id="turn-fields" disabled' in locked
page, _ = post(owner, admin_path, page, action="update", title=title,
               max_sentences="2", status="ongoing")
guest_page, _ = post(guest, story_path, private_page, action="login", password=PART)
assert 'name="sentence"' in guest_page
request(guest, story_path, {"csrf": token(guest_page), "action":"add", "version":version(guest_page),
                           "sentence":"Erster. Dritter.", "sentence2":"Zweiter Beitrag."}, expected=422)
guest_page, _ = post(guest, story_path, guest_page, action="add", version=version(guest_page),
                     sentence="Erster Beitrag.", sentence2="Zweiter Beitrag.")
assert "Die gemeinsame Geschichte" not in guest_page and "Erster Beitrag." not in guest_page
request(guest,story_path+"&view=text",expected=403)
guest_page,_=post(guest,story_path,guest_page,action="suggest",suggestion="Verdeckter Titel")
assert "Die gemeinsame Geschichte" in guest_page
assert "Erster Beitrag." in guest_page and "Zweiter Beitrag." in guest_page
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

# Test parallel submissions, stale turns, hidden history and session handoff.
from concurrent.futures import ThreadPoolExecutor
create, _ = request(owner, "create_story.php")
public_admin, url = post(owner, "create_story.php", create, title="Öffentliche Geschichte",
                         participation_password=PART, admin_password=ADMIN)
public_admin_path = url.split("/")[-1]
public_story_path = public_admin_path.replace("admin.php", "story.php")
legacy_public_fixture(public_story_path)
post(owner, public_admin_path, public_admin, action="update", title="Öffentliche Geschichte",
     max_sentences="6", status="ongoing")
first, second = browser(), browser()
first_page, _ = request(first, public_story_path)
second_page, _ = request(second, public_story_path)
assert 'name="sentence"' not in first_page
first_page, _ = post(first, public_story_path, first_page, action="login", password=PART)
second_page, _ = post(second, public_story_path, second_page, action="login", password=PART)

def race(client, page, sentence):
    try:
        response = client.open(BASE + public_story_path, data=urllib.parse.urlencode({
            "csrf": token(page), "action": "add", "version":version(page),
            "sentence": sentence + ".", "sentence2": "Nur der zweite Satz."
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
assert "Die gemeinsame Geschichte" not in public_view
assert "Paralleler Beitrag" not in public_view and "Nur der zweite Satz." in public_view
first_page, _ = request(first, public_story_path)
second_page, _ = request(second, public_story_path)
first_state = json.loads(request(first, public_story_path + "&view=state")[0])
second_state = json.loads(request(second, public_story_path + "&view=state")[0])
assert first_state["canSubmit"] != second_state["canSubmit"]
assert first_state["last"] == second_state["last"] == "Nur der zweite Satz."
assert "Paralleler Beitrag" not in str(first_state)
winner, loser, win_page, lose_page = (first, second, first_page, second_page) if first_state["waiting"] else (second, first, second_page, first_page)
request(winner, public_story_path, {"csrf":token(win_page), "action":"add", "version":version(win_page),
                                    "sentence":"Verboten.", "sentence2":"Noch einmal."}, expected=409)
lose_page, _ = post(loser, public_story_path, lose_page, action="add", version=version(lose_page),
                     sentence="Versteckter dritter Satz.", sentence2="Vierter Satz.")
assert "Versteckter dritter Satz." not in lose_page and "Vierter Satz." in lose_page
win_page, _ = request(winner, public_story_path)
win_page, _ = post(winner, public_story_path, win_page, action="add", version=version(win_page),
                    sentence="Fünfter Satz.", sentence2="Sechster Satz.")
assert "Die gemeinsame Geschichte" not in win_page
win_page,_=post(winner,public_story_path,win_page,action="suggest",suggestion="Titel A geheim")
assert "Die gemeinsame Geschichte" not in win_page and "Titel A geheim" not in win_page
lose_page,_=request(loser,public_story_path)
assert "Titel A geheim" not in lose_page
lose_page,_=post(loser,public_story_path,lose_page,action="suggest",suggestion="Titel B geheim")
win_page,_=request(winner,public_story_path)
assert "Die gemeinsame Geschichte" in win_page and "Titel A geheim" in win_page and "Titel B geheim" in win_page
assert "Versteckter dritter Satz." in win_page and "Sechster Satz." in win_page
assert ("Paralleler Beitrag A." in win_page) != ("Paralleler Beitrag B." in win_page)
print("Concurrent two-sentence turns and hidden history checks passed")

# Configurable three-sentence turn, participant completion, and contributor-only title proposals.
create, _ = request(owner, "create_story.php")
p, url = post(owner, "create_story.php", create, title="Drei Perspektiven",
              participation_password=PART, admin_password=ADMIN, sentences_per_turn="3", participant_finish="1")
path = url.split("/")[-1].replace("admin.php","story.php")
writer = browser()
p, _ = request(writer,path)
p, _ = post(writer,path,p,action="login",password=PART)
assert 'name="sentence3"' in p
request(writer,path,{"csrf":token(p),"action":"add","version":version(p),"sentence":"Eins.","sentence2":"Zwei."},expected=422)
p,_=post(writer,path,p,action="add",version=version(p),sentence="„Kommst du mit?“, fragte sie.",sentence2="Er nickte.",sentence3="Sie gingen.",finish="1")
assert "Die gemeinsame Geschichte" not in p
p,_=post(writer,path,p,action="suggest",suggestion="Ein gemeinsamer Weg")
assert "Ein gemeinsamer Weg" in p and "Die gemeinsame Geschichte" in p
other=browser()
q,_=request(other,path)
# No contributor rights for anonymous users, even with a valid CSRF from another page.
q,_=request(other,"create_story.php")
request(other,path,{"csrf":token(q),"action":"suggest","suggestion":"Nicht erlaubt"},expected=403)
print("Variable turns, quoted questions, completion and title perspectives passed")

# Shared device and optional access: secret private link, handoff, separate seats and title suggestions.
create,_=request(owner,"create_story.php")
p,url=post(owner,"create_story.php",create,title="Gerätegeschichte",participation_password="",admin_password=ADMIN,
           is_private="1",play_mode="local",local_count="2",sentences_per_turn="1",participant_finish="1")
path=url.split("/")[-1].replace("admin.php","story.php")
link=re.search(r'href="(story\.php\?story_id=\d+&amp;key=[a-f0-9]{64})"',p).group(1).replace("&amp;","&")
shared=browser(); outsider=browser()
q,_=request(outsider,path)
assert "Gerätegeschichte" not in q and "Einladungslink erforderlich" in q
q,_=request(shared,link)
assert "Person 1" in q and 'name="sentence"' not in q
q,_=post(shared,path,q,action="ready")
assert 'name="sentence"' in q
q,_=post(shared,path,q,action="add",version=version(q),sentence="Erster geheimer Satz.")
assert "Person 2" in q and "Erster geheimer Satz." not in q
state=json.loads(request(shared,path+"&view=state")[0])
assert state["handoff"] and state["last"] is None
q,_=post(shared,path,q,action="ready")
assert "Erster geheimer Satz." in q
q,_=post(shared,path,q,action="add",version=version(q),sentence="Zweiter Satz.",finish="1")
assert "Die gemeinsame Geschichte" not in q and "Erster geheimer Satz." not in q
q,_=post(shared,path,q,action="title_ready")
assert 'name="seat" value="1"' in q
q,_=post(shared,path,q,action="suggest",seat="1",suggestion="Erste Perspektive")
assert "Erste Perspektive" not in q and "Person 2" in q
q,_=post(shared,path,q,action="title_ready")
q,_=post(shared,path,q,action="suggest",seat="2",suggestion="Zweite Perspektive")
assert "Die gemeinsame Geschichte" in q
assert "Erste Perspektive" in q and "Zweite Perspektive" in q
print("Shared device handoff, private secret link and per-seat titles passed")

create,_=request(owner,"create_story.php")
p,url=post(owner,"create_story.php",create,title="Offene Runde",participation_password="",admin_password=ADMIN,play_mode="remote")
path=url.split("/")[-1].replace("admin.php","story.php")
legacy_public_fixture(path)
from pathlib import Path
Path('tests/.browser-fixture.json').write_text(json.dumps({'writing':path,'completed':public_story_path}))
p,_=request(browser(),path)
assert 'name="sentence"' in p and 'name="password"' not in p
print("Passwordless remote writing passed")

# All revealed stories have a local image even without configured Pixabay.
cover,_=request(browser(),public_story_path+"&view=image")
assert cover.startswith("<svg ") and cover.endswith("</svg>")
cover,_=request(shared,link+"&view=image")
assert cover.startswith("<svg ")
request(outsider,link.split('&key=')[0]+"&view=image",expected=404)
view,_=request(browser(),public_story_path)
assert 'id="reading-cover-image"' in view and 'id="speech-player"' in view
assert 'browser-speech' not in view and 'ElevenLabs' in view
assert 'id="speech-enabled"' not in view
print("Guaranteed cover, integrated ElevenLabs player and no device voice fallback passed")

# No provider calls with no configured key and no premature/private audio leakage.
reader=browser()
view,_=request(reader,public_story_path)
request(reader,public_story_path,{"csrf":token(view),"action":"speech","part":"0"},expected=503)
private_path=link.split('&key=')[0]
view,_=request(shared,private_path)
private_csrf=re.search(r'id="speech-csrf" value="([a-f0-9]{64})"',view).group(1)
request(shared,private_path,{"csrf":private_csrf,"action":"speech","part":"0","consent":"1"},expected=403)
request(outsider,private_path+"&view=image&fallback=1",expected=404)
print("Audio configuration and private authorization checks passed")

landing,_=request(browser(),"index.php")
assert 'class="hero landing-hero"' in landing and "library-cover" in landing and "id=\"stories\"" in landing
creation,_=request(browser(),"create_story.php")
assert 'id="create-story-form"' in creation and 'id="preview-game"' in creation
print("New library and creation layout present")

# SEO visibility: only public completed stories, no invitation keys or private data.
import xml.etree.ElementTree as ET
landing,_=request(browser(),"index.php")
assert 'name="robots" content="index, follow"' in landing and 'rel="canonical"' in landing
assert 'rel="manifest" href="manifest.webmanifest"' in landing
public_read,_=request(browser(),public_story_path)
assert 'name="robots" content="index, follow"' in public_read and 'property="og:description"' in public_read
private_read,_=request(shared,private_path)
assert 'name="robots" content="noindex, nofollow"' in private_read and 'property="og:description"' not in private_read
pending_read,_=request(browser(),path)
assert 'name="robots" content="noindex, nofollow"' in pending_read
xml,_=request(browser(),"sitemap.php")
root=ET.fromstring(xml)
locations=[node.text for node in root.findall(".//{http://www.sitemaps.org/schemas/sitemap/0.9}loc")]
assert any(url.endswith(public_story_path) for url in locations)
assert not any(url.endswith(private_path) or url.endswith(path) or "key=" in url for url in locations)
robots,_=request(browser(),"robots.php")
assert "Sitemap:" in robots
manifest,_=request(browser(),"manifest.webmanifest")
assert json.loads(manifest)["display"]=="standalone"
offline,_=request(browser(),"offline.html")
assert "Verbindung unterbrochen" in offline
print("SEO visibility, sitemap, robots and installable app assets passed")

imprint,_=request(browser(),"impressum.php")
privacy,_=request(browser(),"datenschutz.php")
assert "Impressum" in imprint and "Anbieterangaben dieser Installation sind noch unvollständig" in imprint
assert "ElevenLabs" in privacy and "Pixabay" in privacy and "Art. 15–20" in privacy
assert "STORY_DB_PASSWORD" not in privacy and "test-only-password" not in imprint
assert 'href="favicon.ico"' in imprint and 'href="datenschutz.php"' in imprint
print("Legal pages, incomplete configuration disclosure and favicon links passed")

# Guide is indexed and all example chapters are accessible without JS.
guide,_=request(browser(),"how-to.php")
assert 'name="robots" content="index, follow"' in guide
assert 'id="story-demo"' in guide and guide.count('class="demo-scene"')==6
assert 'id="faq-search"' in guide and 'class="faq-item"' in guide
assert 'href="how-to.php"' in landing and 'id="speech-seek"' in public_read
assert 'id="speech-speed"' in public_read and 'id="speech-volume"' in public_read
assert 'id="speech-audio" preload="none" hidden' in public_read
assert any(url.endswith("how-to.php") for url in locations)
print("Guide, FAQ, navigation, custom audio controls and SEO passed")

assert 'id="story-studio" data-scene="writing"' in pending_read
assert 'class="studio-journey"' in pending_read and 'class="sentence-sheet"' in pending_read
assert 'id="story-studio" data-scene="finale"' in public_read
assert 'id="studio-reading-percent"' in public_read and 'class="studio-keepsake-actions"' in public_read
assert 'css/story-studio.css' in public_read and 'js/story-studio.js' in pending_read
assert 'css/story-studio.css' not in landing
assert 'id="story-studio" data-scene="access"' in private_page
assert 'class="studio-journey"' not in private_page and 'id="studio-focus"' not in private_page
print("Story Studio phase-specific UI, scoped resources and access boundary passed")
