# Put the anonymised pages in place as /wow/sample's (resources/sample/wow). Run after anon.py, from the
# repo root, with the four pages it wrote:
#   python tools/app-pictures/sample.py <3v3 card>.html <shuffle>.html improve-<id>.html comp-<id>.html
# The 3v3's play buttons open the sample timeline at their moment, so take watch.html from the same game
# (watchsample.php). A play button of any other game has no page to open here, so it stops being a link.
import re, sys

ANON, TO = 'storage/app/app-pictures/anon/', 'resources/sample/wow/'
card = sys.argv[1][:-5]
WATCH = re.compile(r'<a\b([^>]*?) href="watch-([0-9a-f]{32})\.html(#[^"]*)?"([^>]*)>(.*?)</a>', re.S)

def link(m):
    if m.group(2) == card:
        return f'<a{m.group(1)} href="watch{m.group(3) or ""}"{m.group(4)}>{m.group(5)}</a>'
    return f'<span{m.group(1)} title="Opens the timeline at this moment in the app">{m.group(5)}</span>'

for src, name in zip(sys.argv[1:], ['game', 'shuffle', 'improve', 'comp']):
    text = WATCH.sub(link, open(ANON + src, encoding='utf-8').read())
    # Tab presses are counted against the player's own game; nobody's presses here are.
    text = re.sub(r'CARD_GAME = [^;]*;', 'CARD_GAME = null;', text)
    left = re.findall(r'href="((?!https?:|#|watch(?:#|"))[^"]*)"', text)
    open(TO + name + '.html', 'w', encoding='utf-8', newline='\n').write(text)
    print(name, len(text) // 1024, 'KB;', 'links that lead nowhere here:', sorted(set(left)) or 'none')
