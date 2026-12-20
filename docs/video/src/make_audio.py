# Makes the narration clips a01.mp3 ... a11.mp3 from script.json with Azure's
# Indian-English voice "Neerja" (the same voice as the app).
# Needs the Azure Speech key: in a Claude cloud session it is saved as a network
# secret for centralindia.tts.speech.microsoft.com (the proxy adds it), so the
# header below is a placeholder. Elsewhere, set AZURE_KEY in the environment.
# Usage: python3 make_audio.py            (all lines)
#        python3 make_audio.py 7 11       (only scenes 7 and 11)
import json, subprocess, html, os, sys
REGION = os.environ.get('AZURE_REGION', 'centralindia')
KEY = os.environ.get('AZURE_KEY', 'proxy-injected')
lines = json.load(open('script.json'))
only = {int(a) for a in sys.argv[1:]}
for i, t in enumerate(lines, 1):
    if only and i not in only: continue
    rate = '-10%' if i == len(lines) else '-6%'
    ssml = (f"<speak version='1.0' xmlns='http://www.w3.org/2001/10/synthesis' xmlns:mstts='https://www.w3.org/2001/mstts' xml:lang='en-IN'>"
            f"<voice name='en-IN-NeerjaNeural'><mstts:express-as style='cheerful'><prosody rate='{rate}'>{html.escape(t)}</prosody></mstts:express-as></voice></speak>")
    r = subprocess.run(['curl', '-s', '-o', f'a{i:02d}.mp3', '-w', '%{http_code}', '-X', 'POST',
                        f'https://{REGION}.tts.speech.microsoft.com/cognitiveservices/v1',
                        '-H', f'Ocp-Apim-Subscription-Key: {KEY}', '-H', 'Content-Type: application/ssml+xml',
                        '-H', 'X-Microsoft-OutputFormat: audio-48khz-192kbitrate-mono-mp3', '-H', 'User-Agent: englishbuddy-video',
                        '--data-binary', ssml], capture_output=True, text=True)
    print(i, r.stdout)
