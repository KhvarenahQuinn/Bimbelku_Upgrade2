import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";
import vm from "node:vm";
import ts from "typescript";

const source = await readFile(new URL("./osmMap.ts", import.meta.url), "utf8");
const { outputText } = ts.transpileModule(source, {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
});

const module = { exports: {} };
vm.runInNewContext(outputText, {
  module,
  exports: module.exports,
  URLSearchParams,
  fetch: globalThis.fetch,
  DOMException: globalThis.DOMException,
}, { filename: "osmMap.ts" });

const {
  buildGoogleMapsUrl,
  coordinatesEqual,
  DEFAULT_MAP_CENTER,
  extractIndonesianCityRegency,
  geolocationErrorMessage,
  latLngToWorld,
  osmTileUrl,
  parseCoordinate,
  worldToLatLng,
} = module.exports;

test("Web Mercator projection round-trips Yogyakarta coordinates accurately across zoom levels", () => {
  for (const zoom of [13, 16, 18]) {
    const world = latLngToWorld(DEFAULT_MAP_CENTER.lat, DEFAULT_MAP_CENTER.lng, zoom);
    const roundTrip = worldToLatLng(world.x, world.y, zoom);
    assert.ok(Math.abs(roundTrip.lat - DEFAULT_MAP_CENTER.lat) < 1e-6);
    assert.ok(Math.abs(roundTrip.lng - DEFAULT_MAP_CENTER.lng) < 1e-6);
  }
});

test("osmTileUrl wraps horizontal tile indices and rejects out-of-range vertical indices", () => {
  assert.equal(osmTileUrl(13, 6606, 4273), "https://tile.openstreetmap.org/13/6606/4273.png");
  assert.equal(osmTileUrl(2, -1, 1), "https://tile.openstreetmap.org/2/3/1.png");
  assert.equal(osmTileUrl(2, 5, 1), "https://tile.openstreetmap.org/2/1/1.png");
  assert.equal(osmTileUrl(2, 0, -1), null);
  assert.equal(osmTileUrl(2, 0, 4), null);
});

test("parseCoordinate validates numeric bounds and rejects empty or invalid input", () => {
  assert.equal(parseCoordinate("-7.79558", "lat"), -7.79558);
  assert.equal(parseCoordinate(110.36949, "lng"), 110.36949);
  assert.equal(parseCoordinate("", "lat"), null);
  assert.equal(parseCoordinate(null, "lat"), null);
  assert.equal(parseCoordinate(Number.NaN, "lng"), null);
  assert.equal(parseCoordinate(95, "lat"), null);
  assert.equal(parseCoordinate(-181, "lng"), null);
});

test("buildGoogleMapsUrl formats 7-decimal coordinates", () => {
  assert.equal(
    buildGoogleMapsUrl(-7.79558, 110.36949),
    "https://www.google.com/maps?q=-7.7955800,110.3694900",
  );
});

test("geolocationErrorMessage returns clear Indonesian guidance for permission, unavailable, and timeout", () => {
  assert.match(geolocationErrorMessage(1), /Izin lokasi browser ditolak/i);
  assert.match(geolocationErrorMessage(2), /tidak tersedia/i);
  assert.match(geolocationErrorMessage(3), /batas waktu/i);
  assert.match(geolocationErrorMessage(undefined), /klik langsung|pilih titik/i);
});

test("coordinatesEqual compares draft and confirmed coordinates within tolerance", () => {
  assert.equal(coordinatesEqual(null, null), true);
  assert.equal(coordinatesEqual({ lat: -7.79558, lng: 110.36949 }, null), false);
  assert.equal(coordinatesEqual(null, { lat: -7.79558, lng: 110.36949 }), false);
  assert.equal(
    coordinatesEqual({ lat: -7.79558, lng: 110.36949 }, { lat: -7.7955804, lng: 110.3694902 }),
    true,
  );
  assert.equal(
    coordinatesEqual({ lat: -7.79558, lng: 110.36949 }, { lat: -7.79658, lng: 110.36949 }),
    false,
  );
});

test("extractIndonesianCityRegency normalizes English Regency/City noise and Indonesian prefixes", () => {
  assert.equal(extractIndonesianCityRegency({ county: "Bantul Regency" }), "Kabupaten Bantul");
  assert.equal(extractIndonesianCityRegency({ county: "Sleman Regency" }), "Kabupaten Sleman");
  assert.equal(extractIndonesianCityRegency({ regency: "Regency of Kulon Progo" }), "Kabupaten Kulon Progo");
  assert.equal(extractIndonesianCityRegency({ county: "Bantul" }), "Kabupaten Bantul");
  assert.equal(extractIndonesianCityRegency({ city: "Yogyakarta City" }), "Kota Yogyakarta");
  assert.equal(extractIndonesianCityRegency({ city: "City of Surabaya" }), "Kota Surabaya");
  assert.equal(extractIndonesianCityRegency({ city: "Kota Administrasi Jakarta Selatan" }), "Kota Jakarta Selatan");
  assert.equal(extractIndonesianCityRegency({ city: "Kota Bandung" }), "Kota Bandung");
  assert.equal(extractIndonesianCityRegency({ county: "Kab. Gunungkidul" }), "Kabupaten Gunungkidul");
  assert.equal(extractIndonesianCityRegency({ city: "Yogyakarta" }), "Kota Yogyakarta");
  assert.equal(extractIndonesianCityRegency({}), null);
  assert.equal(extractIndonesianCityRegency(null), null);
});
