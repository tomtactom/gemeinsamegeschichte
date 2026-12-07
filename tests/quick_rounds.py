"""Game variants and actual binary exports using a disposable test database."""
import http.cookiejar, urllib.request, urllib.parse, urllib.error, json, re, io, zipfile, time
from xml.etree import ElementTree
BASE='http://127.0.0.1:8080/'
def browser(): return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def jar(client):return next(h.cookiejar for h in client.handlers if isinstance(h,urllib.request.HTTPCookieProcessor))
def expire_session(client):
    for cookie in list(jar(client)):
        if cookie.name=='gemeinsamegeschichte_session':jar(client).clear(cookie.domain,cookie.path,cookie.name)
def raw(client,path,data=None,expected=200):
    try: r=client.open(BASE+path,data=None if data is None else urllib.parse.urlencode(data).encode(),timeout=10)
    except urllib.error.HTTPError as e:r=e
    with r:
        content=r.read()
        assert r.code==expected,(path,r.code,expected,content[:300])
        return content,r.geturl(),r.headers
def get(client,path): return raw(client,path)[0].decode()
def csrf(page):return re.search(r'name="csrf" value="([a-f0-9]{64})"',page).group(1)
def field(page,name):return re.search(r'name="'+name+r'" value="([^"]+)"',page).group(1)
def post(client,path,page,expected=200,**fields):
    result,url,_=raw(client,path,{'csrf':csrf(page),**fields},expected)
    return result.decode(),url

import html
def state(client,path):return json.loads(get(client,path+'&view=state'))
def add(client,path,page,**kw):return post(client,path,page,action='add',version=field(page,'version'),**kw)[0]
def create(mode,local=False,slots=3,rounds=2,deck='mixed'):
    owner=browser();page=get(owner,'create_story.php')
    page,url=post(owner,'create_story.php',page,quick_round='1',title='Schnellrunde '+mode,game_mode=mode,play_mode='local' if local else 'remote',round_slots=str(slots),rounds=str(rounds),prompt_deck=deck,player_name='Mika',is_private='1',participant_finish='1')
    path=url.split('/')[-1]
    assert path.startswith('story.php') and 'id="round-lobby"' in page and 'recovery-code' in page
    assert state(owner,path)['status']=='lobby'
    return owner,path,page
def invite(page):
    return html.unescape(re.search(r'data-copy-link="([^"]+&amp;key=[^"]+)"',page).group(1))
a,path,p=create('decision')
link=invite(p)
b,c=browser(),browser()
for client,name in [(b,'Alex'),(c,'Sam')]:
    p2=get(client,link);post(client,path,p2,action='round_join',player_name=name)
assert state(a,path)['round']['players']==[{'seat':1,'name':'Mika'},{'seat':2,'name':'Alex'},{'seat':3,'name':'Sam'}]
assert state(a,path)['canSubmit']==False
post(b,path,get(b,'create_story.php'),403,action='round_start')
post(a,path,get(a,path),action='round_start')
assert state(a,path)['canSubmit'] and not state(b,path)['canSubmit']
post(b,path,get(b,path),409,action='add',version='0',sentence='Zu früh.',sentence2='Noch einmal.')
assert not state(a,path)['decisionNeedsOptions']
add(a,path,get(a,path),sentence='Was war das?',sentence2='Ein Pinguin stand an der Tür!')
assert state(b,path)['canSubmit'] and not state(c,path)['canSubmit']
assert 'Was war das?' not in get(b,path)
add(b,path,get(b,path),sentence='Er trug einen Hut.',sentence2='Der Hut sprach.')
assert state(c,path)['decisionNeedsOptions']
add(c,path,get(c,path),sentence='Das erschreckte ihn.',sentence2='Der Hut flüsterte eine Adresse.',decision_a='Nachsehen',decision_b='Zu Hause bleiben')
assert state(a,path)['status']=='decision'
for client,choice in [(a,'2'),(b,'1'),(c,'1')]:
    p2=get(client,path);post(client,path,p2,action='decision_vote',version=field(p2,'version'),choice=choice)
