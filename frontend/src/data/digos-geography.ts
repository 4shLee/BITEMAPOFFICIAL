export type DigosBarangayPoint = {
  psgcCode: string;
  lat: number;
  lng: number;
};

export const DIGOS_GEOGRAPHY_SOURCE =
  'PSA PSGC / NAMRIA high-resolution barangay boundaries (faeldon/philippines-json-maps v1.1.1, PSGC 1102403000)';

export const DIGOS_CITY_PSGC_CODE = '1102403000';

export const DIGOS_BOUNDS: [[number, number], [number, number]] = [
  [6.7215, 125.2525],
  [6.9872, 125.3932],
];

/** Area-weighted geographic centroid of Digos City (PSGC 1102403000) across all 26 barangay polygons. */
export const DIGOS_CENTER: [number, number] = [6.83945452, 125.31664411];

export const DIGOS_BARANGAY_POINTS: Record<string, DigosBarangayPoint> = {
  Aplaya: { psgcCode: '1102403001', lat: 6.74253724, lng: 125.37262805 },
  Balabag: { psgcCode: '1102403002', lat: 6.85550906, lng: 125.26981619 },
  'San Jose': { psgcCode: '1102403003', lat: 6.73111950, lng: 125.35518584 },
  Binaton: { psgcCode: '1102403004', lat: 6.84660963, lng: 125.33717144 },
  Cogon: { psgcCode: '1102403005', lat: 6.75767254, lng: 125.37681606 },
  Colorado: { psgcCode: '1102403006', lat: 6.75626689, lng: 125.29601522 },
  Dawis: { psgcCode: '1102403007', lat: 6.73046508, lng: 125.36769486 },
  Dulangan: { psgcCode: '1102403008', lat: 6.84098739, lng: 125.31286933 },
  Goma: { psgcCode: '1102403009', lat: 6.85200206, lng: 125.29055867 },
  Igpit: { psgcCode: '1102403010', lat: 6.73312789, lng: 125.31604100 },
  Kiagot: { psgcCode: '1102403011', lat: 6.78082133, lng: 125.35805711 },
  Lungag: { psgcCode: '1102403012', lat: 6.79567501, lng: 125.27604518 },
  Mahayahay: { psgcCode: '1102403013', lat: 6.79728957, lng: 125.29231525 },
  Matti: { psgcCode: '1102403014', lat: 6.76710899, lng: 125.30514657 },
  Kapatagan: { psgcCode: '1102403019', lat: 6.92668005, lng: 125.31359696 },
  Ruparan: { psgcCode: '1102403020', lat: 6.79062017, lng: 125.32990715 },
  'San Agustin': { psgcCode: '1102403021', lat: 6.78051546, lng: 125.31490326 },
  'San Miguel': { psgcCode: '1102403022', lat: 6.73785067, lng: 125.34181673 },
  'San Roque': { psgcCode: '1102403023', lat: 6.78046842, lng: 125.28689249 },
  Sinawilan: { psgcCode: '1102403024', lat: 6.77646782, lng: 125.37735282 },
  Soong: { psgcCode: '1102403025', lat: 6.81005267, lng: 125.35287035 },
  Tiguman: { psgcCode: '1102403026', lat: 6.75155084, lng: 125.32443602 },
  'Tres De Mayo': { psgcCode: '1102403027', lat: 6.77025752, lng: 125.33878007 },
  'Zone 1': { psgcCode: '1102403028', lat: 6.75879217, lng: 125.35642398 },
  'Zone 2': { psgcCode: '1102403029', lat: 6.75232643, lng: 125.35453470 },
  'Zone 3': { psgcCode: '1102403030', lat: 6.74416678, lng: 125.35532422 },
};

export function getDigosBarangayPoint(name?: string | null) {
  return name ? DIGOS_BARANGAY_POINTS[name] ?? null : null;
}
