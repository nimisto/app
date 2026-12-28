// Nimisto logo kit: the symbol, a white N on a blue grid, and the word "nimisto" next to it.
// Usage (from app/, needs rsvg-convert and ImageMagick): node tools/brand/logo/kit.mjs
// Writes every logo and icon file under public/. Edit the drawing here, never the files.
//
// The symbol is 30 by 30: an even blue that gets darker along the diagonal, and thin light lines that make eight cells
// a side. The N covers the four in the middle, so its edges lie exactly on the lines and its margins are equal.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const PUBLIC = fileURLToPath(new URL('../../../public/', import.meta.url));
// `blue` is nimisto-600 of public/assets/css/app.css, `ink` the darkest grey of the panel.
const C = { blue: '#0052cc', ink: '#101828', white: '#ffffff', light: '#1a66e2', dark: '#0047b3' };
const f = (v) => String(+v.toFixed(3));
const f6 = (v) => String(+v.toFixed(6));

// "nimisto" as outlines: Rubik SemiBold (SIL Open Font License 1.1) with its rounded corners made sharp, the dots as
// wide as the stems, and set 16 units tighter. 1000 units to the em, y up.
const WORD = 'M193 0L63 0L63 520L210 520L210 456Q236 488 277 509Q318 530 377 530Q436 530 480.5 503.5Q525 477 550.5 426.5Q576 376 576 304L576 -0L420 0L420 298Q420 351 394.5 380.5Q369 410 320 410Q273 410 245 380.5Q217 351 217 298L217 -0L193 0ZM804 0L680 0L680 520L829 520L829 -0L804 0ZM804 600L680 600L680 731L829 731L829 600L804 600ZM1063 0L938 0L938 520L1080 520L1080 461Q1100 489 1135.5 509Q1171 529 1220 530Q1336 532 1379 442Q1402 481 1445.5 505.5Q1489 530 1541 530Q1593 530 1635 506.5Q1677 483 1701.5 434.5Q1726 386 1726 310L1726 -0L1579 0L1579 302Q1579 343 1567 366.5Q1555 390 1535.5 400Q1516 410 1492 410Q1471 410 1451.5 400Q1432 390 1419.5 366.5Q1407 343 1407 302L1407 -0L1259 0L1259 302Q1259 343 1247 366.5Q1235 390 1215.5 400Q1196 410 1173 410Q1152 410 1132 399.5Q1112 389 1099.5 366Q1087 343 1087 303L1087 -0L1063 0ZM1955 0L1831 0L1831 520L1980 520L1980 -0L1955 0ZM1955 600L1831 600L1831 731L1980 731L1980 600L1955 600ZM2294 -10Q2232 -10 2187.5 4.5Q2143 19 2115.5 40Q2088 61 2074.5 82.5Q2061 104 2060 119L2057.7 144L2180 144Q2183 144 2186 143Q2189 142 2192 138Q2205 129 2219 117.5Q2233 106 2251.5 98Q2270 90 2298 90Q2331 90 2354 103.5Q2377 117 2377 142Q2377 160 2366.5 172Q2356 184 2327 194Q2298 204 2241 216Q2187 228 2149 248Q2111 268 2092 298.5Q2073 329 2073 372Q2073 411 2097.5 447Q2122 483 2170 506.5Q2218 530 2290 530Q2345 530 2386.5 516.5Q2428 503 2456 482.5Q2484 462 2498.5 440.5Q2513 419 2514 403L2516.4 379L2403 379Q2398 379 2394 380.5Q2390 382 2387 385Q2375 393 2362.5 403.5Q2350 414 2333 422Q2316 430 2289 430Q2256 430 2238.5 415.5Q2221 401 2221 379Q2221 365 2230 353Q2239 341 2267 331Q2295 321 2352 310Q2420 298 2460 274Q2500 250 2517.5 218.5Q2535 187 2535 151Q2535 104 2507 67.5Q2479 31 2425.5 10.5Q2372 -10 2294 -10ZM2952 0L2865 0Q2803 0 2759 20.5Q2715 41 2692.5 84Q2670 127 2670 192L2670 402L2567 402L2567 520L2670 520L2670 710L2818 710L2818 520L2967 520L2967 402L2818 402L2818 204Q2818 166 2831.5 144.5Q2845 123 2879 123L2976 123L2976 -0L2952 0ZM3285 -10Q3202 -10 3146 17.5Q3090 45 3060.5 96Q3031 147 3028 215Q3027 235 3027 260.5Q3027 286 3028 305Q3031 374 3062 424.5Q3093 475 3149 502.5Q3205 530 3285 530Q3364 530 3420 502.5Q3476 475 3507 424.5Q3538 374 3541 305Q3543 286 3543 260.5Q3543 235 3541 215Q3538 147 3508.5 96Q3479 45 3423 17.5Q3367 -10 3285 -10ZM3285 100Q3334 100 3359 130.5Q3384 161 3386 220Q3387 235 3387 260Q3387 285 3386 300Q3384 358 3359 389Q3334 420 3285 420Q3236 420 3210.5 389Q3185 358 3183 300Q3182 285 3182 260Q3182 235 3183 220Q3185 161 3210.5 130.5Q3236 100 3285 100Z';
const WORD_LEFT = 63, WORD_RIGHT = 3543, X_HEIGHT = 520;