assert state(a,path)['prompt']['items']==['Nachsehen']
add(a,path,get(a,path),sentence='Sie ging zur Adresse.',sentence2='Dort wartete ein Bus.',finish='1')
assert state(a,path)['status']=='completed'
p=get(a,path);assert 'Eure Geschichte ist fertig!' in p and 'Wer hat das geschrieben?' in p
sentence=re.search(r'<select name="sentence_id"><option value="(\d+)">',p).group(1)
guess=re.search(r'<select name="guess"><option value="([^"]+)"',p).group(1)
result=json.loads(post(a,path,p,action='author_guess',sentence_id=sentence,guess=guess)[0])
assert result=={'correct':True,'name':'Mika'}
raw(browser(),path+'&view=epub',expected=403)
def finale(client):return json.loads(get(client,path+'&view=finale_state'))
assert finale(a)['position']==-1 and finale(b)['host']==False
post(b,path,get(b,path),403,action='finale_move',move='start',revision='0')
assert json.loads(post(a,path,p,action='finale_move',move='start',revision='0')[0])['position']==0
assert finale(b)['position']==0
post(a,path,p,409,action='finale_move',move='next',revision='0')
assert json.loads(post(a,path,p,action='finale_move',move='next',revision='1')[0])['position']==1
assert finale(c)['position']==1
post(a,path,p,action='finale_move',move='end',revision='2')
assert finale(b)['position']==-1
raw(browser(),path+'&view=finale_state',expected=403)
admin=path.replace('story.php','admin.php');newp,newurl=post(a,admin,get(a,admin),action='restart_round')
newpath=newurl.split('/')[-1];assert newpath!=path and state(a,newpath)['round']['players']==state(a,path)['round']['players']
assert state(a,newpath)['status']=='lobby'
assert finale(b)['rematch']==True
_,again=post(a,admin,get(a,admin),action='restart_round');assert again.split('/')[-1]==newpath
_,joined=post(b,path,get(b,path),action='join_rematch');assert joined.split('/')[-1]==newpath
assert state(b,newpath)['round']['players'][1]['name']=='Alex'
print('Quick private lobby, ordered turns, sparse decision, final author guess and restart passed')
a,path,p=create('secret',local=True,slots=2,rounds=1)
post(a,path,p,action='round_start',player_1='Nora',player_2='Kim')
p=get(a,path);assert 'Nora ist an der Reihe.' in p
p=post(a,path,p,action='ready')[0]
motif=state(a,path)['prompt']['items'][0]
add(a,path,p,sentence='Ein Hahn krähte.',sentence2='Der Wecker fiel herunter!')
p=get(a,path);assert 'Kim ist an der Reihe.' in p and motif not in p
p=post(a,path,p,action='ready')[0]
add(a,path,p,sentence='Was war geschehen?',sentence2='Alle lachten!')
assert state(a,path)['status']=='completed'
p=get(a,path);assert motif not in p
result=json.loads(post(a,path,p,action='motif_review',seat='1')[0]);assert result['motif']==motif
p=post(a,path,p,action='mission_share',seat='1')[0]
challenge=field(p,'challenge')
result=json.loads(post(a,path,p,action='mission_guess',challenge=challenge,guess=motif)[0]);assert result['correct'] and result['answer']==motif
print('Named local handoffs, distinct mission privacy, guessing and automatic completion passed')
a,path,p=create('dice',local=True,slots=2,rounds=1,deck='emotion')
post(a,path,p,action='round_start',player_1='A',player_2='B')
post(a,path,get(a,path),action='ready')
assert len(state(a,path)['prompt']['items'])==1 and state(a,path)['prompt']['label']=='Dein Gefühl'
p=get(a,path);version=str(state(a,path)['version']);initial=state(a,path)['prompt'];assert initial['rerolls']==3
for n in [2,1,0]:
    prompt=json.loads(post(a,path,p,action='dice_reroll',version=version)[0]);assert prompt['rerolls']==n and state(a,path)['prompt']==prompt
post(a,path,p,409,action='dice_reroll',version=version)
print('Emotions integrated into the new dice deck')

a,path,p=create('classic',slots=2,rounds=2)
b=browser();post(b,path,get(b,invite(p)),action='round_join',player_name='Alex')
post(a,path,get(a,path),action='round_start')
p=get(a,path)
post(a,path,p,action='round_skip',expected_seat='1',expected_turn='0',expected_skip='0')
assert state(a,path)['round']['next']==2
post(a,path,p,action='round_skip',expected_seat='2',expected_turn='0',expected_skip='1')
assert state(a,path)['round']['next']==1
post(a,path,p,409,action='round_skip',expected_seat='1',expected_turn='0',expected_skip='0')
add(a,path,get(a,path),sentence='Ein Brief lag dort.',sentence2='Er öffnete ihn.')
post(a,path,get(a,path),409,action='add',version=str(state(a,path)['version']),sentence='Mein Entwurf bleibt.',sentence2='Noch ein Satz.')
print('Skip revision prevents replay after full rotation; waiting draft rejected safely')

