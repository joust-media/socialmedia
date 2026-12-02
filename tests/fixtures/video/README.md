# Video fixtures (tests/smoke/33-mov-convert.php, tests/e2e/28-mov-convert.js)

Tiny QuickTime files (160×120, ≤ 1 s, 2–66 KB) made with ffmpeg 6.1 (`testsrc` + a 440 Hz `sine`):

| File | Streams | Exercises |
|---|---|---|
| `h264-aac.mov` | H.264 Main with B-frames (`avc1`) + AAC stereo | the lossless remux (iPhone / camera case) — frame-identical output |
| `hevc-aac.mov` | HEVC (`hvc1`) + AAC | remux keeps HEVC, tagged `hvc1` |
| `h264-rotated.mov` | H.264, display matrix 90°, no audio | rotation kept as the track matrix; a video without sound |
| `h264-pcm.mov` | H.264 + 16-bit PCM (`sowt`) mono 16 kHz | audio → AAC (browser with an AAC encoder, else the server's ffmpeg fallback) |
| `prores-pcm.mov` | ProRes 422 Proxy (`apco`) + PCM | no browser can decode it → the original uploads unchanged |
| `corrupt.mov` | an `ftyp qt` header + a truncated `moov` | passes the server's container sniff, can't be read → original unchanged |

Regenerate (from this folder):

```sh
ffmpeg -y -f lavfi -i testsrc=size=160x120:rate=30 -f lavfi -i sine=frequency=440:sample_rate=48000 -t 1 -c:v libx264 -pix_fmt yuv420p -profile:v main -x264-params b-adapt=0:bframes=2 -c:a aac -b:a 64k -ac 2 -f mov h264-aac.mov
ffmpeg -y -f lavfi -i testsrc=size=160x120:rate=30 -f lavfi -i sine=frequency=440:sample_rate=48000 -t 1 -c:v libx265 -pix_fmt yuv420p -tag:v hvc1 -c:a aac -b:a 64k -ac 2 -f mov hevc-aac.mov
ffmpeg -y -f lavfi -i testsrc=size=160x120:rate=30 -f lavfi -i sine=frequency=440:sample_rate=16000 -t 1 -c:v libx264 -pix_fmt yuv420p -c:a pcm_s16le -ac 1 -ar 16000 -f mov h264-pcm.mov
ffmpeg -y -f lavfi -i testsrc=size=160x120:rate=30 -f lavfi -i sine=frequency=440:sample_rate=16000 -t 0.5 -c:v prores_ks -profile:v 0 -c:a pcm_s16le -ac 1 -ar 16000 -f mov prores-pcm.mov
ffmpeg -y -f lavfi -i testsrc=size=160x120:rate=30 -t 1 -c:v libx264 -pix_fmt yuv420p -f mov /tmp/rot-src.mov && ffmpeg -y -display_rotation 90 -i /tmp/rot-src.mov -c copy -f mov h264-rotated.mov
python3 -c "import struct; d=struct.pack('>I',20)+b'ftypqt  '+struct.pack('>I',0x200)+b'qt  '+struct.pack('>I',100000)+b'moov'+bytes(range(256))*8; open('corrupt.mov','wb').write(d)"
```

The tests themselves never need ffmpeg; with `ffmpeg` / `ffprobe` on the machine they also check the server
fallback and probe the stored files' codecs.
