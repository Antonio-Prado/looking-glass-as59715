#!/usr/bin/env python3
"""Genera public_html/world-v1.svg, lo sfondo della mappa del looking glass (app/map.php).

Uso: python3 -I world_svg.py <ne_110m_admin_0_countries.geojson> <world-v1.svg>

Sorgente: Natural Earth 1:110m, Admin 0 - Countries (pubblico dominio), file
geojson/ne_110m_admin_0_countries.geojson del repository nvkelso/natural-earth-vector.
Proiezione equirettangolare, 0,1 grado per unita': x = (lon + 180) * 10, y = (90 - lat) * 10,
cioe' 3600 x 1800. Sono le stesse formule di lg_map_xy: NON cambiarle su questo file, perche'
i risultati salvati incorporano coordinate e nome del file. Per uno sfondo diverso: world-v2.svg.
Solo attributi di presentazione (la CSP del sito vieta style e <style>). Antartide esclusa.
"""
import json
import sys

src, dst = sys.argv[1], sys.argv[2]
d = []
for f in json.load(open(src, encoding="utf-8"))["features"]:
    if f["properties"].get("ISO_A2_EH") == "AQ":
        continue
    g = f["geometry"]
    for poly in (g["coordinates"] if g["type"] == "MultiPolygon" else [g["coordinates"]]):
        for ring in poly:
            pts = []
            for lon, lat in ring:
                q = (round((lon + 180) * 10), round((90 - lat) * 10))
                if not pts or pts[-1] != q:
                    pts.append(q)
            if len(pts) >= 3:
                d.append("M" + "L".join(f"{x} {y}" for x, y in pts) + "Z")
open(dst, "w", encoding="utf-8").write(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 3600 1800" width="3600" height="1800">'
    '<path fill="#8c96a8" fill-opacity=".30" stroke="#8c96a8" stroke-opacity=".85" stroke-width="1.5" '
    'stroke-linejoin="round" d="' + "".join(d) + '"/></svg>\n')
