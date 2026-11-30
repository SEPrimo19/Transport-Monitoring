/*
 * Removes out-and-back spurs and small loops from a generated route line.
 *
 * Why: when a via-point snaps onto a side street, a one-way lane or the other carriageway,
 * the routing service drives into it and back out, leaving a spur or a block-sized loop.
 * Both come back to a point the line already passed. We cut everything between the two
 * visits (the detour) and keep the through route.
 *
 * Input/output: array of [lat, lng]. Pure function, no DOM, no Leaflet.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) { module.exports = factory(); }
    else { root.RouteDetourTrim = factory(); }
}(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    var DEFAULTS = {
        revisitMeters: 8,     // two vertices closer than this count as the same spot
        minDetourMeters: 30,  // a revisit must follow at least this much travel (skips dense vertices)
        maxDetourMeters: 1200 // longer returns are real road geometry, not a detour
    };

    function meters(a, b) {
        var R = 6371008.8, rad = Math.PI / 180;
        var dLat = (b[0] - a[0]) * rad, dLng = (b[1] - a[1]) * rad;
        var x = dLng * Math.cos(((a[0] + b[0]) / 2) * rad);
        return Math.sqrt(dLat * dLat + x * x) * R;
    }

    /** @returns {{points:Array, removedDetours:number, removedPoints:number}} */
    function trim(points, options) {
        var o = Object.assign({}, DEFAULTS, options || {});
        var pts = points.slice();
        var removedDetours = 0, removedPoints = 0;
        if (pts.length < 4) return { points: pts, removedDetours: 0, removedPoints: 0 };

        var i = 0;
        while (i < pts.length - 2) {
            var travelled = 0, cut = -1;
            for (var j = i + 1; j < pts.length; j++) {
                travelled += meters(pts[j - 1], pts[j]);
                if (travelled > o.maxDetourMeters) break;
                if (j >= i + 2 && travelled >= o.minDetourMeters &&
                    meters(pts[i], pts[j]) <= o.revisitMeters) {
                    cut = j; // keep scanning: the last revisit inside the window removes the most
                }
            }
            if (cut > 0) {
                removedPoints += cut - i; // drops i+1..cut; pts[i] stays as the junction
                removedDetours++;
                pts.splice(i + 1, cut - i);
            } else {
                i++;
            }
        }
        return { points: pts, removedDetours: removedDetours, removedPoints: removedPoints };
    }

    return { trim: trim, meters: meters, DEFAULTS: DEFAULTS };
}));
