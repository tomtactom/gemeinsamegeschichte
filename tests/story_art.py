from pathlib import Path
import xml.etree.ElementTree as ET
files=list(Path('assets/story-art').glob('*.svg'))
assert len(files)==16
for file in files:
    root=ET.parse(file).getroot()
    assert root.tag=='{http://www.w3.org/2000/svg}svg' and root.attrib['viewBox']=='0 0 240 176'
    assert file.stat().st_size<12000
    for element in root.iter():
        assert element.tag.split('}')[-1] in {'svg','g','path','rect','circle','ellipse'}
        assert not any(key.startswith('on') or 'href' in key for key in element.attrib)
    assert str(file) in Path('sw.js').read_text()
print('16 local, valid, script-free SVG illustrations and offline cache entries verified')
