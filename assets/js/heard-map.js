/**
 * Heard Around the World map (/heard/): a navy dot per tower, a gold dot per listening town,
 * and a dashed great-circle line between them. Data comes from flxlm_heard_reports()
 * via wp_localize_script (window.flxlmHeard). fldn#3260.
 */
(function () {
	'use strict';
	var el = document.getElementById('heard-map');
	if (!el || typeof L === 'undefined' || !window.flxlmHeard) {
		return;
	}
	var data = window.flxlmHeard;
	var NAVY = '#003b5b';
	var GOLD = '#e3a72f';

	var map = L.map(el, { scrollWheelZoom: false, worldCopyJump: true });
	L.tileLayer('https://services.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Light_Gray_Base/MapServer/tile/{z}/{y}/{x}', {
		attribution: 'Tiles &copy; Esri, HERE, Garmin, USGS',
		maxZoom: 8
	}).addTo(map);

	function esc(s) {
		return String(s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	// Points along the great circle from a to b ([lat, lng]).
	function arc(a, b, n) {
		var r = Math.PI / 180;
		var la1 = a[0] * r, lo1 = a[1] * r, la2 = b[0] * r, lo2 = b[1] * r;
		var d = 2 * Math.asin(Math.sqrt(Math.pow(Math.sin((la2 - la1) / 2), 2) + Math.cos(la1) * Math.cos(la2) * Math.pow(Math.sin((lo2 - lo1) / 2), 2)));
		var pts = [];
		for (var i = 0; i <= n; i++) {
			var f = i / n, A = Math.sin((1 - f) * d) / Math.sin(d), B = Math.sin(f * d) / Math.sin(d);
			var x = A * Math.cos(la1) * Math.cos(lo1) + B * Math.cos(la2) * Math.cos(lo2);
			var y = A * Math.cos(la1) * Math.sin(lo1) + B * Math.cos(la2) * Math.sin(lo2);
			var z = A * Math.sin(la1) + B * Math.sin(la2);
			pts.push([Math.atan2(z, Math.sqrt(x * x + y * y)) / r, Math.atan2(y, x) / r]);
		}
		return pts;
	}

	var bounds = [];
	Object.keys(data.tx).forEach(function (call) {
		var t = data.tx[call];
		bounds.push([t.lat, t.lng]);
		L.circleMarker([t.lat, t.lng], { radius: 7, color: '#fff', weight: 2, fillColor: NAVY, fillOpacity: 1 })
			.addTo(map).bindPopup('<b>' + esc(t.label) + '</b><br>Our tower');
	});
	data.heard.forEach(function (h) {
		var t = data.tx[h.station];
		if (!t) { return; }
		bounds.push([h.lat, h.lng]);
		L.polyline(arc([t.lat, t.lng], [h.lat, h.lng], 64), { color: NAVY, weight: 2, dashArray: '6 6', opacity: 0.7 }).addTo(map);
		L.circleMarker([h.lat, h.lng], { radius: 9, color: NAVY, weight: 2, fillColor: GOLD, fillOpacity: 1 })
			.addTo(map)
			.bindPopup('<b>' + esc(h.station) + '</b> heard in ' + esc(h.place) + '<br>' + esc(h.date) + ' &middot; ' + esc(h.miles) + '<br><a href="#' + esc(h.id) + '">Read the story</a>');
	});
	map.fitBounds(bounds, { padding: [40, 40] });
})();
