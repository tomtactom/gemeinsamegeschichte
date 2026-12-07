"""Game variants and actual binary exports using a disposable test database."""
import http.cookiejar, urllib.request, urllib.parse, urllib.error, json, re, io, zipfile, time
from xml.etree import ElementTree
BASE='http://127.0.0.1:8080/'
def browser(): return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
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

def legacy_public_fixture(path):
    import subprocess
    sid=int(path.split('story_id=')[1])
    subprocess.run(['php','-r','require "inc/db_connect.php"; $db=connect_database(); if($db->query("SELECT DATABASE() AS db")->fetch_assoc()["db"]!=="stories_test")exit(2); $db->execute_query("UPDATE stories SET is_private=0,access_key=NULL WHERE id=? AND owner_writer IS NULL",[(int)$argv[1]]);',str(sid)],check=True)

def create(mode,local=False,private=False,quorum=2):
    owner=browser();page=get(owner,'create_story.php')
    _,url=post(owner,'create_story.php',page,title='Modustest '+mode,game_mode=mode,decision_quorum=str(quorum),play_mode='local' if local else 'remote',local_count='2',admin_password='test-admin-123',participant_finish='1',is_private='1' if private else '0')
    path=url.split('/')[-1].replace('admin.php','story.php')
    if not private: legacy_public_fixture(path)
    return owner,path
def state(client,path): return json.loads(get(client,path+'&view=state'))
def add(client,path,page,**kw): return post(client,path,page,action='add',version=field(page,'version'),**kw)[0]
a,path=create('reverse');b=browser()
p=add(a,path,get(a,path),sentence='Der Schlüssel verschwand.',sentence2='Das war das Ende.')
q=get(b,path)
assert 'Der Schlüssel verschwand.' in q and 'Das war das Ende.' not in q
q=add(b,path,q,sentence='Ein Brief kam an.',sentence2='Sie öffnete die Tür.',finish='1')
p=post(a,path,get(a,path),action='suggest',suggestion='Rückwärts A')[0]
q=post(b,path,get(b,path),action='suggest',suggestion='Rückwärts B')[0]
assert q.index('Ein Brief kam an.')<q.index('Sie öffnete die Tür.')<q.index('Der Schlüssel verschwand.')<q.index('Das war das Ende.')
for fmt in ['pdf','epub']:
    data,_,headers=raw(a,path+'&view='+fmt)
    assert 'attachment' in headers['Content-Disposition']
    if fmt=='pdf':assert data.startswith(b'%PDF-1.4') and data.rstrip().endswith(b'%%EOF')
    else:
        z=zipfile.ZipFile(io.BytesIO(data));assert z.testzip() is None and z.namelist()[0]=='mimetype' and z.read('mimetype')==b'application/epub+zip'
        x=ElementTree.fromstring(z.read('EPUB/story.xhtml'));text=' '.join(x.itertext());assert text.index('Ein Brief kam an.')<text.index('Das war das Ende.')
p=get(a,path)
candidate=field(p,'candidate')
ballot=p
p=post(a,path,ballot,action='title_vote',candidate=candidate)[0]
assert '1 Stimme' in p
p=post(a,path,ballot,action='title_vote',candidate=candidate)[0]
assert '2 Stimmen' not in p
assert 'id="share-story"' in p
print('Reverse order, actual PDF/EPUB ZIP and idempotent title vote passed')

a,path=create('decision',quorum=3);b=browser();third=browser()
p=get(a,path)
invalid,_=post(a,path,p,expected=422,action='add',version=field(p,'version'),sentence='Ein Brief lag dort.',sentence2='Sie sah ihn.',decision_a='Öffnen',decision_b='Öffnen')
assert 'Ein Brief lag dort.' in invalid and 'Sie sah ihn.' in invalid and state(a,path)['version']==0
p=add(a,path,invalid,sentence='Ein Brief lag dort.',sentence2='Sie sah ihn.',decision_a='Öffnen',decision_b='Verstecken')
assert 'id="decision-round"' in p and state(a,path)['status']=='decision'
q=get(b,path);v=field(q,'version')
p=post(a,path,p,action='decision_vote',version=v,choice='2')[0]
assert state(a,path)['decisionProgress']['submitted']==1
q=post(b,path,q,action='decision_vote',version=v,choice='2')[0]
assert state(b,path)['status']=='decision' and state(b,path)['decisionProgress']['total']==3
post(third,path,get(third,path),action='decision_vote',version=v,choice='1')
q=get(b,path)
assert state(b,path)['status']=='ongoing' and state(b,path)['prompt']['items']==['Verstecken']
q=add(b,path,q,sentence='Sie versteckte ihn.',sentence2='Das Licht erlosch.',finish='1')
assert state(b,path)['status']=='titles'
print('Remote decision round and selected direction passed')

