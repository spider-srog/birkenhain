"""
Bereitet die Importdatei der Umzugsplanung (/intern/?seite=umzug-import) auf.

Quellen:
  --rem          SQLite-Auszug aus der GaraioREM-Sicherung (pg_dump, Format
                 custom). Erzeugen mit:  pip install pgdumplib openpyxl
                 python3 scripts/umzug-aufbereiten.py --dump Backup.bak ...
  --spiegel      Mieterspiegel (Integrated Report) der Liegenschaft 1006, xlsx
  --liste1820    Mieterliste Islerenstrasse 18/20, xlsx

Ausgabe: JSON mit «haushalte» und «zielwohnungen». Die Datei enthält
Personendaten — sie gehört nicht ins Repository, sondern wird im Bereich
hochgeladen und danach gelöscht.
"""
import argparse, sqlite3, json, re, datetime, openpyxl
from collections import defaultdict

ap = argparse.ArgumentParser()
ap.add_argument('--dump', help='GaraioREM-Sicherung (pg_dump -Fc)')
ap.add_argument('--rem', default='/tmp/rem.sqlite', help='SQLite-Auszug (wird aus --dump erzeugt)')
ap.add_argument('--spiegel', required=True)
ap.add_argument('--liste1820', required=True)
ap.add_argument('--stand', default=datetime.date.today().isoformat())
ap.add_argument('--aus', default='umzug-import.json')
arg = ap.parse_args()

TABELLEN = ['haeuser', 'objekte', 'mietvertraege', 'mietverhaeltnisse', 'personen', 'adressen',
            'solidarmieter_vertraege', 'code_tabellen', 'mietzinse', 'mietzins_komponenten']
if arg.dump:
    import pgdumplib
    dump = pgdumplib.load(arg.dump)
    ziel = sqlite3.connect(arg.rem)
    for e in dump.entries:
        if e.desc != 'TABLE' or e.namespace != 'public' or e.tag not in TABELLEN:
            continue
        spalten = []
        for zeile in re.search(r'\((.*)\);', e.defn, re.S).group(1).split('\n'):
            zeile = zeile.strip().rstrip(',')
            if zeile and not zeile.upper().startswith(('CONSTRAINT', 'PRIMARY', 'UNIQUE', 'CHECK')):
                spalten.append(zeile.split()[0].strip('"'))
        ziel.execute(f'DROP TABLE IF EXISTS "{e.tag}"')
        ziel.execute(f'CREATE TABLE "{e.tag}" (' + ','.join(f'"{s}"' for s in spalten) + ')')
        for z in dump.table_data(e.namespace, e.tag):
            ziel.execute(f'INSERT INTO "{e.tag}" VALUES (' + ','.join('?' * len(spalten)) + ')',
                         [None if v is None else str(v) for v in z])
    ziel.commit()

HEUTE = arg.stand
db = sqlite3.connect(arg.rem); db.row_factory = sqlite3.Row
q = lambda s, *a: db.execute(s, a).fetchall()

codes = json.loads(q("select records from code_tabellen where name='objekt_art'")[0][0])['objekt_art']
art_name = {k: v['bezeichnung_de'] for k, v in codes.items()}
art_kat = {k: v.get('objekt_kategorie_cd') for k, v in codes.items()}
stock = {k: v['bezeichnung_de'] for k, v in json.loads(q("select records from code_tabellen where name='stockwerk'")[0][0])['stockwerk'].items()}
zivil = {k: v['bezeichnung_de'] for k, v in json.loads(q("select records from code_tabellen where name='zivilstand'")[0][0])['zivilstand'].items()}

def clean(s): return re.sub(r'\s+', ' ', (s or '')).strip()
def tag(d): return None if not d else str(d)[:10]
def plus1(d):
    return (datetime.date.fromisoformat(d) + datetime.timedelta(days=1)).isoformat()

def kontakte(pid):
    r = q("select kommunikation from personen where id=?", pid)
    tel, mail = [], []
    if r and r[0][0]:
        for k in json.loads(r[0][0]):
            a = clean(k.get('adresse'))
            if not a: continue
            (tel if k.get('typ') == 1 else mail if k.get('typ') == 3 else []).append(a)
    return tel, mail

def person(pid):
    p = q("select id,name,vorname,geburtsdatum,zivilstand_cd,typ_cd from personen where id=?", pid)[0]
    tel, mail = kontakte(pid)
    return {'name': clean(f"{p['vorname'] or ''} {p['name'] or ''}"), 'nachname': clean(p['name']), 'vorname': clean(p['vorname']),
            'geburtsjahr': int(p['geburtsdatum'][:4]) if p['geburtsdatum'] else None,
            'zivilstand': zivil.get(p['zivilstand_cd'] or '', ''), 'juristisch': p['typ_cd'] == 'J', 'tel': tel, 'mail': mail}

