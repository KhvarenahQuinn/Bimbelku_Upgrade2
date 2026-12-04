export const DEFAULT_MAP_CENTER = {
  lat: -7.79558,
  lng: 110.36949,
} as const;

export const DEFAULT_UNSET_ZOOM = 13;
export const DEFAULT_SELECTED_ZOOM = 16;
export const MIN_ZOOM = 5;
export const MAX_ZOOM = 19;
export const TILE_SIZE = 256;
export const MAX_MERCATOR_LAT = 85.05112878;

export interface LatLng {
  lat: number;
  lng: number;
}

export interface WorldPoint {
  x: number;
  y: number;
}

export interface NominatimAddress {
  city?: string;
  municipality?: string;
  regency?: string;
  county?: string;
  state_district?: string;
  town?: string;
  city_district?: string;
  state?: string;
}

export interface NominatimSearchResult {
  placeId: string;
  displayName: string;
  lat: number;
  lng: number;
  city?: string | null;
}

export function extractIndonesianCityRegency(address?: NominatimAddress | null): string | null {
  if (!address || typeof address !== "object") return null;

  const candidates: Array<{ value: unknown; kind: "city" | "regency" | "town" }> = [
    { value: address.city, kind: "city" },
    { value: address.municipality, kind: "city" },
    { value: address.regency, kind: "regency" },
    { value: address.county, kind: "regency" },
    { value: address.state_district, kind: "regency" },
    { value: address.town, kind: "town" },
  ];

  for (const { value, kind } of candidates) {
    if (typeof value !== "string") continue;
    const raw = value.replace(/\s+/g, " ").trim();
    if (!raw) continue;

    // Strip English "Regency" / "City" noise and normalize Indonesian administrative prefixes cleanly.
    const kotaAdminMatch = raw.match(/^Kota\s+Administrasi\s+(.+)$/i);
    if (kotaAdminMatch?.[1]) {
      return `Kota ${kotaAdminMatch[1].trim()}`;
    }
    const kotaPrefixMatch = raw.match(/^Kota\s+(.+)$/i);
    if (kotaPrefixMatch?.[1]) {
      return `Kota ${kotaPrefixMatch[1].trim()}`;
    }
    const kabPrefixMatch = raw.match(/^(?:Kabupaten|Kab\.?)\s+(.+)$/i);
    if (kabPrefixMatch?.[1]) {
      return `Kabupaten ${kabPrefixMatch[1].trim()}`;
    }
    const engRegencySuffix = raw.match(/^(.+?)\s+Regency$/i);
    if (engRegencySuffix?.[1]) {
      return `Kabupaten ${engRegencySuffix[1].trim()}`;
    }
    const engRegencyPrefix = raw.match(/^Regency\s+of\s+(.+)$/i);
    if (engRegencyPrefix?.[1]) {
      return `Kabupaten ${engRegencyPrefix[1].trim()}`;
    }
    const engCitySuffix = raw.match(/^(.+?)\s+City$/i);
    if (engCitySuffix?.[1]) {
      return `Kota ${engCitySuffix[1].trim()}`;
    }
    const engCityPrefix = raw.match(/^City\s+of\s+(.+)$/i);
    if (engCityPrefix?.[1]) {
      return `Kota ${engCityPrefix[1].trim()}`;
    }

    if (kind === "regency") {
      return `Kabupaten ${raw}`;
    }
    if (kind === "city") {
      return `Kota ${raw}`;
    }
    return raw;
  }

  return null;
}

export function clampLatitude(lat: number): number {
  return Math.max(-MAX_MERCATOR_LAT, Math.min(MAX_MERCATOR_LAT, lat));
}

export function wrapLongitude(lng: number): number {
  const wrapped = ((((lng + 180) % 360) + 360) % 360) - 180;
  return wrapped === -180 && lng > 0 ? 180 : wrapped;
}

export function roundCoordinate(value: number): number {
  return Number(value.toFixed(7));
}

export function formatCoordinate(value: number, digits = 6): string {
  return value.toFixed(digits);
}

export function coordinatesEqual(
  a: LatLng | null | undefined,
  b: LatLng | null | undefined,
  tolerance = 1e-6,
): boolean {
  if (!a && !b) return true;
  if (!a || !b) return false;
  return Math.abs(a.lat - b.lat) < tolerance && Math.abs(a.lng - b.lng) < tolerance;
}

export function parseCoordinate(
  value: number | string | null | undefined,
  kind: "lat" | "lng",
): number | null {
  if (value === null || value === undefined) return null;
  if (typeof value === "string" && value.trim() === "") return null;
  const numeric = typeof value === "number" ? value : Number(value);
  if (!Number.isFinite(numeric)) return null;
  const limit = kind === "lat" ? 90 : 180;
  if (numeric < -limit || numeric > limit) return null;
  return numeric;
}

export function buildGoogleMapsUrl(lat: number, lng: number): string {
  return `https://www.google.com/maps?q=${lat.toFixed(7)},${lng.toFixed(7)}`;
}