a,path=create('decision',local=True);p=get(a,path)
p=post(a,path,p,action='ready')[0]
p=add(a,path,p,sentence='Der Tag begann.',sentence2='Ein Vogel sang.',decision_a='Reisen',decision_b='Bleiben')
v=field(p,'version');seat=field(p,'seat_token')
p=post(a,path,p,action='decision_vote',version=v,seat_token=seat,choice='1')[0]
assert state(a,path)['decisionProgress']['submitted']==1
post(a,path,p,expected=409,action='decision_vote',version=v,seat_token=seat,choice='2')
admin_path=path.replace('story.php','admin.php')
post(a,admin_path,get(a,admin_path),action='reset_device')
b=browser();p=get(b,path)
assert 'Gemeinsames Gerät verbinden' in p
p=post(b,path,p,action='ready')[0]
p=post(b,path,p,action='decision_vote',version=v,seat_token=field(p,'seat_token'),choice='2')[0]
assert state(b,path)['status']=='ongoing' and state(b,path)['handoff']
p=post(b,path,p,action='ready')[0]
assert state(b,path)['prompt']['items']==['Reisen']
print('Local voting, stale seat rejection, tie and handoff passed')

for mode,label in [('dice','Deine Story Dice'),('secret','Deine geheime Mission'),('emotion','Deine emotionale Stimmung')]:
    a,path=create(mode);b=browser();s=state(a,path)
    assert s['prompt']['label']==label and len(s['prompt']['items'])==(3 if mode=='dice' else 1)
    assert state(a,path)['prompt']==s['prompt']
    add(a,path,get(a,path),sentence='Etwas geschah.',sentence2='Ein Fenster öffnete sich.')
    assert state(a,path)['prompt'] is None and state(b,path)['prompt']['label']==label
    assert 'game_seed' not in state(b,path)
    add(b,path,get(b,path),sentence='Der Wind trug einen Brief herein.',sentence2='Sie lächelte.',finish='1')
    post(a,path,get(a,path),action='suggest',suggestion='Perspektive A')
    post(b,path,get(b,path),action='suggest',suggestion='Perspektive B')
    p=get(a,path)
    assert 'Der Wind trug einen Brief herein.' in p
    if mode=='secret':
        assert 'id="motif-review-form"' in p
        assert s['prompt']['items'][0] not in p
        reveal=json.loads(post(a,path,p,action='motif_review')[0])
        assert reveal['motif']==s['prompt']['items'][0]
        stranger=browser();page=get(stranger,path)
        assert 'id="motif-review-form"' not in page
        raw(stranger,path,{'csrf':csrf(get(stranger,'create_story.php')),'action':'motif_review'},expected=403)
print('Dice, personal motives, emotion prompts, full finale and waiting privacy passed')

a,path=create('classic',private=True)
raw(browser(),path+'&view=pdf',expected=403)
raw(browser(),path+'&view=epub',expected=403)
raw(a,path+'&view=pdf',expected=403)
print('Private and unfinished export authorization passed')

a,path=create('decision',quorum=4);b=browser();p=get(a,path)
p=add(a,path,p,sentence='Eine Karte fiel heraus.',sentence2='Sie zögerte.',decision_a='Lesen',decision_b='Ablegen')
assert 'Sie zögerte.' in p and 'Eine Karte fiel heraus.' not in p
admin_path=path.replace('story.php','admin.php')
adm=get(a,admin_path);v=field(adm,'version')
post(b,admin_path,get(b,admin_path),expected=403,action='resolve_decision',choice='1',version=v)
post(a,admin_path,adm,expected=409,action='resolve_decision',choice='1',version='0')
post(a,admin_path,adm,action='resolve_decision',choice='1',version=v)
assert state(b,path)['prompt']['items']==['Lesen']
add(b,path,get(b,path),sentence='Sie las die Karte.',sentence2='Das Rätsel war gelöst.',finish='1')
post(a,admin_path,get(a,admin_path),action='reveal_titles')
assert state(b,path)['status']=='completed'
print('Stalled decision and missing title recovery, stale version and admin authorization passed')