def aktueller_vertrag(oid):
    r = q("""select mv.*, mvh.kuendigung_per from mietverhaeltnisse mvh join mietvertraege mv on mv.id=mvh.mietvertrag_id
        where mvh.objekt_id=? and mv.aasm_state in ('aktiviert','gekuendigt') and mv.mietbeginn<=? and (mv.haftung_bis is null or mv.haftung_bis>=?)
        order by mv.mietbeginn desc limit 1""", oid, HEUTE, HEUTE)
    return r[0] if r else None

def kuenftiger_vertrag(oid):
    r = q("""select mv.mietbeginn from mietverhaeltnisse mvh join mietvertraege mv on mv.id=mvh.mietvertrag_id
        where mvh.objekt_id=? and mv.aasm_state in ('aktiviert','validiert','in_erfassung') and mv.mietbeginn>? and mv.type='Mietvertrag'
        order by mv.mietbeginn limit 1""", oid, HEUTE)
    return r[0]['mietbeginn'] if r else None

def miete(oid):
    mz = q("select id,nettomiete,m2_gesamt from mietzinse where objekt_id=? and gueltig_ab<=? order by gueltig_ab desc limit 1", oid, HEUTE)
    if not mz: return None, None
    nk = sum(float(r[0]) for r in q("select nettobetrag from mietzins_komponenten where mietzins_id=?", mz[0]['id']))
    return round(float(mz[0]['nettomiete']) + nk), (float(mz[0]['m2_gesamt']) if mz[0]['m2_gesamt'] else None)

def personen_vertrag(mv):
    ps = [person(mv['hauptmieter_id'])]
    for s in q("select solidarmieter_id from solidarmieter_vertraege where mietvertrag_id=? order by positions_nr", mv['id']):
        ps.append(person(s[0]))
    return ps

# --- Mieterspiegel 1006 --------------------------------------------------
wb = openpyxl.load_workbook(arg.spiegel, data_only=True)
ws = wb.worksheets[0]
spiegel = [r for r in ws.iter_rows(min_row=7, values_only=True) if r[0]]
neben = defaultdict(list)
for r in spiegel:
    if r[2] != 'Wohnung' and r[1]:
        neben[clean(r[1])].append(r[2] if r[2] != 'Abstellplatz aussen' else 'Abstellplatz')

haushalte = []
for r in spiegel:
    if r[2] != 'Wohnung' or clean(r[1]) in ('Leerstand', ''):
        continue
    ref = r[0]
    o = q("select o.id, h.nummer, a.strasse from objekte o join haeuser h on h.id=o.haus_id join adressen a on a.id=h.adresse_id where o.referenz=?", ref)[0]
    mv = aktueller_vertrag(o['id'])
    ps = personen_vertrag(mv) if mv else []
    tel = [t for p in ps for t in p['tel']]
    mail = []
    for p in ps:
        for m in p['mail']:
            if m.lower() not in [x.lower() for x in mail]: mail.append(m)
    nat = [p for p in ps if not p['juristisch']]
    gemeinde = any(p['juristisch'] for p in ps)
    nb = neben.get(clean(r[1]), [])
    nb_txt = ', '.join(f"{n}× {k}" if n > 1 else k for k, n in sorted({k: nb.count(k) for k in nb}.items()))
    haushalte.append({
        'schluessel': f"{ref}#{mv['id'] if mv else ''}",
        'liegenschaft': 'Islerenstrasse (1006)',
        'verwaltung': 'Real North AG',
        'adresse': o['strasse'],
        'geschoss': r[3] or '',
        'wohnung': ref,
        'zimmer': f"{r[5]:g}" if r[5] else '',
        'flaeche': f"{r[8]:g}" if r[8] else '',
        'miete': f"{r[9]:.0f}" if r[9] else '',
        'mieter': clean(ps[0]['name']) if ps else clean(r[1]),
        'weitere': ', '.join(p['name'] for p in ps[1:]),
        'personen_vertrag': '; '.join(p['name'] + (f" ({p['geburtsjahr']})" if p['geburtsjahr'] else '') + (f", {p['zivilstand']}" if p['zivilstand'] else '') for p in nat),
        'telefon': ', '.join(dict.fromkeys(tel)),
        'email': '; '.join(mail),
        'mieter_seit': r[4].date().isoformat() if r[4] else '',
        'befristet_bis': (tag(mv['befristet_bis']) or '') if mv else '',
        'gekuendigt_per': tag(mv['haftung_bis'] or mv['kuendigung_per']) if mv and mv['aasm_state'] == 'gekuendigt' else '',
        'nebenobjekte': nb_txt,
        'einwendung': None,
        'hinweis': 'Mieterin ist die Gemeinde Rudolfstetten; wer dort wohnt, klärt die Gemeinde.' if gemeinde else '',
    })

# --- Islerenstrasse 18/20 --------------------------------------------------
wb2 = openpyxl.load_workbook(arg.liste1820, data_only=True)
nb18 = defaultdict(list)
for r in wb2['Nebenobjekte'].iter_rows(min_row=5, values_only=True):
    if r[3]: nb18[clean(r[3])].append(clean(r[1]))
