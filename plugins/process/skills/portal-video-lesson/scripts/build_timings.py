"""Тайминги фраз по готовым wav (без обращения к TTS): audio/timings.json для сцен, где озвучены все фразы."""
import json, os, subprocess
from pathlib import Path
# папка урока: narration.json, audio/, raw/, out/
ROOT = Path(os.environ['LESSON_DIR']); AUD = ROOT / 'audio'; GAP = 0.45
d = json.loads((ROOT / 'narration.json').read_text(encoding='utf-8'))
dur = lambda f: float(subprocess.check_output(['ffprobe','-v','error','-show_entries','format=duration','-of','csv=p=0',str(f)]).decode().strip())
tim = {}
for s in d['scenes']:
    ws = [AUD / f"{s['id']}_{i:02d}.wav" for i in range(len(s['text']))]
    if not all(w.exists() for w in ws): continue
    t, sents = 0.0, []
    for w, txt in zip(ws, s['text']):
        L = dur(w); sents.append({'text': txt, 'start': round(t, 3), 'end': round(t + L, 3)}); t += L + GAP
    tim[s['id']] = {'duration': round(t, 3), 'sentences': sents}
(AUD / 'timings.json').write_text(json.dumps(tim, ensure_ascii=False, indent=1), encoding='utf-8')
print({k: v['duration'] for k, v in tim.items()})
