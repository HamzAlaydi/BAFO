#!/usr/bin/env python3
"""Generates the three live-competition sounds (FEEDBACK_R1.md §6.3).

Plain Python 3, standard library only, deterministic output (no randomness,
no timestamps). Writes 22 050 Hz mono 16-bit PCM WAV files:

* ``positive.wav``: rising arpeggio C5 → E5 → G5 (90 ms each, 10 ms attack,
  60 ms release), then G5 held 200 ms with a decay. Sine plus a 20 % second
  harmonic. Peak −6 dBFS. Played for ``became_leader``, ``kept_lead`` and
  ``best_improved``.
* ``negative.wav``: G4 (180 ms), then D#4 (320 ms) gliding 30 cents down.
  Triangle wave. Peak −8 dBFS. Played for ``lost_lead``.
* ``negative_soft.wav``: one 250 ms glide E4 → C4. Sine. Peak −12 dBFS.
  Played for ``offer_not_leading`` and ``offer_no_improvement``.

The tones are synthesised here, so they carry no third-party licence
(D-R1-09). Usage, from ``apps/mobile``::

    python3 tool/generate_live_sounds.py            # writes assets/sounds/
    python3 tool/generate_live_sounds.py --check    # fails if the files differ
"""

from __future__ import annotations

import io
import math
import struct
import sys
import wave
from pathlib import Path

RATE = 22050
OUT = Path(__file__).resolve().parent.parent / "assets" / "sounds"


def _db(dbfs: float) -> float:
    return 10 ** (dbfs / 20)


def _envelope(i: int, n: int, attack: int, release: int) -> float:
    """Linear attack, flat middle, linear release (in samples)."""
    if attack > 0 and i < attack:
        return i / attack
    if release > 0 and i >= n - release:
        return max(0.0, (n - i) / release)
    return 1.0


def _note(freq_from: float, freq_to: float, ms: int, wave_kind: str,
          attack_ms: int, release_ms: int, decay: float = 0.0) -> list[float]:
    n = int(RATE * ms / 1000)
    attack = int(RATE * attack_ms / 1000)
    release = int(RATE * release_ms / 1000)
    samples: list[float] = []
    phase = 0.0
    for i in range(n):
        t = i / max(1, n - 1)
        # Exponential glide between the two frequencies.
        freq = freq_from * (freq_to / freq_from) ** t
        phase += 2 * math.pi * freq / RATE
        if wave_kind == "triangle":
            value = 2 / math.pi * math.asin(math.sin(phase))
        elif wave_kind == "sine_h2":
            value = math.sin(phase) + 0.2 * math.sin(2 * phase)
        else:
            value = math.sin(phase)
        env = _envelope(i, n, attack, release)
        if decay > 0:
            env *= math.exp(-decay * t)
        samples.append(value * env)
    return samples


def _normalise(samples: list[float], peak_dbfs: float) -> list[int]:
    top = max(abs(s) for s in samples) or 1.0
    scale = _db(peak_dbfs) * 32767 / top
    return [int(round(s * scale)) for s in samples]


def positive() -> list[int]:
    samples: list[float] = []
    for freq in (523.25, 659.25, 783.99):
        samples += _note(freq, freq, 90, "sine_h2", 10, 60)
    samples += _note(783.99, 783.99, 200, "sine_h2", 10, 120, decay=2.5)
    return _normalise(samples, -6)


def negative() -> list[int]:
    samples = _note(392.00, 392.00, 180, "triangle", 10, 40)
    glide_to = 311.13 * 2 ** (-30 / 1200)
    samples += _note(311.13, glide_to, 320, "triangle", 10, 160, decay=1.2)
    return _normalise(samples, -8)


def negative_soft() -> list[int]:
    samples = _note(329.63, 261.63, 250, "sine", 15, 120)
    return _normalise(samples, -12)


def _wav_bytes(samples: list[int]) -> bytes:
    buffer = io.BytesIO()
    with wave.open(buffer, "wb") as out:
        out.setnchannels(1)
        out.setsampwidth(2)
        out.setframerate(RATE)
        out.writeframes(b"".join(struct.pack("<h", s) for s in samples))
    return buffer.getvalue()


SOUNDS = {
    "positive.wav": positive,
    "negative.wav": negative,
    "negative_soft.wav": negative_soft,
}


def main(argv: list[str]) -> int:
    check = "--check" in argv
    OUT.mkdir(parents=True, exist_ok=True)
    stale = []
    for name, build in SOUNDS.items():
        data = _wav_bytes(build())
        if len(data) >= 30 * 1024:
            print(f"{name}: {len(data)} bytes, over the 30 KB budget")
            return 1
        path = OUT / name
        if check:
            if not path.exists() or path.read_bytes() != data:
                stale.append(name)
            continue
        path.write_bytes(data)
        print(f"{path.relative_to(OUT.parent.parent)}: {len(data)} bytes")
    if stale:
        print("Out of date: " + ", ".join(stale))
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
