# Live competition sounds

`positive.wav`, `negative.wav` and `negative_soft.wav` are synthesised tones
generated in this repository by `tool/generate_live_sounds.py` (plain sine and
triangle waves, FEEDBACK_R1.md §6.3). They contain no third-party recordings
or samples, so no external licence applies (decision D-R1-09). They are part of
the BAFO app and are covered by the project's own licence.

| File | Used for | Synthesis |
|---|---|---|
| `positive.wav` | `became_leader`, `kept_lead`, `best_improved` | C5 → E5 → G5 arpeggio, then G5 held; sine + 20 % 2nd harmonic; −6 dBFS |
| `negative.wav` | `lost_lead` | G4, then D#4 gliding 30 cents down; triangle; −8 dBFS |
| `negative_soft.wav` | `offer_not_leading`, `offer_no_improvement` | one E4 → C4 glide; sine; −12 dBFS |

Regenerate (deterministic, byte-identical) from `apps/mobile`:

```bash
python3 tool/generate_live_sounds.py          # write
python3 tool/generate_live_sounds.py --check  # verify the committed files
```

The web app ships the same three files under `apps/web/public/sounds/`.
