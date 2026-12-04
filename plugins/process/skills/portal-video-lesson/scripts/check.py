"""Проверка урока глазами и ушами.

  LESSON_DIR=… python check.py frames <файл.mp4|webm> 12 40 75 …   → shots/grid.png (сетка кадров 640 px)
  LESSON_DIR=… python check.py asr                                  → распознать out/<lesson.out>.mp4 (faster-whisper,
                                                                      локально) и сверить с narration.json: какие фразы
                                                                      не прозвучали или обрезаны

Распознавание путает имена собственные («Битрикс24» → «Bittrex 24») и дописывает «Продолжение следует…» на тишине в
конце — это не ошибки озвучки. Ошибка — фраза из narration.json, у которой нет похожего куска в распознанном тексте.
"""
import difflib, json, os, re, subprocess, sys, wave
from pathlib import Path

ROOT = Path(os.environ['LESSON_DIR'])
SHOTS = ROOT / 'shots'; SHOTS.mkdir(exist_ok=True)


def frames(video, times):
    files = []
    for t in times:
        f = SHOTS / f'_f{t}.png'
        subprocess.run(['ffmpeg', '-v', 'error', '-y', '-ss', str(t), '-i', video, '-frames:v', '1', '-vf', 'scale=640:-1', str(f)], check=True)
        files.append(f)
    n = len(files); cols = 2 if n <= 4 else 3
    layout = '|'.join(f'{"+".join(["w0"] * (i % cols)) or "0"}_{"+".join(["h0"] * (i // cols)) or "0"}' for i in range(n))
    args = sum([['-i', str(f)] for f in files], [])
    out = SHOTS / 'grid.png'
    subprocess.run(['ffmpeg', '-v', 'error', '-y', *args, '-filter_complex', f"{''.join(f'[{i}]' for i in range(n))}xstack=inputs={n}:layout={layout}", str(out)], check=True)
    print(out)


def norm(s):
    return re.sub(r'[^а-яёa-z0-9 ]', ' ', s.lower().replace('ё', 'е')).split()


def asr():
    import numpy as np
    from faster_whisper import WhisperModel
    lesson = json.loads((ROOT / 'lesson.json').read_text(encoding='utf-8'))
    video = ROOT / 'out' / f"{lesson.get('out', 'lesson')}.mp4"
    wav = ROOT / 'out' / 'tmp' / 'voice.wav'; wav.parent.mkdir(parents=True, exist_ok=True)
    subprocess.run(['ffmpeg', '-v', 'error', '-y', '-i', str(video), '-vn', '-ac', '1', '-ar', '16000', str(wav)], check=True)
    w = wave.open(str(wav)); a = np.frombuffer(w.readframes(w.getnframes()), dtype=np.int16).astype(np.float32) / 32768
    # модель из кэша Hugging Face; нет в кэше — сначала скачать (с разрешения пользователя)
    model = os.environ.get('ASR_MODEL', 'mobiuslabsgmbh/faster-whisper-large-v3-turbo')
    m = WhisperModel(model, device='cpu', compute_type='int8', local_files_only=True)
    segs, _ = m.transcribe(a, language='ru', vad_filter=True)
    heard = ' '.join(s.text for s in segs)
    (ROOT / 'out' / 'asr.txt').write_text(heard, encoding='utf-8')
    hw = norm(heard)
    narration = json.loads((ROOT / 'narration.json').read_text(encoding='utf-8'))
    bad = 0
    for sc in narration['scenes']:
        for i, t in enumerate(sc['text']):
            tw = norm(t); L = len(tw)
            best = max((difflib.SequenceMatcher(None, tw, hw[j:j + L]).ratio() for j in range(0, max(1, len(hw) - L + 1))), default=0)
            if best < 0.6:
                bad += 1; print(f'НЕ СЛЫШНО {sc["id"]}#{i} ({best:.2f}): {t}')
    print('всё на месте' if not bad else f'проблемных фраз: {bad}', '— распознанный текст: out/asr.txt')


if __name__ == '__main__':
    if sys.argv[1] == 'frames':
        frames(sys.argv[2], sys.argv[3:])
    elif sys.argv[1] == 'asr':
        asr()