for r in wb2['Wohnungen'].iter_rows(min_row=5, values_only=True):
    if not r[0]: continue
    haus, geschoss, whg, nr, name, partner, t1, t2, mail, einw, anw, bem = r
    m = re.match(r'(\d(?:\.\d)?)', whg or '')
    nb = []
    for n in [name] + [x.strip() for x in (partner or '').split(',')]:
        nb += nb18.get(clean(n), [])
    hinweis = []
    if 'Attika' in (whg or ''): hinweis.append('Attikawohnung')
    if anw == 'ja': hinweis.append('An der Besprechung vom 23.10.2026 anwesend')
    if bem: hinweis.append(clean(bem))
    haushalte.append({
        'schluessel': f"I18-20#{nr}",
        'liegenschaft': 'Islerenstrasse 18/20',
        'verwaltung': 'Sturzenegger Immobilien AG',
        'adresse': haus,
        'geschoss': geschoss,
        'wohnung': clean(whg),
        'zimmer': m.group(1) if m else '',
        'flaeche': '', 'miete': '',
        'mieter': clean(name),
        'weitere': clean(partner),
        'personen_vertrag': '',
        'telefon': ', '.join(x for x in [clean(t1), clean(t2)] if x),
        'email': clean(mail),
        'mieter_seit': '', 'befristet_bis': '', 'gekuendigt_per': '',
        'nebenobjekte': ', '.join(dict.fromkeys(nb)),
        'einwendung': einw == 'ja',
        'hinweis': '. '.join(hinweis) + ('.' if hinweis else ''),
    })

# --- Zielwohnungen -----------------------------------------------------------
ziel = []
# Ziel-Liegenschaften: die der Real North AG ausser 1006 (Abbruch) und 1008 (verkauft).
# Nicht dabei: Birkenweg (2002), Saland (2003), USA (2005), Musterbuchhaltungen 999x.
ve_ok = {'356': 'Staldenrain (1001)', '357': 'Corneliaweg 4 (1002)', '358': 'Chörenmatt (1003)', '360': 'Habsburg Zentrum (1004)',
         '361': 'Mutschellen Wohnen (1005)', '363': 'Rennweg (1007)'}
rows = q("""select o.*, h.verwaltungseinheit_id ve, a.strasse, a.plz, a.ort from objekte o join haeuser h on h.id=o.haus_id
    join adressen a on a.id=h.adresse_id where h.verwaltungseinheit_id in (%s) order by o.referenz""" % ','.join("'%s'" % v for v in ve_ok))
for o in rows:
    if art_kat.get(o['objekt_art_cd']) != '1': continue
    if o['gueltig_bis'] and o['gueltig_bis'] < HEUTE: continue
    mv = aktueller_vertrag(o['id'])
    kuenftig = kuenftiger_vertrag(o['id'])
    brutto, m2 = miete(o['id'])
    if mv is None:
        status, frei_ab, seit = ('vermietet_ab', kuenftig, '') if kuenftig else ('leer', '', '')
    elif mv['aasm_state'] == 'gekuendigt' or mv['kuendigung_per']:
        status, frei_ab, seit = 'gekuendigt', plus1(tag(mv['haftung_bis'] or mv['kuendigung_per'])), ''
    elif mv['befristet_bis']:
        status, frei_ab, seit = 'befristet', plus1(tag(mv['befristet_bis'])), ''
    else:
        # Mieter seit: frühester Beginn derselben Hauptmieterin auf diesem Objekt (Nachträge)
        s = q("""select min(mv.mietbeginn) from mietverhaeltnisse mvh join mietvertraege mv on mv.id=mvh.mietvertrag_id
            where mvh.objekt_id=? and mv.hauptmieter_id=?""", o['id'], mv['hauptmieter_id'])[0][0]
        status, frei_ab, seit = 'belegt', '', tag(s)
    ziel.append({
        'schluessel': o['referenz'],
        'liegenschaft': ve_ok[o['ve']],
        'adresse': f"{o['strasse']}, {o['plz']} {o['ort']}",
        'geschoss': stock.get(o['stockwerk_cd'] or '', o['stockwerk_cd'] or ''),
        'objektart': art_name.get(o['objekt_art_cd'], ''),
        'zimmer': f"{float(o['zimmer']):g}" if o['zimmer'] else '',
        'flaeche': f"{m2:g}" if m2 else '',
        'miete': str(brutto) if brutto else '',
        'status': status,
        'frei_ab': frei_ab or '',
        'belegt_seit': seit or '',
    })

out = {'stand': HEUTE, 'quelle': f'GaraioREM und Mieterspiegel 1006 (Stand {HEUTE}), Mieterliste Islerenstrasse 18/20', 'haushalte': haushalte, 'zielwohnungen': ziel}
json.dump(out, open(arg.aus, 'w'), ensure_ascii=False, indent=1)
print(f'{len(haushalte)} Haushalte, {len(ziel)} Zielwohnungen -> {arg.aus}')
