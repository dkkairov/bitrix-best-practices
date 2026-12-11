"""Озвучка: по фразе на файл (edge-tts), затем склейка сцены с паузами; тайминги — audio/timings.json."""
import asyncio, json, os, subprocess, sys
from pathlib import Path
import edge_tts
import edge_tts.communicate as _etc
# антивирус (Avast/Kaspersky) подменяет TLS своим корнем, а edge-tts доверяет только certifi — добавить системное
# хранилище Windows; без этого каждая фраза падает CERTIFICATE_VERIFY_FAILED и выглядит как сбой голоса
_etc._SSL_CTX.load_default_certs()

# папка урока: narration.json, audio/, raw/, out/
ROOT = Path(os.environ['LESSON_DIR'])
AUD = ROOT / 'audio'; AUD.mkdir(exist_ok=True)
GAP = 0.45  # пауза между фразами, с
d = json.loads((ROOT / 'narration.json').read_text(encoding='utf-8'))
only = set(sys.argv[1:])

def dur(f):
    return float(subprocess.check_output(['ffprobe','-v','error','-show_entries','format=duration','-of','csv=p=0',str(f)]).decode().strip())

async def main():
    tim = json.loads((AUD/'timings.json').read_text(encoding='utf-8')) if (AUD/'timings.json').exists() else {}
    for s in d['scenes']:
        if only and s['id'] not in only: continue
        parts, t, sents = [], 0.0, []
        for i, txt in enumerate(s['text']):
            f = AUD / f"{s['id']}_{i:02d}.mp3"
            # базовая скорость — narration.json «rate» ("+20%" — на 20 % быстрее); неслышные сдвиги ±4 % вокруг неё — обход
            # сбоев сервиса (раньше перебор шёл вокруг 0 и «rate» не действовал)
            base = int(str(d.get('rate', '+0%')).strip().rstrip('%') or 0)
            variants = sorted(((f"{base+r:+d}%", f"{q:+d}Hz") for r in range(-4,5) for q in range(-4,5)), key=lambda v: abs(int(v[0][:-1])-base)*1.5+abs(int(v[1][:-2])))
            for attempt, (rate, pitch) in enumerate(variants * 3):
                if f.exists() and f.stat().st_size > 1000: break
                part = f.with_name(f.stem + f'.{os.getpid()}.part')
                try:
                    await asyncio.wait_for(edge_tts.Communicate(txt, d['voice'], rate=rate, pitch=pitch).save(str(part)), timeout=25)
                    if part.stat().st_size > 1000: os.replace(part, f); break
                except Exception as e:
                    await asyncio.sleep(0.5)
                finally:
                    try: part.unlink(missing_ok=True)
                    except OSError: pass
            else:
                raise SystemExit(f"TTS failed: {s['id']} {i}")
            # нормализуем в wav 48k моно, чтобы склейка была без щелчков
            w = f.with_suffix('.wav')
            subprocess.run(['ffmpeg','-y','-v','error','-i',str(f),'-ar','48000','-ac','1',str(w)],check=True)
            L = dur(w); sents.append({'text': txt, 'start': round(t,3), 'end': round(t+L,3)})
            parts.append(w); t += L + GAP
        lst = AUD / f"{s['id']}_list.txt"
        sil = AUD / 'gap.wav'
        subprocess.run(['ffmpeg','-y','-v','error','-f','lavfi','-i','anullsrc=r=48000:cl=mono','-t',str(GAP),str(sil)],check=True)
        lines=[]
        for w in parts: lines += [f"file '{w.name}'", f"file '{sil.name}'"]
        lst.write_text('\n'.join(lines), encoding='utf-8')
        out = AUD / f"{s['id']}.wav"
        subprocess.run(['ffmpeg','-y','-v','error','-f','concat','-safe','0','-i',str(lst),'-c','copy',str(out)],check=True,cwd=AUD)
        tim[s['id']] = {'duration': round(dur(out),3), 'sentences': sents}
        print(s['id'], tim[s['id']]['duration'])
    (AUD/'timings.json').write_text(json.dumps(tim, ensure_ascii=False, indent=1), encoding='utf-8')
asyncio.run(main())