const svg = (w, h, viewBox, inner) =>
  `<svg xmlns="http://www.w3.org/2000/svg" width="${f(w)}" height="${f(h)}" viewBox="${viewBox}"><title>Nimisto</title>${inner}</svg>\n`;

const rounded = (size, radius, inner) => radius === 0 ? inner
  : `<clipPath id="r"><rect width="${size}" height="${size}" rx="${radius}"/></clipPath><g clip-path="url(#r)">${inner}</g>`;

// `radius` 0 fills the whole square: systems that cut their own corners want that. Below 24 px the lines would only blur.
const CELL = 30 / 8;
const LINES = Array.from({ length: 7 }, (_, i) => `M${(i + 1) * CELL} 0V30M0 ${(i + 1) * CELL}H30`).join('');
const symbol = (radius = 2.5, lines = true) =>
  `<linearGradient id="n" x1="0" y1="0" x2="1" y2="1"><stop stop-color="${C.light}"/><stop offset="1" stop-color="${C.dark}"/></linearGradient>` +
  rounded(30, radius, '<rect width="30" height="30" fill="url(#n)"/>' + (lines ? `<path d="${LINES}" stroke="${C.white}" stroke-opacity=".17" stroke-width=".1875"/>` : '')) +
  `<path fill="${C.white}" d="M7.5 7.5H11.25L18.75 15V7.5H22.5V22.5H18.75L11.25 15V22.5H7.5Z"/>`;
const icon = (px, radius) => svg(px, px, '0 0 30 30', symbol(radius, px >= 24));

// The logo: the symbol and the word next to it, the small letters centred on the N.
function logo(height, ink) {
  const s = 12 / X_HEIGHT, left = 39.3 - WORD_LEFT * s, w = left + WORD_RIGHT * s;
  return svg(height * w / 30, height, `0 0 ${f(w)} 30`, symbol() +
    `<path transform="translate(${f(left)} 21) scale(${f6(s)} -${f6(s)})" fill="${ink}" d="${WORD}"/>`);
}

const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'nimisto-logo-'));
const write = (file, text) => fs.writeFileSync(path.join(PUBLIC, file), text);
function raster(name, text, to = path.join(PUBLIC, name)) {
  const from = path.join(tmp, path.basename(name) + '.svg');
  fs.writeFileSync(from, text);
  execFileSync('rsvg-convert', [from, '-o', to]);
  return to;
}

write('assets/images/logo.svg', logo(30, C.ink));
write('assets/images/logo-white.svg', logo(30, C.white));
raster('assets/images/email-logo@2x.png', logo(64, C.ink)); // shown at 32 px

write('favicon.svg', icon(32));
raster('favicon-16x16.png', icon(16));
raster('favicon-32x32.png', icon(32));
raster('favicon-120x120.png', icon(120));
execFileSync('magick', [path.join(PUBLIC, 'favicon-16x16.png'), path.join(PUBLIC, 'favicon-32x32.png'),
  raster('48', icon(48), path.join(tmp, '48.png')), path.join(PUBLIC, 'favicon.ico')]);
raster('apple-touch-icon.png', icon(180, 0));
raster('assets/images/android-chrome-192x192.png', icon(192));
raster('assets/images/android-chrome-512x512.png', icon(512));
raster('assets/images/android-chrome-maskable-512x512.png', icon(512, 0));

const png = (name, size, purpose) =>
  ({ src: `/assets/images/${name}.png`, sizes: `${size}x${size}`, type: 'image/png', ...(purpose && { purpose }) });
write('site.webmanifest', JSON.stringify({
  name: 'Nimisto', short_name: 'Nimisto',
  icons: [png('android-chrome-192x192', 192), png('android-chrome-512x512', 512), png('android-chrome-maskable-512x512', 512, 'maskable')],
  theme_color: C.blue, background_color: C.blue, display: 'standalone',
}, null, 4) + '\n');
fs.rmSync(tmp, { recursive: true });
