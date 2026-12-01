import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router';
import { DIGOS_BARANGAY_POINTS, DIGOS_BOUNDS } from '../../../data/digos-geography';
import { loadDigosBoundaries, type BarangayBoundaries } from '../../../lib/maplibre/geo';

export type MiniMapBarangay = {
  name: string;
  cases: number;
  level: string;
};

const SVG_WIDTH = 220;
const SVG_HEIGHT = 240;
const PAD = 12;

function projectLngLat(lng: number, lat: number): [number, number] {
  const [[south, west], [north, east]] = DIGOS_BOUNDS;
  const x = PAD + ((lng - west) / (east - west)) * (SVG_WIDTH - PAD * 2);
  const y = SVG_HEIGHT - PAD - ((lat - south) / (north - south)) * (SVG_HEIGHT - PAD * 2);
  return [x, y];
}

function ringToPath(ring: number[][]): string {
  return ring
    .map(([lng, lat], idx) => {
      const [x, y] = projectLngLat(lng, lat);
      return `${idx === 0 ? 'M' : 'L'}${x.toFixed(1)},${y.toFixed(1)}`;
    })
    .join(' ') + ' Z';
}

function featureToPath(geometry: GeoJSON.Geometry): string {
  if (geometry.type === 'Polygon') {
    return geometry.coordinates.map(ringToPath).join(' ');
  }
  if (geometry.type === 'MultiPolygon') {
    return geometry.coordinates.flatMap((poly) => poly.map(ringToPath)).join(' ');
  }
  return '';
}

function getPolygonFill(cases: number, level: string): string {
  if (level === 'Critical' || level === 'High') return '#FCA5A5';
  if (level === 'Moderate' || cases >= 3) return '#FDE68A';
  if (cases > 0) return '#99F6E4';
  return '#E2E8F0';
}

export function DigosMiniMap({ barangays }: { barangays: MiniMapBarangay[] }) {
  const [boundaries, setBoundaries] = useState<BarangayBoundaries | null>(null);

  useEffect(() => {
    let cancelled = false;
    loadDigosBoundaries()
      .then((collection) => {
        if (!cancelled) setBoundaries(collection);
      })
      .catch(() => undefined);
    return () => {
      cancelled = true;
    };
  }, []);

  const barangayLookup = useMemo(
    () => new Map(barangays.map((b) => [b.name, b])),
    [barangays],
  );

  const hotspotPoints = useMemo(() => {
    return barangays
      .filter((b) => b.cases > 0)
      .slice(0, 5)
      .flatMap((b) => {
        const point = DIGOS_BARANGAY_POINTS[b.name];
        if (!point) return [];
        const [cx, cy] = projectLngLat(point.lng, point.lat);
        return [{ ...b, cx, cy }];
      });
  }, [barangays]);

  return (
    <Link
      to="/gis-map"
      aria-label="Open interactive Digos City GIS heatmap"
      className="group relative flex flex-col justify-between overflow-hidden rounded-2xl border border-emerald-900/10 bg-gradient-to-br from-emerald-50/80 via-teal-50/40 to-slate-50 p-3 transition-all hover:border-emerald-600/30 hover:shadow-sm"
    >
      <div className="flex items-center justify-between gap-2 text-[11px] font-semibold text-slate-500">
        <span className="truncate text-slate-700">Digos City</span>
        <span className="rounded-full bg-white/90 px-2 py-0.5 text-[10px] font-bold text-emerald-700 ring-1 ring-emerald-900/10">
          26 Brgys
        </span>
      </div>

      <div className="relative my-1.5 flex items-center justify-center">
        <svg
          viewBox={`0 0 ${SVG_WIDTH} ${SVG_HEIGHT}`}
          className="h-36 w-full max-w-[170px] drop-shadow-[0_2px_6px_rgba(15,118,110,0.08)]"
          role="img"
          aria-label="Digos City barangay choropleth preview"
        >
          {boundaries ? (
            boundaries.features.map((feature) => {
              const info = barangayLookup.get(feature.properties.name);
              const cases = info?.cases ?? 0;
              const level = info?.level ?? 'Low';
              return (
                <path
                  key={feature.properties.psgc_code}
                  d={featureToPath(feature.geometry)}
                  fill={getPolygonFill(cases, level)}
                  fillOpacity={cases > 0 ? 0.9 : 0.65}
                  stroke="#0F766E"
                  strokeOpacity={0.45}
                  strokeWidth={0.8}
                >
                  <title>{`${feature.properties.name}: ${cases} case${cases === 1 ? '' : 's'}`}</title>
                </path>
              );
            })
          ) : (
            <rect
              x={24}
              y={24}
              width={SVG_WIDTH - 48}
              height={SVG_HEIGHT - 48}
              rx={16}
              fill="#CCFBF1"
              fillOpacity={0.5}
              stroke="#0F766E"
              strokeOpacity={0.25}
              strokeDasharray="4 4"
            />
          )}

          {hotspotPoints.map((spot, idx) => (
            <g key={spot.name}>
              <circle
                cx={spot.cx}
                cy={spot.cy}
                r={idx === 0 ? 11 : 8}
                fill={spot.level === 'Critical' || spot.level === 'High' ? '#EF4444' : '#0D9488'}
                fillOpacity={0.22}
              />
              <circle
                cx={spot.cx}
                cy={spot.cy}
                r={idx === 0 ? 4.5 : 3.2}
                fill={spot.level === 'Critical' || spot.level === 'High' ? '#DC2626' : '#0F766E'}
                stroke="#FFFFFF"
                strokeWidth={1.2}
              />
            </g>
          ))}
        </svg>
      </div>

      <div className="flex items-center justify-between gap-2 text-[10px] font-semibold text-slate-500">
        <span className="inline-flex items-center gap-1">
          <span className="h-2 w-2 rounded-full bg-teal-300" />
          Active
        </span>
        <span className="inline-flex items-center gap-1">
          <span className="h-2 w-2 rounded-full bg-amber-300" />
          Mod
        </span>
        <span className="inline-flex items-center gap-1">
          <span className="h-2 w-2 rounded-full bg-rose-400" />
          High
        </span>
      </div>
    </Link>
  );
}
