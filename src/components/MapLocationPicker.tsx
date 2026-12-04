import {
  CheckCircle2,
  Crosshair,
  Link2,
  Loader2,
  LocateFixed,
  MapPin,
  Minus,
  Pencil,
  Plus,
  RotateCcw,
  Search,
  X,
} from "lucide-react";
import {
  KeyboardEvent as ReactKeyboardEvent,
  PointerEvent as ReactPointerEvent,
  useCallback,
  useEffect,
  useId,
  useMemo,
  useRef,
  useState,
} from "react";
import http, { getApiError } from "@/lib/http";
import {
  buildGoogleMapsUrl,
  coordinatesEqual,
  DEFAULT_MAP_CENTER,
  DEFAULT_SELECTED_ZOOM,
  DEFAULT_UNSET_ZOOM,
  formatCoordinate,
  geolocationErrorMessage,
  LatLng,
  latLngToWorld,
  MAX_ZOOM,
  MIN_ZOOM,
  NominatimSearchResult,
  osmTileUrl,
  parseCoordinate,
  reverseGeocodeNominatim,
  roundCoordinate,
  searchNominatim,
  TILE_SIZE,
  worldToLatLng,
} from "@/lib/osmMap";

export type MapCoordinates = {
  latitude: number;
  longitude: number;
  mapsLink: string;
  suggestedAddress?: string;
  suggestedCity?: string | null;
};

export interface MapLocationPickerProps {
  latitude: number | string | null | undefined;
  longitude: number | string | null | undefined;
  onChange: (coords: MapCoordinates) => void;
  onConfirm?: (coords: { latitude: number; longitude: number; suggestedCity?: string | null }) => void | Promise<void>;
  onApplySuggestedAddress?: (address: string) => void;
  onCityDetected?: (city: string | null) => void;
  accent?: "emerald" | "indigo" | "amber";
  helperText?: string;
  testIdPrefix?: string;
  confirmedAt?: string | number | null;
}

const ACCENT_CLASSES = {
  emerald: {
    button: "bg-emerald-600 text-white hover:bg-emerald-700 focus-visible:ring-emerald-300",
    ring: "focus:border-emerald-300 focus:ring-emerald-100",
    badge: "border-emerald-200 bg-emerald-50 text-emerald-800",
    pin: "text-emerald-600",
    halo: "bg-emerald-500/20",
    applyBtn: "border-emerald-200 bg-white text-emerald-700 hover:bg-emerald-50",
  },
  indigo: {
    button: "bg-indigo-600 text-white hover:bg-indigo-700 focus-visible:ring-indigo-300",
    ring: "focus:border-indigo-300 focus:ring-indigo-100",
    badge: "border-indigo-200 bg-indigo-50 text-indigo-800",
    pin: "text-indigo-600",
    halo: "bg-indigo-500/20",
    applyBtn: "border-indigo-200 bg-white text-indigo-700 hover:bg-indigo-50",
  },
  amber: {
    button: "bg-amber-800 text-white hover:bg-amber-900 focus-visible:ring-amber-300",
    ring: "focus:border-amber-300 focus:ring-amber-100",
    badge: "border-amber-200 bg-amber-50 text-amber-900",
    pin: "text-amber-700",
    halo: "bg-amber-500/20",
    applyBtn: "border-amber-200 bg-white text-amber-800 hover:bg-amber-50",
  },
} as const;

