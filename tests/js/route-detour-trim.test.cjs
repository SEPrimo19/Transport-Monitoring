// Run: node --test tests/js/route-detour-trim.test.cjs
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
// public/js is a browser script (the package is type=module), so load it in a sandbox.
const sandbox = { self: {} };
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js/route-detour-trim.js'), 'utf8'), sandbox);
const { trim, meters } = sandbox.self.RouteDetourTrim;

// ~0.0003 deg lat = 33 m. A straight road going north, one vertex every ~33 m.
const road = (n, lat0 = 12.0, lng = 124.0) =>
    Array.from({ length: n }, (_, k) => [lat0 + k * 0.0003, lng]);

test('a clean route is returned unchanged', () => {
    const r = trim(road(30));
    assert.strictEqual(r.removedDetours, 0);
    assert.strictEqual(r.points.length, 30);
});

test('dense vertices on a straight road are not treated as a revisit', () => {
    const dense = Array.from({ length: 200 }, (_, k) => [12 + k * 0.00002, 124]); // ~2 m apart
    assert.strictEqual(trim(dense).removedDetours, 0);
});

test('an out-and-back spur is cut and the through route kept', () => {
    const main = road(20);
    const spurOut = [[main[9][0], 124.0003], [main[9][0], 124.0006], [main[9][0], 124.0009]];
    const spurBack = spurOut.slice().reverse();
    const line = [...main.slice(0, 10), ...spurOut, ...spurBack, main[9], ...main.slice(10)];
    const r = trim(line);
    assert.strictEqual(r.removedDetours, 1);
    assert.deepStrictEqual(r.points, main);
});

test('a block loop that returns to the same junction is cut', () => {
    const main = road(20);
    const j = main[9];
    const loop = [[j[0], 124.0005], [j[0] + 0.0005, 124.0005], [j[0] + 0.0005, 124.0], [j[0], 124.0]];
    // 'loop' ends at the junction again (same coords as j)
    const line = [...main.slice(0, 10), ...loop.slice(0, 3), j, ...main.slice(10)];
    const r = trim(line);
    assert.strictEqual(r.removedDetours, 1);
    assert.deepStrictEqual(r.points, main);
});

test('a big loop longer than the window (real geometry) is kept', () => {
    // ~0.0045 deg = ~500 m per side, perimeter ~2 km, returning to the start vertex
    const d = 0.0045, step = 0.0003;
    const side = (f) => Array.from({ length: Math.round(d / step) }, (_, k) => f(k * step));
    const loop = [
        ...side((t) => [12 + t, 124]),
        ...side((t) => [12 + d, 124 + t]),
        ...side((t) => [12 + d - t, 124 + d]),
        ...side((t) => [12, 124 + d - t]),
        [12, 124]
    ];
    const r = trim(loop, { maxDetourMeters: 1200 });
    assert.strictEqual(r.removedDetours, 0);
    assert.strictEqual(r.points.length, loop.length);
});

test('two detours in one line are both removed', () => {
    const main = road(40);
    const spur = (k) => [[main[k][0], 124.0003], [main[k][0], 124.0003]];
    const withSpur = (k) => [main[k], ...spur(k), main[k]];
    const line = [...main.slice(0, 10), ...withSpur(10), ...main.slice(11, 25), ...withSpur(25), ...main.slice(26)];
    const r = trim(line);
    assert.strictEqual(r.removedDetours, 2);
    assert.strictEqual(r.points.length, main.length);
});

test('meters is roughly right', () => {
    assert.ok(Math.abs(meters([12, 124], [12.001, 124]) - 111.2) < 1);
});
