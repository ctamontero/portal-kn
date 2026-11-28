/* 2.16 · Ubicar un punto escrito: coordenadas (decimales, grados-minutos-segundos o enlace de Google Maps),
   código Plus de Google completo o corto (con o sin localidad), o una dirección (buscador de Esri y, si no, OpenStreetMap).
   window.FtthLocate.resolve(texto, {lat, lng}) → Promise<{lat, lng, label, kind} | null>  (null = mandar el texto al portal: NIC o código de elemento) */
(function () {
    'use strict';

    /* ---------- códigos Plus (Open Location Code, algoritmo público de Google) ---------- */
    var ALPHABET = '23456789CFGHJMPQRVWX', SEP = '+', SEP_POS = 8, PAD = '0';
    var PAIR_RES = [20.0, 1.0, 0.05, 0.0025, 0.000125];

    function isValid(code) {
        code = code.toUpperCase();
        var s = code.indexOf(SEP);
        if (s < 0 || s !== code.lastIndexOf(SEP) || s > SEP_POS || s % 2 === 1) return false;
        if (code.length - s - 1 === 1) return false;
        for (var i = 0; i < code.length; i++) {
            var c = code.charAt(i);
            if (c !== SEP && c !== PAD && ALPHABET.indexOf(c) < 0) return false;
        }
        return true;
    }
    function isFull(code) { return isValid(code) && code.indexOf(SEP) === SEP_POS; }

    function encode(lat, lng) {
        lat = Math.min(90, Math.max(-90, lat));
        if (lat === 90) lat -= 0.000125;
        while (lng < -180) lng += 360;
        while (lng >= 180) lng -= 360;
        var la = lat + 90, ln = lng + 180, code = '';
        for (var i = 0; i < 5; i++) {
            var p = PAIR_RES[i];
            var dl = Math.floor(la / p + 1e-9), dn = Math.floor(ln / p + 1e-9);
            dl = Math.min(19, dl); dn = Math.min(19, dn);
            la -= dl * p; ln -= dn * p;
            code += ALPHABET.charAt(dl) + ALPHABET.charAt(dn);
            if (i === 3) code += SEP;
        }
        return code;
    }

    function decode(code) {
        code = code.toUpperCase().replace(SEP, '').replace(new RegExp(PAD + '+', 'g'), '');
        var lat = -90, lng = -180, latRes = 20, lngRes = 20, i;
        for (i = 0; i < Math.min(code.length, 10); i += 2) {
            latRes = PAIR_RES[i / 2]; lngRes = PAIR_RES[i / 2];
            lat += ALPHABET.indexOf(code.charAt(i)) * latRes;
            if (i + 1 < code.length) lng += ALPHABET.indexOf(code.charAt(i + 1)) * lngRes;
        }
        for (i = 10; i < code.length; i++) {       // cuadrícula 4 columnas × 5 filas
            var d = ALPHABET.indexOf(code.charAt(i));
            latRes /= 5; lngRes /= 4;
            lat += Math.floor(d / 4) * latRes;
            lng += (d % 4) * lngRes;
        }
        return { lat: lat + latRes / 2, lng: lng + lngRes / 2 };
    }

    function recoverNearest(code, refLat, refLng) {
        code = code.toUpperCase();
        if (isFull(code)) return decode(code);
        var padLen = SEP_POS - code.indexOf(SEP);
        var res = Math.pow(20, 2 - padLen / 2), half = res / 2;
        var c = decode(encode(refLat, refLng).substr(0, padLen) + code);
        if (refLat + half < c.lat && c.lat - res >= -90) c.lat -= res;
        else if (refLat - half > c.lat && c.lat + res <= 90) c.lat += res;
        if (refLng + half < c.lng) c.lng -= res;
        else if (refLng - half > c.lng) c.lng += res;
        return c;
    }

    /* ---------- coordenadas escritas ---------- */
    function dms(s) {
        // 18°27'12.5"N 69°40'48"W  ·  18 27 12.5 N, 69 40 48 W  ·  N18°27.208' W69°40.8'
        var re = /([NSns])?\s*(\d{1,3})[°º\s]\s*(\d{1,2}(?:[.,]\d+)?)?['′\s]?\s*(\d{1,2}(?:[.,]\d+)?)?["″]?\s*([NSEWOnsewo])?/g, parts = [], m;
        while ((m = re.exec(s)) !== null && parts.length < 2) {
            if (!m[2]) continue;
            var v = parseFloat(m[2]) + (m[3] ? parseFloat(m[3].replace(',', '.')) / 60 : 0) + (m[4] ? parseFloat(m[4].replace(',', '.')) / 3600 : 0);
            var h = (m[1] || m[5] || '').toUpperCase();
            parts.push({ v: v, h: h });
        }
        if (parts.length !== 2 || !parts[0].h || !parts[1].h) return null;
        var lat = null, lng = null;
        parts.forEach(function (p) {
            if (p.h === 'N' || p.h === 'S') lat = p.h === 'S' ? -p.v : p.v;
            else lng = (p.h === 'W' || p.h === 'O') ? -p.v : p.v;
        });
        return lat !== null && lng !== null ? { lat: lat, lng: lng } : null;
    }
    function coords(s) {
        var m = s.match(/@(-?\d{1,2}\.\d+),\s*(-?\d{1,3}\.\d+)/) || s.match(/[?&](?:q|query|ll|destination)=(-?\d{1,2}\.\d+)(?:,|%2C)\s*(-?\d{1,3}\.\d+)/i)
            || s.match(/^\s*\(?\s*(-?\d{1,2}(?:[.,]\d+)?)\s*[,;\s]\s*(-?\d{1,3}(?:[.,]\d+)?)\s*\)?\s*$/);
        if (m) {
            var a = parseFloat(m[1].replace(',', '.')), b = parseFloat(m[2].replace(',', '.'));
            if (Math.abs(a) <= 90 && Math.abs(b) <= 180) return { lat: a, lng: b };
        }
        return dms(s);
    }

    /* ---------- direcciones ---------- */
    function esri(text, ref) {
        var url = 'https://geocode.arcgis.com/arcgis/rest/services/World/GeocodeServer/findAddressCandidates?f=json&maxLocations=1&countryCode=DOM&outFields=Match_addr'
            + '&location=' + ref.lng + ',' + ref.lat + '&SingleLine=' + encodeURIComponent(text);
        return fetch(url).then(function (r) { return r.json(); }).then(function (j) {
            var c = j.candidates && j.candidates[0];
            return c && c.score >= 70 ? { lat: c.location.y, lng: c.location.x, label: c.address, kind: 'address' } : null;
        });
    }
    function osm(text, ref) {
        var url = 'https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=do&accept-language=es&q=' + encodeURIComponent(text)
            + '&viewbox=' + (ref.lng - 0.5) + ',' + (ref.lat + 0.5) + ',' + (ref.lng + 0.5) + ',' + (ref.lat - 0.5);
        return fetch(url).then(function (r) { return r.json(); }).then(function (j) {
            return j && j[0] ? { lat: parseFloat(j[0].lat), lng: parseFloat(j[0].lon), label: j[0].display_name, kind: 'address' } : null;
        });
    }
    function geocode(text, ref) {
        return esri(text, ref).catch(function () { return null; }).then(function (r) {
            return r || osm(text, ref).catch(function () { return null; });
        });
    }

    function resolve(text, ref) {
        var s = String(text || '').trim();
        if (!s) return Promise.resolve(null);
        var c = coords(s);
        if (c) return Promise.resolve({ lat: c.lat, lng: c.lng, label: 'Coordenadas', kind: 'coords' });
        // código Plus: «77CHFQV4+X5», «FQV4+X5», «FQV4+X5 Boca Chica», «FQV4+X5, Andrés»
        var pm = s.match(/(^|\s)([23456789CFGHJMPQRVWX0]{2,8}\+[23456789CFGHJMPQRVWX]{0,7})(?=\s|,|$)/i);
        if (pm && isValid(pm[2])) {
            var code = pm[2].toUpperCase();
            if (isFull(code)) { var f = decode(code); return Promise.resolve({ lat: f.lat, lng: f.lng, label: 'Código Plus ' + code, kind: 'plus' }); }
            var locality = s.replace(pm[2], '').replace(/^[\s,]+|[\s,]+$/g, '');
            var base = locality ? geocode(locality + ', República Dominicana', ref) : Promise.resolve(null);
            return base.then(function (b) {
                var r = b || ref, p = recoverNearest(code, r.lat, r.lng);
                return { lat: p.lat, lng: p.lng, label: 'Código Plus ' + code + (b ? ' (' + locality + ')' : ' (cerca del mapa)'), kind: 'plus' };
            });
        }
        // NIC (solo números) o código de elemento sin espacios: lo resuelve el portal
        if (/^[A-Za-z0-9._\-\/]{1,30}$/.test(s) && !/[a-z]{4,}\s/i.test(s) && (/\d/.test(s))) return Promise.resolve(null);
        return geocode(s, ref);
    }

    window.FtthLocate = { resolve: resolve, coords: coords, encode: encode, decode: decode, recoverNearest: recoverNearest, isValid: isValid };
})();
