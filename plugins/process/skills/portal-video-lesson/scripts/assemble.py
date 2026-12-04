"""Монтаж: сегменты записей + озвучка по меткам + субтитры → out/<lesson.out>.mp4 (1080p) и .srt.

Порядок — PLAYLIST. Фраза k сегмента ставится на метку marks[k] (момент, когда скрипт дошёл до действия),
без метки — сразу после предыдущей. Видео короче голоса — держим последний кадр.
"""
import json, os, subprocess, sys
from pathlib import Path

# папка урока: narration.json, audio/, raw/, out/
ROOT = Path(os.environ['LESSON_DIR']); RAW = ROOT / 'raw'; AUD = ROOT / 'audio'; OUT = ROOT / 'out'; TMP = OUT / 'tmp'
TMP.mkdir(parents=True, exist_ok=True)
T = json.loads((AUD / 'timings.json').read_text(encoding='utf-8'))
# урок: lesson.json — {"out": "имя файла", "playlist": [["запись", "сцена"], …]}; запись — raw/<запись>.webm + .json
_L = json.loads((ROOT / 'lesson.json').read_text(encoding='utf-8'))
PLAYLIST = [tuple(x) for x in _L['playlist']]
OUTNAME = _L.get('out') or 'lesson'
FPS = 25; GAP = 0.35; TAIL = 0.7; HEAD = 0.25