# Passwordless access is scoped to the round; the persistent browser token is separate from PHP sessions.
owner,path,page=create('classic',slots=2,rounds=1)
assert 'name="admin_password"' not in get(owner,'create_story.php')
assert 'name="participation_password"' not in get(owner,'create_story.php')
backup=html.unescape(re.search(r'<code>([^<]+#recover=[a-f0-9]{64})</code>',page).group(1))
recovery=backup.split('#recover=')[1]
link=invite(page);assert recovery not in link
guest=browser();outsider=browser()
raw(outsider,path+'&view=state',expected=403)
guest_page,guest_url,_=raw(guest,link)
assert 'key=' not in guest_url and b'id="round-lobby"' in guest_page
post(guest,path,guest_page.decode(),action='round_join',player_name='Alex')
for client in [owner,guest]:
    token=next(c for c in jar(client) if c.name=='gg_player_v1')
    assert token.expires>time.time()+86400 and token.has_nonstandard_attr('HttpOnly')
    expire_session(client)
assert state(owner,path)['round']['players'][0]['name']=='Mika'
assert state(guest,path)['round']['players'][1]['name']=='Alex'
assert 'Meine Spielrunden' in get(owner,'index.php') and 'Meine Spielrunden' in get(guest,'index.php')
assert 'Schnellrunde classic' not in get(outsider,'index.php') or 'Meine Spielrunden' not in get(outsider,'index.php')
admin=path.replace('story.php','admin.php')
post(guest,admin,get(guest,admin),403,action='delete_story',confirm_delete='1')
post(owner,admin,get(owner,admin),422,action='delete_story')
post(owner,path,get(owner,path),action='round_start')
add(owner,path,get(owner,path),sentence='Ein Brief lag dort.',sentence2='Er öffnete ihn.')
expire_session(guest)
assert state(guest,path)['canSubmit']
add(guest,path,get(guest,path),sentence='Darin lag eine Karte.',sentence2='Alle lachten!')
assert state(owner,path)['status']=='completed'
# The private backup restores administration only. The invite does not grant deletion.
new_owner=browser()
post(new_owner,admin,get(new_owner,admin),action='recover_owner',recovery=recovery)
post(owner,admin,get(owner,admin),403,action='delete_story',confirm_delete='1')
post(outsider,admin,get(outsider,admin),403,action='recover_owner',recovery=recovery)
expire_session(new_owner)
assert 'Geschichte löschen' in get(new_owner,admin)
post(new_owner,admin,get(new_owner,admin),action='delete_story',confirm_delete='1')
for client in [owner,guest,new_owner,outsider]:
    raw(client,path+'&view=state',expected=404)
