import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const frontendSource = fs.readFileSync(new URL('../src/data/digos-geography.ts', import.meta.url), 'utf8');
const backendSource = fs.readFileSync(
  new URL('../../backend/app/Support/DigosBarangayCoordinates.php', import.meta.url),
  'utf8',
);

const frontendPoints = new Map(
  [...frontendSource.matchAll(/^\s*(?:'([^']+)'|([A-Za-z]+)):\s*\{\s*psgcCode:\s*'(\d+)',\s*lat:\s*([\d.]+),\s*lng:\s*([\d.]+)\s*\}/gm)]
    .map((match) => [match[1] || match[2], {
      psgcCode: match[3],
      lat: Number(match[4]),
      lng: Number(match[5]),
    }]),
);

const backendPoints = new Map(
  [...backendSource.matchAll(/^\s*'([^']+)'\s*=>\s*\['psgc_code'\s*=>\s*'(\d+)',\s*'lat'\s*=>\s*([\d.]+),\s*'lng'\s*=>\s*([\d.]+)\],?$/gm)]
    .map((match) => [match[1], {
      psgcCode: match[2],
      lat: Number(match[3]),
      lng: Number(match[4]),
    }]),
);

test('all 26 supported Digos barangays have unique points within approved bounds', () => {
  assert.equal(frontendPoints.size, 26);
  assert.equal(new Set([...frontendPoints.values()].map((point) => point.psgcCode)).size, 26);
  assert.equal(
    new Set([...frontendPoints.values()].map((point) => `${point.lat.toFixed(8)},${point.lng.toFixed(8)}`)).size,
    26,
  );

  for (const point of frontendPoints.values()) {
    assert.ok(point.lat >= 6.7215 && point.lat <= 6.9872);
    assert.ok(point.lng >= 125.2525 && point.lng <= 125.3932);
  }
});

test('backend and browser fallback GIS coordinate mirrors remain synchronized', () => {
  assert.equal(backendPoints.size, 26);
  assert.deepEqual(frontendPoints, backendPoints);
});

test('known barangays resolve to their validated representative points', () => {
  const expected = {
    Cogon: [6.75767254, 125.37681606],
    Aplaya: [6.74253724, 125.37262805],
    Dawis: [6.73046508, 125.36769486],
    Sinawilan: [6.77646782, 125.37735282],
    'Zone 1': [6.75879217, 125.35642398],
    'Zone 2': [6.75232643, 125.35453470],
    'Zone 3': [6.74416678, 125.35532422],
  };

  for (const [name, [lat, lng]] of Object.entries(expected)) {
    assert.deepEqual(frontendPoints.get(name), {
      psgcCode: backendPoints.get(name).psgcCode,
      lat,
      lng,
    });
  }
});

test('city map center uses the PSGC 1102403000 area-weighted polygon centroid across backend and frontend', () => {
  const frontendCityPsgc = frontendSource.match(/export const DIGOS_CITY_PSGC_CODE = '(\d+)';/)?.[1];
  const backendCityPsgc = backendSource.match(/public const CITY_PSGC_CODE = '(\d+)';/)?.[1];
  assert.equal(frontendCityPsgc, '1102403000');
  assert.equal(backendCityPsgc, '1102403000');

  const frontendCenterMatch = frontendSource.match(/export const DIGOS_CENTER:\s*\[number,\s*number\]\s*=\s*\[([\d.]+),\s*([\d.]+)\];/);
  const backendCenterMatch = backendSource.match(/public const CENTER\s*=\s*\['lat'\s*=>\s*([\d.]+),\s*'lng'\s*=>\s*([\d.]+)\];/);
  assert.ok(frontendCenterMatch, 'DIGOS_CENTER must be defined in frontend digos-geography.ts');
  assert.ok(backendCenterMatch, 'CENTER must be defined in backend DigosBarangayCoordinates.php');

  const frontendCenter = [Number(frontendCenterMatch[1]), Number(frontendCenterMatch[2])];
  const backendCenter = [Number(backendCenterMatch[1]), Number(backendCenterMatch[2])];
  assert.deepEqual(frontendCenter, backendCenter);

  const geojson = JSON.parse(fs.readFileSync(new URL('../public/data/digos-barangays.geojson', import.meta.url), 'utf8'));
  let totalArea = 0;
  let sumLng = 0;
  let sumLat = 0;
  for (const feature of geojson.features) {
    const polygons = feature.geometry.type === 'Polygon' ? [feature.geometry.coordinates] : feature.geometry.coordinates;
    for (const rings of polygons) {
      const ring = rings[0];
      let areaTwice = 0;
      let lngTotal = 0;
      let latTotal = 0;
      for (let i = 0; i < ring.length - 1; i += 1) {
        const [x0, y0] = ring[i];
        const [x1, y1] = ring[i + 1];
        const cross = x0 * y1 - x1 * y0;
        areaTwice += cross;
        lngTotal += (x0 + x1) * cross;
        latTotal += (y0 + y1) * cross;
      }
      const signedArea = areaTwice / 2;
      const area = Math.abs(signedArea);
      totalArea += area;
      sumLng += (lngTotal / (6 * signedArea)) * area;
      sumLat += (latTotal / (6 * signedArea)) * area;
    }
  }

  assert.equal(frontendCenter[0], Number((sumLat / totalArea).toFixed(8)));
  assert.equal(frontendCenter[1], Number((sumLng / totalArea).toFixed(8)));
});

test('all interactive Digos maps share the canonical DIGOS_CENTER centroid', () => {
  const mapFiles = [
    '../src/app/pages/GISMap.tsx',
    '../src/app/pages/PublicHeatmap.tsx',
    '../src/app/pages/PublicClinics.tsx',
    '../src/app/components/Incidents/IncidentLocationPicker.tsx',
  ];

  for (const file of mapFiles) {
    const source = fs.readFileSync(new URL(file, import.meta.url), 'utf8');
    assert.ok(source.includes('DIGOS_CENTER'), `${file} must use DIGOS_CENTER`);
  }

  const publicClinicsSource = fs.readFileSync(new URL('../src/app/pages/PublicClinics.tsx', import.meta.url), 'utf8');
  assert.ok(!publicClinicsSource.includes('DIGOS_CENTER_COORDS'), 'PublicClinics.tsx must not use legacy DIGOS_CENTER_COORDS');
});

test('every barangay point lies inside its high-resolution GeoJSON boundary polygon', () => {
  const geojson = JSON.parse(fs.readFileSync(new URL('../public/data/digos-barangays.geojson', import.meta.url), 'utf8'));
  assert.equal(geojson.features.length, 26);

  const pointInRing = ([lng, lat], ring) => {
    let inside = false;
    for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
      const [xi, yi] = ring[i];
      const [xj, yj] = ring[j];
      if (((yi > lat) !== (yj > lat)) && (lng < ((xj - xi) * (lat - yi)) / (yj - yi) + xi)) {
        inside = !inside;
      }
    }
    return inside;
  };

  for (const feature of geojson.features) {
    const ring = feature.geometry.coordinates[0];
    assert.ok(ring.length >= 10, `${feature.properties.name} should use high-resolution geometry (${ring.length} pts)`);
    const point = frontendPoints.get(feature.properties.name);
    assert.ok(point, `Missing frontend point for ${feature.properties.name}`);
    assert.equal(point.psgcCode, feature.properties.psgc_code);
    assert.ok(pointInRing([point.lng, point.lat], ring), `${feature.properties.name} point must lie inside boundary`);
  }
});
