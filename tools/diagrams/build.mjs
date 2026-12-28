/**
 * Draw the diagrams of the documentation, described in diagrams.mjs, into docs/images/<name>.svg and <name>-dark.svg.
 * Texts become outlines, because a picture on GitHub cannot load a font.
 *
 *   npm run diagrams             write the pictures
 *   npm run diagrams -- --check  fail if a picture does not belong to its description
 */
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import opentype from 'opentype.js';
import diagrams from './diagrams.mjs';

const root = join(import.meta.dirname, '../..'), out = join(root, 'docs/images');
const load = (path) => { const file = readFileSync(join(root, 'node_modules/@expo-google-fonts/inter', path)); return opentype.parse(file.buffer.slice(file.byteOffset, file.byteOffset + file.byteLength)); };
const regular = load('400Regular/Inter_400Regular.ttf'), medium = load('500Medium/Inter_500Medium.ttf'), semibold = load('600SemiBold/Inter_600SemiBold.ttf');
const palettes = {
    '': { text: '#0d1626', dim: '#56627a', card: '#ffffff', edge: '#d3ddee', area: '#f3f6fc', areaEdge: '#e3eaf6', key: '#0047b3', keyDim: '#cfe0ff', tile: '#e6effe', icon: '#0052cc', line: '#8495b3', main: '#0052cc', page: '#ffffff' },
    '-dark': { text: '#eef3fc', dim: '#a3b1cb', card: '#212b3f', edge: '#36435e', area: '#1a2130', areaEdge: '#283246', key: '#0f56c4', keyDim: '#d3e3ff', tile: '#1d3c70', icon: '#8dbaff', line: '#7485a6', main: '#5c9dff', page: '#17181c' },
};
// Heroicons, the icons of the panel (MIT)
const icons = {
    globe: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18Zm0 0c2.485 0 4.5-4.03 4.5-9S14.485 3 12 3m0 18c-2.485 0-4.5-4.03-4.5-9S9.515 3 12 3M3.6 9h16.8M3.6 15h16.8',
    terminal: 'm6.75 7.5 3 2.25-3 2.25m4.5 0h3m-9 8.25h13.5A2.25 2.25 0 0 0 21 18V6a2.25 2.25 0 0 0-2.25-2.25H5.25A2.25 2.25 0 0 0 3 6v12a2.25 2.25 0 0 0 2.25 2.25Z',
    window: 'M3 8.25V18a2.25 2.25 0 0 0 2.25 2.25h13.5A2.25 2.25 0 0 0 21 18V8.25m-18 0V6a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 6v2.25m-18 0h18M5.25 6h.008v.008H5.25V6ZM7.5 6h.008v.008H7.5V6Zm2.25 0h.008v.008H9.75V6Z',
    lock: 'M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z',
    bolt: 'm3.75 13.5 10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75Z',
    database: 'M20.25 6.375c0 2.278-3.694 4.125-8.25 4.125S3.75 8.653 3.75 6.375m16.5 0c0-2.278-3.694-4.125-8.25-4.125S3.75 4.097 3.75 6.375m16.5 0v11.25c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125V6.375m16.5 5.625c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125',
    server: 'M21.75 17.25v-.228a4.5 4.5 0 0 0-.12-1.03l-2.268-9.64a3.375 3.375 0 0 0-3.285-2.602H7.923a3.375 3.375 0 0 0-3.285 2.602l-2.268 9.64a4.5 4.5 0 0 0-.12 1.03v.228m19.5 0a3 3 0 0 1-3 3H5.25a3 3 0 0 1-3-3m19.5 0a3 3 0 0 0-3-3H5.25a3 3 0 0 0-3 3m16.5 0h.008v.008h-.008v-.008Zm-3 0h.008v.008h-.008v-.008Z',
};
const symbol = readFileSync(join(root, 'public/favicon.svg'), 'utf8').replace(/<\?xml[^>]*>|<title>.*?<\/title>/g, '').trim();
const write = (font, text, x, y, size, fill) => font.getPath(text, x, y, size).toSVG(1).replace('<path', `<path fill="${fill}"`);

