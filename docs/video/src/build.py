import subprocess, json
def dur(f): return float(subprocess.run(['ffprobe','-v','error','-show_entries','format=duration','-of','csv=p=0',f],capture_output=True,text=True).stdout)
X=0.4; FPS=30
aud=[dur(f'a{i:02d}.mp3') for i in range(1,12)]
N=11
lead=[1.6]+[0.45]*9+[0.6]
tail=[0.7]*9+[1.0]+[3.2]
D=[lead[i]+aud[i]+tail[i] for i in range(N)]
def run(c): subprocess.run(c,check=True,capture_output=True)
for i in list(range(1,10))+[11]:
    d=D[i-1]; n=int(d*FPS)+2
    run(['ffmpeg','-y','-loop','1','-i',('end.png' if i==11 else f'slide{i:02d}.png'),'-vf',
      f"scale=2160:3840,zoompan=z='1+0.035*on/{n}':d=1:x='iw/2-(iw/zoom/2)':y='ih/2-(ih/zoom/2)':s=1080x1920:fps={FPS},format=yuv420p",
      '-frames:v',str(n),'-c:v','libx264','-preset','medium','-crf','20',f'seg{i:02d}.mp4'])
# scene 10: stars fill in
d=D[9]; lines=[]; per=0.2
for k in range(23): lines += [f"file 's10_{k:02d}.png'", f"duration {per}"]
lines += ["file 's10_22.png'", f"duration {d-23*per:.3f}", "file 's10_22.png'"]
open('s10.txt','w').write('\n'.join(lines)+'\n')
run(['ffmpeg','-y','-f','concat','-safe','0','-i','s10.txt','-vf',f'fps={FPS},format=yuv420p','-t',f'{d:.3f}','-c:v','libx264','-preset','medium','-crf','20','seg10.mp4'])
# crossfade chain
ins=[]; 
for i in range(1,N+1): ins+=['-i',f'seg{i:02d}.mp4']
f=[]; prev='[0:v]'; off=0; starts=[0]
for i in range(1,N):
    off+=D[i-1]-X; starts.append(off)
    out=f'[v{i}]'; f.append(f"{prev}[{i}:v]xfade=transition=fade:duration={X}:offset={off:.3f}{out}"); prev=out
f.append(f"{prev}fade=t=out:st={off+D[N-1]-1.0:.3f}:d=1.0[vout]")
# audio placed at scene start + lead
for i in range(N):
    ins+=['-i',f'a{i+1:02d}.mp3']
    ms=int((starts[i]+lead[i])*1000); f.append(f"[{N+i}:a]adelay={ms}|{ms}[a{i}]")
f.append(''.join(f'[a{i}]' for i in range(N))+f"amix=inputs={N}:normalize=0,volume=1.0,apad[aout]")
total=off+D[N-1]
run(['ffmpeg','-y',*ins,'-filter_complex',';'.join(f),'-map','[vout]','-map','[aout]','-t',f'{total:.3f}','-c:v','libx264','-preset','medium','-crf','21','-pix_fmt','yuv420p','-c:a','aac','-b:a','160k','-ar','48000','-movflags','+faststart','English-Buddy-How-It-Works.mp4'])
print('total',round(total,1),[round(x,1) for x in D])