print('Passwordless identity, invitation-only access, PHP session recovery, separated ownership, one-time backup and confirmed deletion passed')
# New rounds ignore legacy visibility flags; only unanimous finale consent can publish.
owner=browser();p=get(owner,'create_story.php')
p,url=post(owner,'create_story.php',p,quick_round='1',title='Öffentlich mit Einladungslink',play_mode='remote',round_slots='2',rounds='1',is_private='0')
path=url.split('/')[-1];link=invite(p);guest=browser();outsider=browser()
raw(outsider,path+'&view=state',expected=403)
post(owner,path,p,403,action='finale_preferences',publication='1',cover='1')
post(outsider,path,get(outsider,'create_story.php'),403,action='round_join',player_name='Fremd')
post(guest,path,get(guest,link),action='round_join',player_name='Alex')
post(owner,path,get(owner,path),action='round_start')
add(owner,path,get(owner,path),sentence='Hallo Welt.',sentence2='Ein Brief kam an.')
add(guest,path,get(guest,path),sentence='Er öffnete den Brief.',sentence2='Alle lachten!')
raw(outsider,path+'&view=state',expected=403)
def prefs(client,path):return json.loads(get(client,path+'&view=preferences_state'))
def vote(client,path,**kw):return post(client,path,get(client,path),action='finale_preferences',**kw)[0]
assert 'Öffentlich mit Einladungslink' not in get(outsider,'index.php')
assert 'id="finale-preferences"' in get(owner,path)
assert prefs(owner,path)['total']==2 and not prefs(owner,path)['public'] and not prefs(owner,path)['cover']
assert len(prefs(owner,path)['own'])==1 and len(prefs(guest,path)['own'])==1
post(outsider,path,get(outsider,'create_story.php'),403,action='finale_preferences',publication='1',cover='1')
post(owner,path,get(owner,path),403,action='cover_refresh')
vote(owner,path,publication='1',cover='1')
vote(owner,path,publication='1',cover='1')
assert prefs(owner,path)['publication']['submitted']==1 and not prefs(owner,path)['public']
assert list(prefs(owner,path)['own'].values())[0]['publication']==1
assert list(prefs(guest,path)['own'].values())[0]['publication']==0
vote(guest,path,publication='0',cover='1')
assert not prefs(guest,path)['public'] and prefs(guest,path)['cover']
assert 'id="share-story"' not in get(owner,path)
raw(outsider,path+'&view=image',expected=404)
assert json.loads(post(owner,path,get(owner,path),action='cover_refresh')[0])['available']==False
# Seed a real raster only in the disposable test DB; no API credential or network needed.
import subprocess
sid=int(path.split('story_id=')[1])
subprocess.run(['php','-r','require "inc/db_connect.php"; $db=connect_database(); if($db->query("SELECT DATABASE() AS db")->fetch_assoc()["db"]!=="stories_test")exit(2); $db->execute_query("INSERT INTO story_images(story_id,mime,image,source_url) VALUES (?,?,?,?)",[(int)$argv[1],"image/png",file_get_contents("assets/icon-192.png"),"https://pixabay.com/"]);',str(sid)],check=True)
image,_,headers=raw(owner,path+'&view=image')
assert headers['Content-Type']=='image/png' and image.startswith(b'\x89PNG')
raw(outsider,path+'&view=image',expected=404)
assert json.loads(post(owner,path,get(owner,path),action='cover_refresh')[0])['available']==True
vote(guest,path,publication='1')
assert prefs(owner,path)['public'] and prefs(owner,path)['cover']
assert state(outsider,path)['status']=='completed' and not state(outsider,path)['canSubmit']
assert 'Öffentlich mit Einladungslink' in get(outsider,'index.php') and 'id="share-story"' in get(outsider,path)
assert path in get(outsider,'sitemap.php')
vote(owner,path,publication='0',cover='0')
assert not prefs(owner,path)['public'] and not prefs(owner,path)['cover']
raw(outsider,path+'&view=state',expected=403)
assert 'Öffentlich mit Einladungslink' not in get(outsider,'index.php')
assert path not in get(outsider,'sitemap.php')
post(owner,path,get(owner,path),403,action='cover_refresh')
image,_,headers=raw(owner,path+'&view=image')
assert headers['Content-Type'].startswith('image/svg+xml')
subprocess.run(['php','-r','require "inc/db_connect.php"; $db=connect_database(); if($db->query("SELECT DATABASE() AS db")->fetch_assoc()["db"]!=="stories_test")exit(2); if($db->execute_query("SELECT COUNT(*) AS n FROM story_images WHERE story_id=?",[(int)$argv[1]])->fetch_assoc()["n"]!=0)exit(3);',str(sid)],check=True)
print('Unanimous, independent publication and cover opt-ins, private image access, duplicate votes and revocation passed')

# Local decisions count each named seat separately.
owner,path,page=create('classic',local=True,slots=2,rounds=1)
post(owner,path,page,action='round_start',player_1='Nora',player_2='Kim')
p=post(owner,path,get(owner,path),action='ready')[0]
add(owner,path,p,sentence='Es war Nacht.',sentence2='Der Mond leuchtete.')
p=post(owner,path,get(owner,path),action='ready')[0]
add(owner,path,p,sentence='Kim sah die Sterne.',sentence2='Die Tür öffnete sich.')
assert prefs(owner,path)['total']==2
vote(owner,path,seat='1',publication='1',cover='1')
assert not prefs(owner,path)['public'] and not prefs(owner,path)['cover']
post(owner,path,get(owner,path),403,action='finale_preferences',seat='3',publication='1')
vote(owner,path,seat='2',publication='1',cover='0')
assert prefs(owner,path)['public'] and not prefs(owner,path)['cover']
print('Shared-device decisions counted once per named seat')