function draw(name, { height, areas = [], cards, lines }, c) {
    const W = 720, PAD = 4, fail = (text) => { throw new Error(`${name}: ${text}`); };
    const boxes = [...areas, ...Object.values(cards)];
    for (const [x, y, w, h] of boxes) if (x < 0 || y < 0 || x + w > W || y + h > height) fail(`something at ${x}, ${y} leaves the sheet`);
    const onEdge = ([x, y]) => boxes.some(([bx, by, w, h]) => ((x === bx || x === bx + w) && y >= by && y <= by + h) || ((y === by || y === by + h) && x >= bx && x <= bx + w));
    const onLine = ([x, y], self) => lines.some(([points]) => points !== self && points.slice(1).some(([bx, by], i) => { const [ax, ay] = points[i]; return x >= Math.min(ax, bx) && x <= Math.max(ax, bx) && y >= Math.min(ay, by) && y <= Math.max(ay, by); }));

    let svg = areas.map(([x, y, w, h, title]) => `<rect x="${x + 0.5}" y="${y + 0.5}" width="${w - 1}" height="${h - 1}" rx="16" fill="${c.area}" stroke="${c.areaEdge}"/>${write(medium, title, x + 20, y + 28, 13, c.dim)}`).join('');
    const labels = [];
    for (const [points, label, { main, plain, at } = {}] of lines) {
        points.slice(1).forEach(([x, y], i) => { if (x !== points[i][0] && y !== points[i][1]) fail(`the line to ${x}, ${y} is not straight`); });
        for (const end of [points[0], points.at(-1)]) if (!onEdge(end) && !onLine(end, points)) fail(`the line end ${end} touches nothing`);
        const colour = main ? c.main : c.line, [ex, ey] = points.at(-1), [px, py] = points.at(-2), dx = Math.sign(ex - px), dy = Math.sign(ey - py);
        const stop = plain ? [ex, ey] : [ex - dx * 7, ey - dy * 7], R = 12;
        let path = `M${points[0]}`;
        points.slice(1, -1).forEach(([x, y], i) => {
            const [ax, ay] = points[i], [bx, by] = points[i + 2], r = Math.min(R, (Math.abs(x - ax) + Math.abs(y - ay)) / 2, (Math.abs(bx - x) + Math.abs(by - y)) / 2);
            path += `L${x - Math.sign(x - ax) * r},${y - Math.sign(y - ay) * r}Q${x},${y} ${x + Math.sign(bx - x) * r},${y + Math.sign(by - y) * r}`;
        });
        svg += `<path d="${path}L${stop}" fill="none" stroke="${colour}" stroke-width="${main ? 2 : 1.5}"/>`;
        if (!plain) svg += `<path d="M${ex},${ey}L${ex - dx * 9 - dy * 5},${ey - dy * 9 - dx * 5}L${ex - dx * 9 + dy * 5},${ey - dy * 9 + dx * 5}z" fill="${colour}" stroke="${colour}" stroke-linejoin="round"/>`;
        if (label) {
            const [x, y] = at ?? [(px + ex) / 2 - dx * 3, (py + ey) / 2 - dy * 3], w = medium.getAdvanceWidth(label, 12.5) + 12;
            const inside = areas.some(([ax, ay, aw, ah]) => x > ax && x < ax + aw && y > ay && y < ay + ah);
            labels.push(`<rect x="${x - w / 2}" y="${y - 10}" width="${w}" height="20" rx="6" fill="${inside ? c.area : c.page}"/>${write(medium, label, x - w / 2 + 6, y + 4.5, 12.5, main ? c.main : c.dim)}`);
        }
    }
    for (const [x, y, w, h, icon, title, text, tone] of Object.values(cards)) {
        const key = tone === 'key' || icon === 'nimisto', tall = h > 100, left = x + (icon && !tall ? 60 : 16), middle = y + h / 2 + (tall ? 20 : 0);
        // A tall card has everything in its centre, a flat one the icon on the left
        const start = (font, line, size) => tall ? x + (w - font.getAdvanceWidth(line, size)) / 2 : left;
        for (const [font, line, size] of [[semibold, title, 14.5], [regular, text, 12.5]]) if (left + font.getAdvanceWidth(line, size) > x + w - 10) fail(`"${line}" is too long for its card`);
        svg += `<rect x="${x + 0.5}" y="${y + 2}" width="${w - 1}" height="${h - 1}" rx="12" fill="#0a2050" opacity=".07"/><rect x="${x + 0.5}" y="${y + 0.5}" width="${w - 1}" height="${h - 1}" rx="12" fill="${key ? c.key : c.card}" stroke="${key ? c.key : c.edge}"/>`;
        const ix = tall ? x + w / 2 - 17 : x + 14, iy = tall ? middle - 58 : middle - 17;
        if (icon === 'nimisto') svg += symbol.replace('<svg', `<svg x="${ix}" y="${iy}"`).replace(/ width="[^"]*"/, ' width="34"').replace(/ height="[^"]*"/, ' height="34"');
        else if (icon) svg += `<rect x="${ix}" y="${iy}" width="34" height="34" rx="9" fill="${c.tile}"/><g transform="translate(${ix + 7} ${iy + 7}) scale(.8333)"><path d="${icons[icon] ?? fail(`no icon ${icon}`)}" fill="none" stroke="${c.icon}" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></g>`;
        svg += write(semibold, title, start(semibold, title, 14.5), text ? middle - 3 : middle + 5, 14.5, key ? '#ffffff' : c.text) + (text ? write(regular, text, start(regular, text, 12.5), middle + 16, 12.5, key ? c.keyDim : c.dim) : '');
    }
    return `<svg xmlns="http://www.w3.org/2000/svg" width="${W + 2 * PAD}" height="${height + 2 * PAD}" viewBox="0 0 ${W + 2 * PAD} ${height + 2 * PAD}"><g transform="translate(${PAD} ${PAD})">${svg}${labels.join('')}</g></svg>\n`;
}

const check = process.argv.includes('--check'), stale = [];
mkdirSync(out, { recursive: true });
for (const [name, diagram] of Object.entries(diagrams)) for (const [suffix, palette] of Object.entries(palettes)) {
    const svg = draw(name, diagram, palette), target = join(out, `${name}${suffix}.svg`);
    if (!check) { writeFileSync(target, svg); continue; }
    let old = '';
    try { old = readFileSync(target, 'utf8'); } catch { /* a missing picture counts as out of date */ }
    if (old !== svg) stale.push(target);
}
if (stale.length) { console.error(`Run "npm run diagrams", these pictures are out of date:\n${stale.join('\n')}`); process.exitCode = 1; } else console.log(check ? 'The diagrams are up to date' : `Drew ${Object.keys(diagrams).length} diagrams`);