export default function MapLocationPicker({
  latitude,
  longitude,
  onChange,
  onConfirm,
  onApplySuggestedAddress,
  onCityDetected,
  accent = "emerald",
  helperText = "Klik pada peta, cari nama lokasi, atau geser pin merah/warna untuk menentukan titik lokasi secara akurat.",
  testIdPrefix = "osm-map",
  confirmedAt,
}: MapLocationPickerProps) {
  const palette = ACCENT_CLASSES[accent];
  const listboxId = useId();
  const parsedLat = parseCoordinate(latitude, "lat");
  const parsedLng = parseCoordinate(longitude, "lng");
  const hasSelectedCoords = parsedLat !== null && parsedLng !== null;

  const [zoom, setZoom] = useState<number>(() =>
    hasSelectedCoords ? DEFAULT_SELECTED_ZOOM : DEFAULT_UNSET_ZOOM,
  );
  const [viewportCenter, setViewportCenter] = useState<LatLng>(() =>
    hasSelectedCoords ? { lat: parsedLat, lng: parsedLng } : DEFAULT_MAP_CENTER,
  );
  const [canvasSize, setCanvasSize] = useState({ width: 600, height: 288 });
  const [dragPreview, setDragPreview] = useState<LatLng | null>(null);
  const [failedTiles, setFailedTiles] = useState<Record<string, true>>({});

  const [locating, setLocating] = useState(false);
  const [geoFeedback, setGeoFeedback] = useState<{ kind: "error" | "status"; message: string } | null>(null);
  const [mapsLinkInput, setMapsLinkInput] = useState("");
  const [resolvingMapsLink, setResolvingMapsLink] = useState(false);
  const [mapsLinkFeedback, setMapsLinkFeedback] = useState<{ kind: "error" | "status"; message: string } | null>(null);

  const [searchQuery, setSearchQuery] = useState("");
  const [searching, setSearching] = useState(false);
  const [searchResults, setSearchResults] = useState<NominatimSearchResult[]>([]);
  const [searchError, setSearchError] = useState<string | null>(null);
  const [dropdownOpen, setDropdownOpen] = useState(false);
  const [activeResultIndex, setActiveResultIndex] = useState(-1);

  const [draftCoords, setDraftCoords] = useState<LatLng | null>(() =>
    hasSelectedCoords ? { lat: parsedLat, lng: parsedLng } : null,
  );
  const [confirmedCoords, setConfirmedCoords] = useState<LatLng | null>(() =>
    hasSelectedCoords ? { lat: parsedLat, lng: parsedLng } : null,
  );
  const [isConfirming, setIsConfirming] = useState(false);

  const [reverseAddress, setReverseAddress] = useState<string | null>(null);
  const [reverseCity, setReverseCity] = useState<string | null>(null);
  const [reverseLoading, setReverseLoading] = useState(false);
  const [reverseUnavailable, setReverseUnavailable] = useState(false);

  const canvasRef = useRef<HTMLDivElement>(null);
  const searchBoxRef = useRef<HTMLDivElement>(null);
  const searchInputRef = useRef<HTMLInputElement>(null);
  const lastCommittedKeyRef = useRef<string | null>(
    hasSelectedCoords ? `${parsedLat.toFixed(7)},${parsedLng.toFixed(7)}` : null,
  );
  const skipReverseKeyRef = useRef<string | null>(null);
  const reverseAbortRef = useRef<AbortController | null>(null);
  const reverseTimerRef = useRef<number | null>(null);

  const panStateRef = useRef<{
    pointerId: number;
    startClientX: number;
    startClientY: number;
    startCenterWorldX: number;
    startCenterWorldY: number;
    moved: boolean;
  } | null>(null);

  const pinDragStateRef = useRef<{
    pointerId: number;
    startClientX: number;
    startClientY: number;
    startPinWorldX: number;
    startPinWorldY: number;
  } | null>(null);

  // Sinkronkan viewport jika koordinat awal dimuat secara asinkron dari API profil.
  useEffect(() => {
    if (parsedLat === null || parsedLng === null) return;
    const incomingKey = `${parsedLat.toFixed(7)},${parsedLng.toFixed(7)}`;
    if (lastCommittedKeyRef.current === incomingKey) return;
    lastCommittedKeyRef.current = incomingKey;
    const nextCoords = { lat: parsedLat, lng: parsedLng };
    setViewportCenter(nextCoords);
    setZoom((current) => (current < DEFAULT_SELECTED_ZOOM ? DEFAULT_SELECTED_ZOOM : current));
    setDraftCoords(nextCoords);
    setConfirmedCoords(nextCoords);
  }, [parsedLat, parsedLng]);

  // Sinkronkan status konfirmasi saat formulir induk disimpan manual.
  useEffect(() => {
    if (!confirmedAt) return;
    setDraftCoords((currentDraft) => {
      if (currentDraft) {
        setConfirmedCoords(currentDraft);
      }
      return currentDraft;
    });
  }, [confirmedAt]);

  // Pantau ukuran kontainer peta agar ubin OpenStreetMap tetap presisi di HP maupun desktop.
  useEffect(() => {
    const element = canvasRef.current;
    if (!element) return;

    const updateSize = () => {
      const rect = element.getBoundingClientRect();
      if (rect.width > 0 && rect.height > 0) {
        setCanvasSize({ width: rect.width, height: rect.height });
      }
    };

    updateSize();
    if (typeof ResizeObserver === "undefined") return;
    const observer = new ResizeObserver(updateSize);
    observer.observe(element);
    return () => observer.disconnect();
  }, []);

  // Tutup daftar saran pencarian saat klik di luar area pencarian.
  useEffect(() => {
    const handleOutsideClick = (event: MouseEvent) => {
      if (searchBoxRef.current && !searchBoxRef.current.contains(event.target as Node)) {
        setDropdownOpen(false);
      }
    };
    document.addEventListener("mousedown", handleOutsideClick);
    return () => document.removeEventListener("mousedown", handleOutsideClick);
  }, []);

  // Pencarian alamat Nominatim dengan debounce 450ms + pembatalan request lama.
  useEffect(() => {
    const trimmed = searchQuery.trim();
    if (trimmed.length < 3) {
      setSearching(false);
      setSearchResults([]);
      setSearchError(null);
      setDropdownOpen(false);
      setActiveResultIndex(-1);
      return;
    }

    const controller = new AbortController();
    setSearching(true);
    setSearchError(null);

    const timer = window.setTimeout(async () => {
      const { results, error } = await searchNominatim(trimmed, controller.signal);
      if (controller.signal.aborted) return;
      setSearching(false);
      setSearchResults(results);
      setSearchError(error);
      setDropdownOpen(true);
      setActiveResultIndex(results.length > 0 ? 0 : -1);
    }, 450);

    return () => {
      controller.abort();
      window.clearTimeout(timer);
    };
  }, [searchQuery]);

  useEffect(() => {
    return () => {
      if (reverseTimerRef.current !== null) window.clearTimeout(reverseTimerRef.current);
      reverseAbortRef.current?.abort();
    };
  }, []);

  const scheduleReverseGeocode = useCallback((lat: number, lng: number) => {
    const key = `${lat.toFixed(7)},${lng.toFixed(7)}`;
    if (skipReverseKeyRef.current === key) {
      skipReverseKeyRef.current = null;
      return;
    }

    if (reverseTimerRef.current !== null) window.clearTimeout(reverseTimerRef.current);
    reverseAbortRef.current?.abort();

    setReverseLoading(true);
    setReverseUnavailable(false);

    reverseTimerRef.current = window.setTimeout(async () => {
      const controller = new AbortController();
      reverseAbortRef.current = controller;
      const result = await reverseGeocodeNominatim(lat, lng, controller.signal);
      if (controller.signal.aborted) return;
      setReverseLoading(false);
      if (result.displayName) {
        setReverseAddress(result.displayName);
        setReverseCity(result.city);
        onCityDetected?.(result.city);
        setReverseUnavailable(false);
      } else if (result.unavailable) {
        setReverseAddress(null);
        setReverseCity(null);
        setReverseUnavailable(true);
      }
    }, 400);
  }, [onCityDetected]);

  const commitCoordinates = useCallback(
    (
      rawLat: number,
      rawLng: number,
      options?: {
        centerMap?: boolean;
        zoomTo?: number;
        suggestedAddress?: string;
        suggestedCity?: string | null;
        skipReverse?: boolean;
      },
    ) => {
      const lat = roundCoordinate(rawLat);
      const lng = roundCoordinate(rawLng);
      const key = `${lat.toFixed(7)},${lng.toFixed(7)}`;
      lastCommittedKeyRef.current = key;

      if (options?.suggestedAddress) {
        skipReverseKeyRef.current = key;
        setReverseAddress(options.suggestedAddress);
        setReverseCity(options.suggestedCity ?? null);
        if (options.suggestedCity !== undefined) {
          onCityDetected?.(options.suggestedCity ?? null);
        }
        setReverseUnavailable(false);
        setReverseLoading(false);
      } else if (options?.skipReverse) {
        skipReverseKeyRef.current = key;
      } else {
        scheduleReverseGeocode(lat, lng);
      }

      if (options?.centerMap) {
        setViewportCenter({ lat, lng });
      }
      if (typeof options?.zoomTo === "number") {
        setZoom(Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, options.zoomTo)));
      }

      setDraftCoords({ lat, lng });

      onChange({
        latitude: lat,
        longitude: lng,
        mapsLink: buildGoogleMapsUrl(lat, lng),
        suggestedAddress: options?.suggestedAddress,
        suggestedCity: options?.suggestedCity,
      });
    },
    [onChange, onCityDetected, scheduleReverseGeocode],
  );

  const hasDraft = draftCoords !== null;
  const isUnconfirmed = hasDraft && !coordinatesEqual(draftCoords, confirmedCoords);
  const isConfirmed = hasDraft && !isUnconfirmed;

  const handleResolveMapsLink = async () => {
    const trimmed = mapsLinkInput.trim();
    if (!trimmed || resolvingMapsLink) return;
    setResolvingMapsLink(true);
    setMapsLinkFeedback(null);
    setGeoFeedback(null);

    try {
      const { data } = await http.post<{
        latitude: number | null;
        longitude: number | null;
        resolved_url: string;
        place_query: string | null;
      }>("/public/resolve-maps-link", { url: trimmed });

      const lat = parseCoordinate(data.latitude, "lat");
      const lng = parseCoordinate(data.longitude, "lng");

      if (lat !== null && lng !== null) {
        commitCoordinates(lat, lng, {
          centerMap: true,
          zoomTo: Math.max(zoom, DEFAULT_SELECTED_ZOOM),
        });
        setMapsLinkFeedback({
          kind: "status",
          message: "Titik lokasi berhasil diambil dari tautan Google Maps. Periksa posisi pin lalu klik Konfirmasi Titik Lokasi.",
        });
        return;
      }

      if (data.place_query) {
        setSearchQuery(data.place_query);
        const { results } = await searchNominatim(data.place_query);
        if (results.length > 0) {
          const top = results[0];
          commitCoordinates(top.lat, top.lng, {
            centerMap: true,
            zoomTo: Math.max(zoom, DEFAULT_SELECTED_ZOOM),
            suggestedAddress: top.displayName,
            suggestedCity: top.city,
          });
          setDropdownOpen(false);
          setMapsLinkFeedback({
            kind: "status",
            message: `Koordinat ditemukan dari nama tempat "${data.place_query}". Periksa pin lalu klik Konfirmasi Titik Lokasi.`,
          });
        } else {
          setMapsLinkFeedback({
            kind: "error",
            message: `Nama tempat "${data.place_query}" tidak ditemukan di peta. Coba cari alamat manual atau klik langsung di peta.`,
          });
        }
        return;
      }

      setMapsLinkFeedback({
        kind: "error",
        message: "Koordinat tidak ditemukan dari tautan Google Maps tersebut.",
      });
    } catch (requestError) {
      setMapsLinkFeedback({
        kind: "error",
        message: getApiError(requestError, "Tautan Google Maps tidak dapat diproses."),
      });
    } finally {
      setResolvingMapsLink(false);
    }
  };

  const handleConfirmLocation = async () => {
    if (!draftCoords || isConfirming) return;
    setIsConfirming(true);
    try {
      await onConfirm?.({
        latitude: draftCoords.lat,
        longitude: draftCoords.lng,
        suggestedCity: reverseCity,
      });
      setConfirmedCoords(draftCoords);
      setGeoFeedback(null);
    } catch {
      // Caller menampilkan notifikasi error; biarkan titik tetap belum terkonfirmasi agar dapat dicoba ulang.
    } finally {
      setIsConfirming(false);
    }
  };

  const handleResetToConfirmed = () => {
    if (!confirmedCoords || isConfirming) return;
    const key = `${confirmedCoords.lat.toFixed(7)},${confirmedCoords.lng.toFixed(7)}`;
    lastCommittedKeyRef.current = key;
    setDraftCoords(confirmedCoords);
    setViewportCenter(confirmedCoords);
    setGeoFeedback(null);
    onChange({
      latitude: confirmedCoords.lat,
      longitude: confirmedCoords.lng,
      mapsLink: buildGoogleMapsUrl(confirmedCoords.lat, confirmedCoords.lng),
    });
  };

  const handleEditConfirmed = () => {
    setGeoFeedback({
      kind: "status",
      message: "Klik peta, cari alamat, atau geser pin untuk memilih titik lokasi baru.",
    });
    searchInputRef.current?.focus();
  };

  const displayedPin: LatLng | null = useMemo(
    () => dragPreview ?? draftCoords ?? (hasSelectedCoords ? { lat: parsedLat, lng: parsedLng } : null),
    [dragPreview, draftCoords, hasSelectedCoords, parsedLat, parsedLng],
  );

  const centerWorld = useMemo(
    () => latLngToWorld(viewportCenter.lat, viewportCenter.lng, zoom),
    [viewportCenter.lat, viewportCenter.lng, zoom],
  );

  const tiles = useMemo(() => {
    const topLeftX = centerWorld.x - canvasSize.width / 2;
    const topLeftY = centerWorld.y - canvasSize.height / 2;
    const minTileX = Math.floor(topLeftX / TILE_SIZE);
    const maxTileX = Math.floor((topLeftX + canvasSize.width) / TILE_SIZE);
    const minTileY = Math.floor(topLeftY / TILE_SIZE);
    const maxTileY = Math.floor((topLeftY + canvasSize.height) / TILE_SIZE);

    const items: Array<{ key: string; url: string; left: number; top: number }> = [];
    for (let tx = minTileX; tx <= maxTileX; tx += 1) {
      for (let ty = minTileY; ty <= maxTileY; ty += 1) {
        const url = osmTileUrl(zoom, tx, ty);
        if (!url) continue;
        items.push({
          key: `${zoom}/${tx}/${ty}`,
          url,
          left: Math.round(tx * TILE_SIZE - topLeftX),
          top: Math.round(ty * TILE_SIZE - topLeftY),
        });
      }
    }
    return items;
  }, [canvasSize.height, canvasSize.width, centerWorld.x, centerWorld.y, zoom]);

  const pinScreenPos = useMemo(() => {
    if (!displayedPin) return null;
    const pinWorld = latLngToWorld(displayedPin.lat, displayedPin.lng, zoom);
    return {
      left: canvasSize.width / 2 + (pinWorld.x - centerWorld.x),
      top: canvasSize.height / 2 + (pinWorld.y - centerWorld.y),
    };
  }, [canvasSize.height, canvasSize.width, centerWorld.x, centerWorld.y, displayedPin, zoom]);

  const failedTileCount = useMemo(
    () => tiles.filter((tile) => failedTiles[tile.key]).length,
    [failedTiles, tiles],
  );

  const handleUseCurrentLocation = () => {
    if (typeof navigator === "undefined" || !navigator.geolocation) {
      setGeoFeedback({
        kind: "error",
        message: "Browser atau perangkat ini tidak mendukung deteksi lokasi. Klik langsung pada peta untuk memasang pin.",
      });
      return;
    }

    setLocating(true);
    setGeoFeedback(null);

    navigator.geolocation.getCurrentPosition(
      ({ coords }) => {
        setLocating(false);
        commitCoordinates(coords.latitude, coords.longitude, {
          centerMap: true,
          zoomTo: Math.max(zoom, DEFAULT_SELECTED_ZOOM),
        });
        setGeoFeedback({
          kind: "status",
          message: "Lokasi browser terdeteksi. Geser pin atau klik peta jika titik belum pas.",
        });
      },
      (error) => {
        setLocating(false);
        setGeoFeedback({
          kind: "error",
          message: geolocationErrorMessage(error?.code),
        });
      },
      { enableHighAccuracy: true, timeout: 15_000, maximumAge: 60_000 },
    );
  };

  const handleSelectSearchResult = (item: NominatimSearchResult) => {
    setSearchQuery(item.displayName);
    setDropdownOpen(false);
    setActiveResultIndex(-1);
    setGeoFeedback(null);
    commitCoordinates(item.lat, item.lng, {
      centerMap: true,
      zoomTo: Math.max(zoom, DEFAULT_SELECTED_ZOOM),
      suggestedAddress: item.displayName,
      suggestedCity: item.city ?? null,
    });
  };

  const handleSearchKeyDown = (event: ReactKeyboardEvent<HTMLInputElement>) => {
    if (!dropdownOpen || searchResults.length === 0) {
      if (event.key === "Escape") setDropdownOpen(false);
      return;
    }

    if (event.key === "ArrowDown") {
      event.preventDefault();
      setActiveResultIndex((prev) => (prev + 1) % searchResults.length);
    } else if (event.key === "ArrowUp") {
      event.preventDefault();
      setActiveResultIndex((prev) => (prev <= 0 ? searchResults.length - 1 : prev - 1));
    } else if (event.key === "Enter" && activeResultIndex >= 0 && searchResults[activeResultIndex]) {
      event.preventDefault();
      handleSelectSearchResult(searchResults[activeResultIndex]);
    } else if (event.key === "Escape") {
      event.preventDefault();
      setDropdownOpen(false);
    }
  };

  const handleCanvasPointerDown = (event: ReactPointerEvent<HTMLDivElement>) => {
    if (event.button !== 0 && event.pointerType === "mouse") return;
    if ((event.target as HTMLElement).closest("[data-map-control='true']")) return;

    try {
      event.currentTarget.setPointerCapture(event.pointerId);
    } catch {
      // Abaikan jika browser tidak mengizinkan pointer capture pada elemen ini.
    }

    panStateRef.current = {
      pointerId: event.pointerId,
      startClientX: event.clientX,
      startClientY: event.clientY,
      startCenterWorldX: centerWorld.x,
      startCenterWorldY: centerWorld.y,
      moved: false,
    };
  };

  const handleCanvasPointerMove = (event: ReactPointerEvent<HTMLDivElement>) => {
    const pan = panStateRef.current;
    if (!pan || pan.pointerId !== event.pointerId) return;

    const dx = event.clientX - pan.startClientX;
    const dy = event.clientY - pan.startClientY;
    if (!pan.moved && Math.hypot(dx, dy) > 5) {
      pan.moved = true;
    }
    if (!pan.moved) return;

    setViewportCenter(worldToLatLng(pan.startCenterWorldX - dx, pan.startCenterWorldY - dy, zoom));
  };

  const handleCanvasPointerUp = (event: ReactPointerEvent<HTMLDivElement>) => {
    const pan = panStateRef.current;
    if (!pan || pan.pointerId !== event.pointerId) return;
    panStateRef.current = null;

    if (!pan.moved && canvasRef.current) {
      const rect = canvasRef.current.getBoundingClientRect();
      const offsetX = event.clientX - rect.left - rect.width / 2;
      const offsetY = event.clientY - rect.top - rect.height / 2;
      const clicked = worldToLatLng(centerWorld.x + offsetX, centerWorld.y + offsetY, zoom);
      setGeoFeedback(null);
      commitCoordinates(clicked.lat, clicked.lng);
    }
  };

  const handleCanvasPointerCancel = (event: ReactPointerEvent<HTMLDivElement>) => {
    if (panStateRef.current?.pointerId === event.pointerId) {
      panStateRef.current = null;
    }
  };

  const handlePinPointerDown = (event: ReactPointerEvent<HTMLButtonElement>) => {
    event.stopPropagation();
    if (!displayedPin) return;

    try {
      event.currentTarget.setPointerCapture(event.pointerId);
    } catch {
      // Abaikan jika pointer capture tidak tersedia.
    }

    const pinWorld = latLngToWorld(displayedPin.lat, displayedPin.lng, zoom);
    pinDragStateRef.current = {
      pointerId: event.pointerId,
      startClientX: event.clientX,
      startClientY: event.clientY,
      startPinWorldX: pinWorld.x,
      startPinWorldY: pinWorld.y,
    };
  };

  const handlePinPointerMove = (event: ReactPointerEvent<HTMLButtonElement>) => {
    const drag = pinDragStateRef.current;
    if (!drag || drag.pointerId !== event.pointerId) return;
    event.stopPropagation();

    const dx = event.clientX - drag.startClientX;
    const dy = event.clientY - drag.startClientY;
    setDragPreview(worldToLatLng(drag.startPinWorldX + dx, drag.startPinWorldY + dy, zoom));
  };

  const handlePinPointerUp = (event: ReactPointerEvent<HTMLButtonElement>) => {
    const drag = pinDragStateRef.current;
    if (!drag || drag.pointerId !== event.pointerId) return;
    event.stopPropagation();
    pinDragStateRef.current = null;

    const dx = event.clientX - drag.startClientX;
    const dy = event.clientY - drag.startClientY;
    const finalCoords = worldToLatLng(drag.startPinWorldX + dx, drag.startPinWorldY + dy, zoom);
    setDragPreview(null);

    if (Math.hypot(dx, dy) >= 1) {
      setGeoFeedback(null);
      commitCoordinates(finalCoords.lat, finalCoords.lng);
    }
  };

  const handlePinPointerCancel = (event: ReactPointerEvent<HTMLButtonElement>) => {
    if (pinDragStateRef.current?.pointerId === event.pointerId) {
      pinDragStateRef.current = null;
      setDragPreview(null);
    }
  };

  const handlePinKeyDown = (event: ReactKeyboardEvent<HTMLButtonElement>) => {
    if (!displayedPin) return;
    const step = event.shiftKey ? 0.001 : 0.0002;
    let nextLat = displayedPin.lat;
    let nextLng = displayedPin.lng;

    if (event.key === "ArrowUp") nextLat += step;
    else if (event.key === "ArrowDown") nextLat -= step;
    else if (event.key === "ArrowRight") nextLng += step;
    else if (event.key === "ArrowLeft") nextLng -= step;
    else return;

    event.preventDefault();
    setGeoFeedback(null);
    commitCoordinates(nextLat, nextLng, { centerMap: true });
  };

  const adjustZoom = (delta: number) => {
    setZoom((current) => Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, current + delta)));
  };

  return (
    <div className="space-y-3 rounded-2xl border border-slate-200 bg-white p-3.5 shadow-sm sm:p-4">
      <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
        <div ref={searchBoxRef} className="relative min-w-0 flex-1">
          <Search
            size={16}
            aria-hidden="true"
            className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400"
          />
          <input
            ref={searchInputRef}
            type="search"
            value={searchQuery}
            onChange={(event) => setSearchQuery(event.target.value)}
            onFocus={() => {
              if (searchResults.length > 0 || searchError) setDropdownOpen(true);
            }}
            onKeyDown={handleSearchKeyDown}
            placeholder="Cari jalan, kelurahan, atau patokan terdekat…"
            aria-label="Cari alamat di peta"
            aria-autocomplete="list"
            aria-expanded={dropdownOpen}
            aria-controls={dropdownOpen ? listboxId : undefined}
            data-testid={`${testIdPrefix}-search-input`}
            className={`h-11 w-full rounded-xl border border-slate-200 bg-slate-50 pl-10 pr-10 text-sm font-medium text-slate-800 outline-none transition focus:bg-white focus:ring-4 ${palette.ring}`}
          />
          {searching ? (
            <Loader2
              size={16}
              aria-hidden="true"
              className="absolute right-3.5 top-1/2 -translate-y-1/2 animate-spin text-slate-400"
            />
          ) : searchQuery ? (
            <button
              type="button"
              onClick={() => {
                setSearchQuery("");
                setSearchResults([]);
                setSearchError(null);
                setDropdownOpen(false);
              }}
              aria-label="Hapus pencarian alamat"
              className="absolute right-2 top-1/2 grid h-7 w-7 -translate-y-1/2 place-items-center rounded-lg text-slate-400 hover:bg-slate-200/70 hover:text-slate-700"
            >
              <X size={14} />
            </button>
          ) : null}

          {dropdownOpen && (
            <div
              id={listboxId}
              role="listbox"
              aria-label="Saran lokasi OpenStreetMap"
              data-testid={`${testIdPrefix}-search-results`}
              className="absolute left-0 right-0 top-[calc(100%+0.35rem)] z-20 max-h-56 overflow-y-auto rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl"
            >
              {searchError ? (
                <p className="px-3 py-2.5 text-xs font-medium text-amber-800">{searchError}</p>
              ) : searchResults.length === 0 ? (
                <p className="px-3 py-2.5 text-xs font-medium text-slate-500">
                  Lokasi tidak ditemukan. Coba kata kunci lain atau klik langsung di peta.
                </p>
              ) : (
                searchResults.map((item, index) => {
                  const active = index === activeResultIndex;
                  return (
                    <button
                      key={item.placeId}
                      type="button"
                      role="option"
                      aria-selected={active}
                      onClick={() => handleSelectSearchResult(item)}
                      className={`flex w-full items-start gap-2.5 rounded-lg px-3 py-2 text-left text-xs leading-5 transition ${
                        active ? "bg-slate-100 text-slate-950" : "text-slate-700 hover:bg-slate-50"
                      }`}
                    >
                      <MapPin size={14} className={`mt-0.5 shrink-0 ${palette.pin}`} />
                      <span className="min-w-0 flex-1 break-words font-medium">{item.displayName}</span>
                    </button>
                  );
                })
              )}
            </div>
          )}
        </div>

        <button
          type="button"
          onClick={handleUseCurrentLocation}
          disabled={locating}
          data-testid={`${testIdPrefix}-locate-btn`}
          className={`inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-xl px-4 text-xs font-black shadow-sm transition focus-visible:outline-none focus-visible:ring-4 disabled:cursor-not-allowed disabled:opacity-60 sm:text-sm ${palette.button}`}
        >
          {locating ? <Loader2 size={16} className="animate-spin" /> : <LocateFixed size={16} />}
          <span>{locating ? "Mendeteksi…" : "Gunakan lokasi saat ini"}</span>
        </button>
      </div>

      <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
        <div className="relative min-w-0 flex-1">
          <Link2
            size={15}
            aria-hidden="true"
            className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400"
          />
          <input
            type="url"
            value={mapsLinkInput}
            onChange={(event) => {
              setMapsLinkInput(event.target.value);
              if (mapsLinkFeedback) setMapsLinkFeedback(null);
            }}
            onKeyDown={(event) => {
              if (event.key === "Enter") {
                event.preventDefault();
                void handleResolveMapsLink();
              }
            }}
            placeholder="Tempel link Google Maps (opsional), mis. https://maps.app.goo.gl/…"
            aria-label="Tempel link Google Maps (opsional)"
            data-testid={`${testIdPrefix}-maps-link-input`}
            className={`h-11 w-full rounded-xl border border-slate-200 bg-slate-50 pl-10 pr-3 text-xs font-medium text-slate-800 outline-none transition focus:bg-white focus:ring-4 sm:text-sm ${palette.ring}`}
          />
        </div>
        <button
          type="button"
          onClick={() => void handleResolveMapsLink()}
          disabled={resolvingMapsLink || !mapsLinkInput.trim()}
          data-testid={`${testIdPrefix}-maps-link-btn`}
          className={`inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-xl border px-4 text-xs font-black transition focus-visible:outline-none focus-visible:ring-4 disabled:cursor-not-allowed disabled:opacity-50 sm:text-sm ${palette.applyBtn}`}
        >
          {resolvingMapsLink ? <Loader2 size={15} className="animate-spin" /> : <MapPin size={15} />}
          <span>{resolvingMapsLink ? "Mengambil…" : "Ambil Titik"}</span>
        </button>
      </div>

      {mapsLinkFeedback && (
        <p
          role={mapsLinkFeedback.kind === "error" ? "alert" : "status"}
          data-testid={mapsLinkFeedback.kind === "error" ? `${testIdPrefix}-maps-link-error` : `${testIdPrefix}-maps-link-status`}
          className={`rounded-xl border px-3 py-2 text-xs font-semibold leading-5 ${
            mapsLinkFeedback.kind === "error"
              ? "border-rose-200 bg-rose-50 text-rose-800"
              : "border-emerald-200 bg-emerald-50 text-emerald-800"
          }`}
        >
          {mapsLinkFeedback.message}
        </p>
      )}

      {geoFeedback && (
        <p
          role={geoFeedback.kind === "error" ? "alert" : "status"}
          data-testid={geoFeedback.kind === "error" ? `${testIdPrefix}-geo-error` : `${testIdPrefix}-geo-status`}
          className={`rounded-xl border px-3 py-2 text-xs font-semibold leading-5 ${
            geoFeedback.kind === "error"
              ? "border-rose-200 bg-rose-50 text-rose-800"
              : "border-emerald-200 bg-emerald-50 text-emerald-800"
          }`}
        >
          {geoFeedback.message}
        </p>
      )}

      <div
        ref={canvasRef}
        role="region"
        aria-label="Peta interaktif pemilihan titik lokasi OpenStreetMap"
        data-testid={`${testIdPrefix}-canvas`}
        onPointerDown={handleCanvasPointerDown}
        onPointerMove={handleCanvasPointerMove}
        onPointerUp={handleCanvasPointerUp}
        onPointerCancel={handleCanvasPointerCancel}
        onDoubleClick={(event) => {
          if ((event.target as HTMLElement).closest("[data-map-control='true']")) return;
          if (!canvasRef.current) return;
          const rect = canvasRef.current.getBoundingClientRect();
          const nextZoom = Math.min(MAX_ZOOM, zoom + 1);
          if (nextZoom === zoom) return;
          const offsetX = event.clientX - rect.left - rect.width / 2;
          const offsetY = event.clientY - rect.top - rect.height / 2;
          const targetCoords = worldToLatLng(centerWorld.x + offsetX, centerWorld.y + offsetY, zoom);
          setViewportCenter(targetCoords);
          setZoom(nextZoom);
        }}
        style={{
          backgroundImage:
            "linear-gradient(to right, rgba(148,163,184,0.16) 1px, transparent 1px), linear-gradient(to bottom, rgba(148,163,184,0.16) 1px, transparent 1px)",
          backgroundSize: "32px 32px",
        }}
        className="relative isolate z-0 h-64 w-full cursor-crosshair touch-none select-none overflow-hidden rounded-xl border border-slate-200 bg-slate-100 sm:h-72"
      >
        {/* Ubin peta OpenStreetMap */}
        <div className="pointer-events-none absolute inset-0" aria-hidden="true">
          {tiles.map((tile) => {
            if (failedTiles[tile.key]) return null;
            return (
              <img
                key={tile.key}
                src={tile.url}
                alt=""
                width={TILE_SIZE}
                height={TILE_SIZE}
                draggable={false}
                decoding="async"
                onError={() => setFailedTiles((current) => ({ ...current, [tile.key]: true }))}
                style={{
                  position: "absolute",
                  left: `${tile.left}px`,
                  top: `${tile.top}px`,
                  width: `${TILE_SIZE}px`,
                  height: `${TILE_SIZE}px`,
                  maxWidth: "none",
                }}
              />
            );
          })}
        </div>

        {/* Penanda pin yang dapat digeser */}
        {pinScreenPos && (
          <button
            type="button"
            data-testid={`${testIdPrefix}-pin`}
            data-map-control="true"
            onPointerDown={handlePinPointerDown}
            onPointerMove={handlePinPointerMove}
            onPointerUp={handlePinPointerUp}
            onPointerCancel={handlePinPointerCancel}
            onKeyDown={handlePinKeyDown}
            aria-label="Pin lokasi terpilih. Geser pin atau gunakan tombol panah keyboard untuk menyesuaikan titik."
            style={{
              left: `${pinScreenPos.left}px`,
              top: `${pinScreenPos.top}px`,
            }}
            className="group absolute z-20 -translate-x-1/2 -translate-y-full cursor-grab p-1 focus-visible:outline-none active:cursor-grabbing"
          >
            <span
              className={`pointer-events-none absolute bottom-0 left-1/2 h-4 w-4 -translate-x-1/2 translate-y-1/2 rounded-full ${palette.halo} ring-2 ring-white`}
            />
            <svg
              width="34"
              height="42"
              viewBox="0 0 34 42"
              fill="none"
              xmlns="http://www.w3.org/2000/svg"
              aria-hidden="true"
              className="drop-shadow-[0_4px_8px_rgba(15,23,42,0.38)] transition-transform group-hover:scale-105 group-focus-visible:scale-110"
            >
              <path
                d="M17 1C8.716 1 2 7.716 2 16C2 26.8 17 40.5 17 40.5C17 40.5 32 26.8 32 16C32 7.716 25.284 1 17 1Z"
                fill="#E11D48"
                stroke="#FFFFFF"
                strokeWidth="2.5"
              />
              <circle cx="17" cy="16" r="5.5" fill="#FFFFFF" />
            </svg>
          </button>
        )}

        {/* Kontrol zoom & pemusatan */}
        <div
          data-map-control="true"
          className="absolute right-2.5 top-2.5 z-20 flex flex-col gap-1.5"
          onPointerDown={(event) => event.stopPropagation()}
        >
          <button
            type="button"
            onClick={(event) => {
              event.stopPropagation();
              adjustZoom(1);
            }}
            disabled={zoom >= MAX_ZOOM}
            aria-label="Perbesar peta"
            className="grid h-9 w-9 place-items-center rounded-lg border border-slate-200 bg-white/95 text-slate-700 shadow-sm backdrop-blur transition hover:bg-slate-50 disabled:opacity-45"
          >
            <Plus size={16} />
          </button>
          <button
            type="button"
            onClick={(event) => {
              event.stopPropagation();
              adjustZoom(-1);
            }}
            disabled={zoom <= MIN_ZOOM}
            aria-label="Perkecil peta"
            className="grid h-9 w-9 place-items-center rounded-lg border border-slate-200 bg-white/95 text-slate-700 shadow-sm backdrop-blur transition hover:bg-slate-50 disabled:opacity-45"
          >
            <Minus size={16} />
          </button>
          {displayedPin && (
            <button
              type="button"
              onClick={(event) => {
                event.stopPropagation();
                setViewportCenter(displayedPin);
              }}
              aria-label="Pusatkan peta ke pin"
              className="grid h-9 w-9 place-items-center rounded-lg border border-slate-200 bg-white/95 text-slate-700 shadow-sm backdrop-blur transition hover:bg-slate-50"
            >
              <Crosshair size={16} />
            </button>
          )}
        </div>

        {/* Catatan saat ubin peta gagal dimuat (mis. offline) */}
        {failedTileCount > 0 && failedTileCount === tiles.length && (
          <div className="pointer-events-none absolute left-2.5 top-2.5 z-10 rounded-lg border border-amber-200 bg-white/95 px-2.5 py-1.5 text-[11px] font-semibold text-amber-800 shadow-sm">
            Gambar peta sedang tidak terjangkau. Kamu tetap dapat menggeser pin atau memilih titik.
          </div>
        )}

        {/* Petunjuk cepat & atribusi OpenStreetMap */}
        <div
          data-map-control="true"
          onPointerDown={(event) => event.stopPropagation()}
          className="absolute bottom-2 left-2.5 right-2.5 z-20 flex flex-wrap items-center justify-between gap-2 pointer-events-none"
        >
          <span className="rounded-md bg-slate-900/75 px-2 py-1 text-[11px] font-semibold text-white backdrop-blur-sm">
            Klik peta atau geser pin untuk menandai lokasi
          </span>
          <a
            href="https://www.openstreetmap.org/copyright"
            target="_blank"
            rel="noopener noreferrer"
            onClick={(event) => event.stopPropagation()}
            className="pointer-events-auto rounded-md bg-white/90 px-2 py-0.5 text-[10px] font-semibold text-slate-700 shadow-sm hover:bg-white hover:underline"
          >
            © OpenStreetMap
          </a>
        </div>
      </div>

      {/* Ringkasan koordinat & alamat hasil reverse geocode */}
      <div className="rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div className="flex min-w-0 items-center gap-2">
            <MapPin size={15} className={`shrink-0 ${displayedPin ? palette.pin : "text-slate-400"}`} />
            {displayedPin ? (
              <span
                data-testid={`${testIdPrefix}-coordinate-readout`}
                className="font-mono font-bold text-slate-800"
              >
                {formatCoordinate(displayedPin.lat)}, {formatCoordinate(displayedPin.lng)}
              </span>
            ) : (
              <span data-testid={`${testIdPrefix}-coordinate-readout`} className="font-semibold text-slate-500">
                Belum ada titik pin. Klik di peta, cari alamat, atau tekan Gunakan lokasi saat ini.
              </span>
            )}
          </div>
          {isUnconfirmed ? (
            <span
              data-testid={`${testIdPrefix}-status-badge`}
              className="inline-flex items-center gap-1.5 rounded-full border border-amber-300 bg-amber-50 px-2.5 py-0.5 text-[11px] font-bold text-amber-900"
            >
              Titik belum dikonfirmasi
            </span>
          ) : isConfirmed ? (
            <span
              data-testid={`${testIdPrefix}-status-badge`}
              className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${palette.badge}`}
            >
              <CheckCircle2 size={12} aria-hidden="true" />
              Lokasi terkonfirmasi
            </span>
          ) : null}
        </div>

        {hasDraft && (
          <div className="mt-2.5 flex flex-wrap items-center gap-2 border-t border-slate-200/80 pt-2.5">
            {isUnconfirmed ? (
              <>
                <button
                  type="button"
                  disabled={isConfirming}
                  onClick={() => void handleConfirmLocation()}
                  data-testid={`${testIdPrefix}-confirm-btn`}
                  className={`inline-flex min-h-10 items-center justify-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-black shadow-sm transition active:scale-[0.98] focus-visible:outline-none focus-visible:ring-4 disabled:cursor-not-allowed disabled:opacity-60 ${palette.button}`}
                >
                  {isConfirming ? (
                    <Loader2 size={14} className="animate-spin" />
                  ) : (
                    <CheckCircle2 size={14} />
                  )}
                  <span>{isConfirming ? "Menyimpan lokasi…" : "Konfirmasi Titik Lokasi"}</span>
                </button>
                {confirmedCoords && (
                  <button
                    type="button"
                    disabled={isConfirming}
                    onClick={handleResetToConfirmed}
                    data-testid={`${testIdPrefix}-reset-btn`}
                    className="inline-flex min-h-10 items-center justify-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-700 transition hover:bg-slate-100 active:scale-[0.98] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-300 disabled:cursor-not-allowed disabled:opacity-60"
                  >
                    <RotateCcw size={13} />
                    <span>Batalkan perubahan</span>
                  </button>
                )}
              </>
            ) : (
              <button
                type="button"
                onClick={handleEditConfirmed}
                data-testid={`${testIdPrefix}-edit-btn`}
                className={`inline-flex min-h-9 items-center justify-center gap-1.5 rounded-xl border px-3 py-1.5 text-xs font-bold transition active:scale-[0.98] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-300 ${palette.applyBtn}`}
              >
                <Pencil size={13} />
                <span>Ubah Titik</span>
              </button>
            )}
          </div>
        )}

        {(reverseLoading || reverseAddress || reverseUnavailable) && (
          <div className="mt-2 border-t border-slate-200/80 pt-2">
            {reverseLoading ? (
              <p className="flex items-center gap-1.5 text-slate-500">
                <Loader2 size={13} className="animate-spin" />
                Membaca perkiraan alamat dari titik pin…
              </p>
            ) : reverseAddress ? (
              <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <p
                  data-testid={`${testIdPrefix}-reverse-address`}
                  className="min-w-0 flex-1 break-words leading-5 text-slate-600"
                >
                  <span className="font-bold text-slate-700">Perkiraan area: </span>
                  {reverseAddress}
                </p>
                {onApplySuggestedAddress && (
                  <button
                    type="button"
                    data-testid={`${testIdPrefix}-apply-address-btn`}
                    onClick={() => onApplySuggestedAddress(reverseAddress)}
                    className={`shrink-0 rounded-lg border px-2.5 py-1.5 text-[11px] font-bold transition ${palette.applyBtn}`}
                  >
                    Pakai alamat ini
                  </button>
                )}
              </div>
            ) : (
              <p data-testid={`${testIdPrefix}-reverse-fallback`} className="text-slate-500">
                Perkiraan nama jalan tidak dapat dimuat saat ini; koordinat pin tetap tersimpan akurat.
              </p>
            )}
          </div>
        )}

        <p className="mt-2 leading-5 text-slate-500">{helperText}</p>
      </div>
    </div>
  );
}