def run(*a): subprocess.run(a, check=True)
def dur(f): return float(subprocess.check_output(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', str(f)]).decode())

subs, clips, t_global = [], [], 0.0
for n, (rec, scene) in enumerate(PLAYLIST):
    segs = json.loads((RAW / f'{rec}.json').read_text(encoding='utf-8'))
    seg = next(s for s in segs if s['scene'] == scene)
    nxt = [s for s in segs if s['scene'] == scene and s['from'] > seg['from']]
    # для s07 два сегмента в разных записях: диапазон фраз — до начала следующего сегмента сцены в плейлисте
    later = [json.loads((RAW / f'{r}.json').read_text(encoding='utf-8')) for r, sc in PLAYLIST[n + 1:] if sc == scene]
    stop_at = min([s['from'] for ss in later for s in ss if s['scene'] == scene] + [len(T[scene]['sentences'])])
    sents = list(range(seg['from'], stop_at))
    marks = {int(k): v for k, v in (seg.get('marks') or {}).items()}
    place, t = {}, 0.0
    for k in sents:
        s = T[scene]['sentences'][k]; L = s['end'] - s['start']
        if k in marks: p = max(marks[k], t)
        elif not marks: p = s['start'] - T[scene]['sentences'][seg['from']]['start']   # слайды: план озвучки
        else: p = t
        place[k] = (p + HEAD, L); t = p + L + GAP
    vlen = seg['end'] - seg['start']
    # хвост без голоса длиннее 2,5 с — обрезаем
    last_end = max(p + L for p, L in place.values())
    if vlen > last_end + 2.5: vlen = last_end + 1.8
    # долгие беззвучные действия (> 6 с между фразами) — ускоряем до ~1/3, следующие фразы сдвигаем
    speed = []  # (начало, конец, во сколько раз) во времени исходного видео сегмента
    order = sorted(place)
    for a_, b_ in zip(order, order[1:]):
        g0, g1 = place[a_][0] + place[a_][1] + 0.8, place[b_][0] - 0.8
        if g1 - g0 > 5.0:
            speed.append((g0, g1, min(6.0 if g1 - g0 > 15 else 3.5, (g1 - g0) / 3.0)))
    def remap(t):  # исходное время сегмента → время после ускорений
        out = t
        for g0, g1, f in speed:
            if t >= g1: out -= (g1 - g0) * (1 - 1 / f)
            elif t > g0: out -= (t - g0) * (1 - 1 / f)
        return out
    place = {k: (remap(p), L) for k, (p, L) in place.items()}
    vnew = remap(vlen)
    D = max(vnew, max(p + L for p, L in place.values()) + TAIL)
    clip = TMP / f'{n:02d}-{rec}-{scene}.mp4'
    inputs, filt, labels = [], [], []
    for i, k in enumerate(sents):
        inputs += ['-i', str(AUD / f'{scene}_{k:02d}.wav')]
        ms = int(place[k][0] * 1000); filt.append(f'[{i + 1}:a]adelay={ms}|{ms}[a{i}]'); labels.append(f'[a{i}]')
    filt.append(f"{''.join(labels)}amix=inputs={len(labels)}:normalize=0,apad,atrim=0:{D:.3f},aformat=sample_rates=48000:channel_layouts=stereo[aout]")
    # видео: куски нормальной и ускоренной скорости
    cuts, t = [], 0.0
    for g0, g1, f in speed:
        cuts.append((t, g0, 1.0)); cuts.append((g0, g1, f)); t = g1
    cuts.append((t, vlen, 1.0))
    vparts = []
    for j, (c0, c1, f) in enumerate(cuts):
        a0, a1 = seg['start'] + c0, seg['start'] + c1
        vparts.append(f"[0:v]trim=start={a0:.3f}:end={a1:.3f},setpts=(PTS-STARTPTS)/{f:.4f},fps={FPS}[v{j}]")
    vf = ';'.join(vparts) + ';' + ''.join(f'[v{j}]' for j in range(len(cuts))) + f"concat=n={len(cuts)}:v=1:a=0,"
    vf += (f"tpad=stop_mode=clone:stop_duration={max(0, D - vnew) + 0.1:.3f},trim=0:{D:.3f},format=yuv420p,"
           f"fade=t=in:st=0:d=0.25[vout]")
    run('ffmpeg', '-y', '-v', 'error', '-i', str(RAW / f'{rec}.webm'), *inputs,
        '-filter_complex', vf + ';' + ';'.join(filt), '-map', '[vout]', '-map', '[aout]',
        '-c:v', 'libx264', '-preset', 'medium', '-crf', '19', '-r', str(FPS), '-c:a', 'aac', '-b:a', '192k', '-t', f'{D:.3f}', str(clip))
    if speed: print('  ускорено:', [(round(a, 1), round(b, 1), round(f, 1)) for a, b, f in speed])
    for k in sents:
        p, L = place[k]; subs.append((t_global + p, t_global + p + L, T[scene]['sentences'][k]['text']))
    clips.append(clip); t_global += dur(clip)
    print(f'{clip.name}: {D:.1f}s (видео {vnew:.1f}s)')

lst = TMP / 'list.txt'; lst.write_text(''.join(f"file '{c.as_posix()}'\n" for c in clips), encoding='utf-8')
joined = TMP / 'joined.mp4'
run('ffmpeg', '-y', '-v', 'error', '-f', 'concat', '-safe', '0', '-i', str(lst), '-c', 'copy', str(joined))

# субтитры: фраза → куски до двух строк (~56 знаков), время — пропорционально длине куска
def chunks(text, limit=96):
    words, out, cur = text.split(), [], ''
    for w in words:
        if len(cur) + len(w) + 1 > limit and cur: out.append(cur); cur = w
        else: cur = (cur + ' ' + w).strip()
    if cur: out.append(cur)
    return out
def wrap2(text, width=56):
    if len(text) <= width: return text
    words = text.split(); best = None
    for i in range(1, len(words)):
        a, b = ' '.join(words[:i]), ' '.join(words[i:])
        sc = max(len(a), len(b))
        if best is None or sc < best[0]: best = (sc, a, b)
    return best[1] + '\n' + best[2]
cues = []
for a, b, text in subs:
    cs = chunks(text); total = sum(len(c) for c in cs); t = a
    for c in cs:
        d = (b - a) * len(c) / total; cues.append((t, t + d, wrap2(c))); t += d
def ts(x, sep=','):
    h, m = int(x // 3600), int(x % 3600 // 60); s = x % 60
    return f'{h:02d}:{m:02d}:{int(s):02d}{sep}{int(round((s - int(s)) * 1000)):03d}'
srt = OUT / f'{OUTNAME}.srt'
srt.write_text(''.join(f'{i}\n{ts(a)} --> {ts(b)}\n{t}\n\n' for i, (a, b, t) in enumerate(cues, 1)), encoding='utf-8')
ass = TMP / 'subs.ass'
head = """[Script Info]
ScriptType: v4.00+
PlayResX: 1920
PlayResY: 1080
WrapStyle: 2

[V4+ Styles]
Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding
Style: Main,Segoe UI Semibold,46,&H00FFFFFF,&H00FFFFFF,&H00000000,&HB0101828,0,0,0,0,100,100,0,0,3,14,0,2,200,200,46,204

[Events]
Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text
"""
def ats(x): h, m = int(x // 3600), int(x % 3600 // 60); s = x % 60; return f'{h}:{m:02d}:{s:05.2f}'
ass.write_text(head + ''.join(f"Dialogue: 0,{ats(a)},{ats(b)},Main,,0,0,0,,{t.replace(chr(10), '\\N')}\n" for a, b, t in cues), encoding='utf-8')
final = OUT / f'{OUTNAME}.mp4'
run('ffmpeg', '-y', '-v', 'error', '-i', str(joined), '-vf', f"subtitles='{ass.as_posix().replace(':', chr(92) + ':')}'",
    '-c:v', 'libx264', '-preset', 'slow', '-crf', '20', '-pix_fmt', 'yuv420p', '-af', 'loudnorm=I=-16:TP=-1.5:LRA=11',
    '-ar', '48000', '-c:a', 'aac', '-b:a', '192k', '-movflags', '+faststart', str(final))
print('готово', final, f'{dur(final):.1f}s')
