<?php

namespace App\Support;

final class DigosBarangayCoordinates
{
    public const SOURCE = 'PSA PSGC / NAMRIA high-resolution barangay boundaries (faeldon/philippines-json-maps v1.1.1, PSGC 1102403000)';

    public const CITY_PSGC_CODE = '1102403000';

    public const BOUNDS = [
        'south' => 6.7215,
        'west' => 125.2525,
        'north' => 6.9872,
        'east' => 125.3932,
    ];

    /** Area-weighted geographic centroid of Digos City (PSGC 1102403000) across all 26 barangay polygons. */
    public const CENTER = ['lat' => 6.83945452, 'lng' => 125.31664411];

    /**
     * Interior polygon centroids calculated from high-resolution PSA PSGC barangay boundaries.
     *
     * @var array<string, array{psgc_code: string, lat: float, lng: float}>
     */
    public const POINTS = [
        'Aplaya' => ['psgc_code' => '1102403001', 'lat' => 6.74253724, 'lng' => 125.37262805],
        'Balabag' => ['psgc_code' => '1102403002', 'lat' => 6.85550906, 'lng' => 125.26981619],
        'San Jose' => ['psgc_code' => '1102403003', 'lat' => 6.73111950, 'lng' => 125.35518584],
        'Binaton' => ['psgc_code' => '1102403004', 'lat' => 6.84660963, 'lng' => 125.33717144],
        'Cogon' => ['psgc_code' => '1102403005', 'lat' => 6.75767254, 'lng' => 125.37681606],
        'Colorado' => ['psgc_code' => '1102403006', 'lat' => 6.75626689, 'lng' => 125.29601522],
        'Dawis' => ['psgc_code' => '1102403007', 'lat' => 6.73046508, 'lng' => 125.36769486],
        'Dulangan' => ['psgc_code' => '1102403008', 'lat' => 6.84098739, 'lng' => 125.31286933],
        'Goma' => ['psgc_code' => '1102403009', 'lat' => 6.85200206, 'lng' => 125.29055867],
        'Igpit' => ['psgc_code' => '1102403010', 'lat' => 6.73312789, 'lng' => 125.31604100],
        'Kiagot' => ['psgc_code' => '1102403011', 'lat' => 6.78082133, 'lng' => 125.35805711],
        'Lungag' => ['psgc_code' => '1102403012', 'lat' => 6.79567501, 'lng' => 125.27604518],
        'Mahayahay' => ['psgc_code' => '1102403013', 'lat' => 6.79728957, 'lng' => 125.29231525],
        'Matti' => ['psgc_code' => '1102403014', 'lat' => 6.76710899, 'lng' => 125.30514657],
        'Kapatagan' => ['psgc_code' => '1102403019', 'lat' => 6.92668005, 'lng' => 125.31359696],
        'Ruparan' => ['psgc_code' => '1102403020', 'lat' => 6.79062017, 'lng' => 125.32990715],
        'San Agustin' => ['psgc_code' => '1102403021', 'lat' => 6.78051546, 'lng' => 125.31490326],
        'San Miguel' => ['psgc_code' => '1102403022', 'lat' => 6.73785067, 'lng' => 125.34181673],
        'San Roque' => ['psgc_code' => '1102403023', 'lat' => 6.78046842, 'lng' => 125.28689249],
        'Sinawilan' => ['psgc_code' => '1102403024', 'lat' => 6.77646782, 'lng' => 125.37735282],
        'Soong' => ['psgc_code' => '1102403025', 'lat' => 6.81005267, 'lng' => 125.35287035],
        'Tiguman' => ['psgc_code' => '1102403026', 'lat' => 6.75155084, 'lng' => 125.32443602],
        'Tres De Mayo' => ['psgc_code' => '1102403027', 'lat' => 6.77025752, 'lng' => 125.33878007],
        'Zone 1' => ['psgc_code' => '1102403028', 'lat' => 6.75879217, 'lng' => 125.35642398],
        'Zone 2' => ['psgc_code' => '1102403029', 'lat' => 6.75232643, 'lng' => 125.35453470],
        'Zone 3' => ['psgc_code' => '1102403030', 'lat' => 6.74416678, 'lng' => 125.35532422],
    ];

    /**
     * @return array{lat: float, lng: float}|null
     */
    public static function forName(?string $name): ?array
    {
        if ($name === null || ! isset(self::POINTS[$name])) {
            return null;
        }

        return [
            'lat' => self::POINTS[$name]['lat'],
            'lng' => self::POINTS[$name]['lng'],
        ];
    }
}
