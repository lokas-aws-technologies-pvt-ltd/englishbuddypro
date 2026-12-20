# Student video: how English Buddy works (source)

The finished video is `../English-Buddy-How-It-Works.mp4` (1080x1920, about 2 min 12 s,
Neerja's voice, captions on every slide). Made on 20 Dec 2026; approved by the owner.

## Files
| File | What it is |
|---|---|
| `script.json` | The 11 narration lines, one per scene (scene 1 = opening, 11 = end screen) |
| `a01.mp3` ... `a11.mp3` | Narration clips made from `script.json` (so a rebuild needs no key) |
| `slides.html` | Scenes 1-10 as 1080x1920 slides (on-screen text and captions are here) |
| `opening.jpg` | Owner's iGiver Vizhudugal poster, used on scene 1 |
| `end.png` | Owner's end screen (road, Vizhudugal signpost, "Be proud of your efforts...") |
| `cert.html` | Copy of the effort certificate with a `fillStars(n)` helper, for scenes 6 and 10 |
| `certframes.js` | Draws the certificate with 0-22 stars (`cert_00.png` ...) |
| `render.js` | Draws `slide01.png`...`slide10.png` and the star-filling frames for scene 10 |
| `make_audio.py` | Makes the narration clips with Azure (Neerja) |
| `build.py` | Puts it all together with ffmpeg (slow zoom, crossfades, sound) |

## Remake the video (in this folder)
1. Change the words: on-screen text in `slides.html`, spoken words in `script.json`.
   Keep them saying the same thing, and in step with `REWARDS-PLAN.md` and the guides.
2. If `script.json` changed: `python3 make_audio.py 7` (only the scenes you changed).
   Needs the Azure Speech key (see the top of `make_audio.py`).
3. `node certframes.js && node render.js` (Playwright + Chromium).
4. `python3 build.py` (about 2 minutes) gives `English-Buddy-How-It-Works.mp4`.
5. Make it small enough for WhatsApp:
   `ffmpeg -i English-Buddy-How-It-Works.mp4 -c:v libx264 -preset slow -crf 27 -maxrate 900k -bufsize 1800k -pix_fmt yuv420p -af loudnorm=I=-16:TP=-1.5:LRA=11 -c:a aac -b:a 128k -ar 48000 -movflags +faststart small.mp4`
   and copy `small.mp4` to `../English-Buddy-How-It-Works.mp4`.

Generated files (`slide*.png`, `cert_*.png`, `s10_*.png`, `seg*.mp4`) are not kept in git.
If the certificate design changes, copy the new `docs/certificate/certificate.html` here
as `cert.html`, change the logo path to `igiver-logo.png` and add back the `fillStars` script.
