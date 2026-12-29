package main

import (
	"bytes"
	"encoding/binary"
	"golang.org/x/image/draw"
	"golang.org/x/image/font"
	"golang.org/x/image/font/basicfont"
	"golang.org/x/image/math/fixed"
	_ "golang.org/x/image/webp"
	"image"
	"image/color"
	"image/jpeg"
	_ "image/png"
	"io"
	"strings"
)

func orientation(b []byte) int {
	if len(b) < 4 || b[0] != 255 || b[1] != 216 {
		return 1
	}
	for off := 2; off+4 < len(b) && b[off] == 255; {
		tag := b[off+1]
		n := int(binary.BigEndian.Uint16(b[off+2:]))
		if n < 2 || off+2+n > len(b) || tag == 218 {
			break
		}
		x := b[off+4 : off+2+n]
		off += n + 2
		if tag != 225 || len(x) < 14 || string(x[:6]) != "Exif\x00\x00" {
			continue
		}
		x = x[6:]
		var order binary.ByteOrder = binary.BigEndian
		if string(x[:2]) == "II" {
			order = binary.LittleEndian
		}
		i := int(order.Uint32(x[4:]))
		if i < 0 || i+2 > len(x) {
			break
		}
		entries := int(order.Uint16(x[i:]))
		i += 2
		for ; entries > 0 && i+12 <= len(x); entries-- {
			if order.Uint16(x[i:]) == 274 && order.Uint16(x[i+2:]) == 3 && order.Uint32(x[i+4:]) == 1 {
				return int(order.Uint16(x[i+8:]))
			}
			i += 12
		}
	}
	return 1
}
func encodeJPEG(src image.Image) []byte {
	var b bytes.Buffer
	must(jpeg.Encode(&b, src, &jpeg.Options{Quality: 90}))
	return b.Bytes()
}
func normalizePhoto(r io.Reader) ([]byte, int) {
	b := readLimit(r, 6<<20)
	cfg, kind, e := image.DecodeConfig(bytes.NewReader(b))
	require(e == nil && allowed(kind, "jpeg", "png", "webp") && cfg.Width > 0 && cfg.Height > 0 && cfg.Width <= 10000 && cfg.Height <= 10000 && cfg.Width*cfg.Height <= 16000000, "请上传 JPG、PNG 或 WebP，单图最多 6 MB、1600 万像素。")
	src, _, e := image.Decode(bytes.NewReader(b))
	require(e == nil, "图片无法解码。")
	w, h := cfg.Width, cfg.Height
	if larger := max(w, h); larger > 2560 {
		w = max(1, w*2560/larger)
		h = max(1, h*2560/larger)
	}
	dst := image.NewRGBA(image.Rect(0, 0, w, h))
	draw.Draw(dst, dst.Bounds(), image.White, image.Point{}, draw.Src)
	draw.ApproxBiLinear.Scale(dst, dst.Bounds(), src, src.Bounds(), draw.Over, nil)
	o := orientation(b)
	if o >= 2 && o <= 8 {
		bounds := dst.Bounds()
		if o >= 5 {
			bounds = image.Rect(0, 0, h, w)
		}
		out := image.NewRGBA(bounds)
		for y := 0; y < h; y++ {
			for x := 0; x < w; x++ {
				tx, ty := x, y
				if o == 2 || o == 3 || o == 7 || o == 8 {
					tx = w - 1 - x
				}
				if o == 3 || o == 4 || o == 6 || o == 7 {
					ty = h - 1 - y
				}
				if o >= 5 {
					tx, ty = ty, tx
				}
				out.SetRGBA(tx, ty, dst.RGBAAt(x, y))
			}
		}
		dst = out
	}
	return encodeJPEG(dst), len(b)
}
func sampleRows() []M {
	var rows []M
	for _, s := range []string{"03:45 14.074 20m FT8 -05 +01", "05:35 7.025 40m CW 599 579"} {
		p := strings.Fields(s)
		rows = append(rows, M{"station_call": "TEST1A", "peer_call": "TEST3B", "qso_date": "2025-11-21", "qso_time": p[0], "frequency": p[1], "band": p[2], "mode": p[3], "rst_sent": p[4], "rst_received": p[5], "reply": "TNX"})
	}
	return rows
}
func samplePhoto() []byte {
	dst := image.NewRGBA(image.Rect(0, 0, 345, 188))
	draw.Draw(dst, dst.Bounds(), image.NewUniform(color.RGBA{250, 245, 229, 255}), image.Point{}, draw.Src)
	pen := &font.Drawer{Dst: dst, Src: image.NewUniform(color.RGBA{18, 47, 64, 255}), Face: basicfont.Face7x13}
	for i, l := range []string{"TEST3B     QSL   /   DEMO ONLY", "To Radio TEST1A     21 NOV 2025", "UTC     MHz       Mode   Sent    Rcvd", "03:45   14.074    FT8    +01     -05", "05:35    7.025    CW     579     599", "TNX QSL                            73!"} {
		pen.Dot = fixed.P(20, 25+i*28)
		pen.DrawString(l)
	}
	big := image.NewRGBA(image.Rect(0, 0, 1035, 564))
	draw.NearestNeighbor.Scale(big, big.Bounds(), dst, dst.Bounds(), draw.Src, nil)
	return encodeJPEG(big)
}
