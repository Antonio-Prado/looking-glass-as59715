# Compone un .ico con immagini PNG (16, 32, 48) e lo rilegge per controllo.
import struct, sys
src, out, back = sys.argv[1], sys.argv[2], sys.argv[3]
sizes = [16, 32, 48]
imgs = []
for n in sizes:
    d = open("%s/%d.png" % (src, n), "rb").read()
    assert d[:8] == b"\x89PNG\r\n\x1a\n"
    w, h = struct.unpack(">II", d[16:24]); assert (w, h) == (n, n), (w, h)
    bits, ctype = d[24], d[25]
    imgs.append((n, d, bits, ctype))
head = struct.pack("<HHH", 0, 1, len(imgs))
off = 6 + 16 * len(imgs)
dirs = b""
for n, d, bits, ctype in imgs:
    dirs += struct.pack("<BBBBHHII", n, n, 0, 0, 1, 32, len(d), off); off += len(d)
open(out, "wb").write(head + dirs + b"".join(d for _, d, _, _ in imgs))
# rilettura
b = open(out, "rb").read()
r, t, c = struct.unpack("<HHH", b[:6]); assert (r, t, c) == (0, 1, 3)
for i in range(c):
    w, h, _, _, pl, bpp, size, o = struct.unpack("<BBBBHHII", b[6 + 16 * i: 22 + 16 * i])
    chunk = b[o:o + size]
    assert chunk == imgs[i][1]
    open("%s/%d.png" % (back, w), "wb").write(chunk)
    print("voce %d: %dx%d, %d byte, tipo colore PNG %d a %d bit" % (i, w, h, size, imgs[i][3], imgs[i][2]))
print("totale", len(b), "byte")