export function latLngToWorld(lat: number, lng: number, zoom: number): WorldPoint {
  const clampedLat = clampLatitude(lat);
  const sinLat = Math.sin((clampedLat * Math.PI) / 180);
  const scale = TILE_SIZE * 2 ** zoom;
  const x = ((wrapLongitude(lng) + 180) / 360) * scale;
  const y = (0.5 - Math.log((1 + sinLat) / (1 - sinLat)) / (4 * Math.PI)) * scale;
  return { x, y };
}

export function worldToLatLng(x: number, y: number, zoom: number): LatLng {
  const scale = TILE_SIZE * 2 ** zoom;
  const lng = wrapLongitude((x / scale) * 360 - 180);
  const n = Math.PI - (2 * Math.PI * y) / scale;
  const lat = clampLatitude((180 / Math.PI) * Math.atan(0.5 * (Math.exp(n) - Math.exp(-n))));
  return { lat, lng };
}

export function osmTileUrl(zoom: number, tileX: number, tileY: number): string | null {
  const count = 2 ** zoom;
  if (tileY < 0 || tileY >= count) return null;
  const wrappedX = ((tileX % count) + count) % count;
  return `https://tile.openstreetmap.org/${zoom}/${wrappedX}/${tileY}.png`;
}

export function geolocationErrorMessage(code?: number | null): string {
  if (code === 1) {
    return "Izin lokasi browser ditolak. Kamu tetap dapat mengklik peta atau menggeser pin secara manual, atau aktifkan izin lokasi lalu coba lagi.";
  }
  if (code === 2) {
    return "Lokasi perangkat tidak tersedia saat ini. Silakan klik langsung pada peta atau cari nama jalan/daerah.";
  }
  if (code === 3) {
    return "Deteksi lokasi melebihi batas waktu. Kamu bisa klik peta atau geser pin secara manual.";
  }
  return "Lokasi otomatis belum berhasil dibaca. Silakan pilih titik langsung di peta atau cari alamat.";
}

export async function searchNominatim(
  query: string,
  signal?: AbortSignal,
): Promise<{ results: NominatimSearchResult[]; error: string | null }> {
  const trimmed = query.trim();
  if (trimmed.length < 3) {
    return { results: [], error: null };
  }

  const params = new URLSearchParams({
    format: "jsonv2",
    addressdetails: "1",
    countrycodes: "id",
    limit: "5",
    "accept-language": "id",
    q: trimmed,
  });

  try {
    const response = await fetch(`https://nominatim.openstreetmap.org/search?${params.toString()}`, {
      method: "GET",
      headers: { Accept: "application/json" },
      signal,
    });

    if (response.status === 429) {
      return {
        results: [],
        error: "Pencarian alamat sedang sibuk. Tunggu sebentar atau klik langsung pada peta.",
      };
    }

    if (!response.ok) {
      return {
        results: [],
        error: "Pencarian alamat sedang tidak tersedia. Kamu tetap bisa mengklik peta secara langsung.",
      };
    }

    const payload = (await response.json()) as unknown;
    if (!Array.isArray(payload)) {
      return { results: [], error: null };
    }

    const results: NominatimSearchResult[] = [];
    for (const entry of payload) {
      if (!entry || typeof entry !== "object") continue;
      const candidate = entry as Record<string, unknown>;
      const lat = parseCoordinate(candidate.lat as string | number | undefined, "lat");
      const lng = parseCoordinate(candidate.lon as string | number | undefined, "lng");
      const displayName = typeof candidate.display_name === "string" ? candidate.display_name.trim() : "";
      if (lat === null || lng === null || !displayName) continue;
      const city = extractIndonesianCityRegency(candidate.address as NominatimAddress | undefined);
      results.push({
        placeId: String(candidate.place_id ?? `${lat},${lng}`),
        displayName,
        lat: roundCoordinate(lat),
        lng: roundCoordinate(lng),
        city,
      });
    }

    return { results, error: null };
  } catch (error) {
    if (error instanceof DOMException && error.name === "AbortError") {
      return { results: [], error: null };
    }
    return {
      results: [],
      error: "Koneksi ke layanan pencarian alamat terganggu. Pilih titik langsung di peta.",
    };
  }
}

export async function reverseGeocodeNominatim(
  lat: number,
  lng: number,
  signal?: AbortSignal,
): Promise<{ displayName: string | null; city: string | null; unavailable: boolean }> {
  const params = new URLSearchParams({
    format: "jsonv2",
    addressdetails: "1",
    lat: lat.toFixed(7),
    lon: lng.toFixed(7),
    zoom: "18",
    "accept-language": "id",
  });

  try {
    const response = await fetch(`https://nominatim.openstreetmap.org/reverse?${params.toString()}`, {
      method: "GET",
      headers: { Accept: "application/json" },
      signal,
    });

    if (!response.ok) {
      return { displayName: null, city: null, unavailable: true };
    }

    const payload = (await response.json()) as {
      display_name?: unknown;
      address?: NominatimAddress;
    };
    const displayName = typeof payload?.display_name === "string" ? payload.display_name.trim() : "";
    const city = extractIndonesianCityRegency(payload?.address);
    return {
      displayName: displayName || null,
      city,
      unavailable: !displayName,
    };
  } catch (error) {
    if (error instanceof DOMException && error.name === "AbortError") {
      return { displayName: null, city: null, unavailable: false };
    }
    return { displayName: null, city: null, unavailable: true };
  }
}
