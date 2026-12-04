import { EDUCATION_LEVELS, GRADES_BY_EDUCATION_LEVEL } from "@/lib/educationCatalog";
import { parseCoordinate } from "@/lib/osmMap";

export const PENDING_GUEST_ORDER_DRAFT_KEY = "pending_guest_order_draft";
const DRAFT_TTL_MS = 60 * 60 * 1000;

export type PendingGuestOrderDraft = {
  order_code: string;
  saved_at: string;
  name: string;
  phone: string;
  email: string;
  education_level: string;
  grade: string;
  mode: "online" | "offline" | string;
  latitude: number | null;
  longitude: number | null;
  address: string;
  maps_link?: string;
  location_consent?: boolean;
};

export function normalizeEducationSelection(
  rawLevel?: string | null,
  rawGrade?: string | null,
): { student_education_level: string; grade: string } {
  const trimmedLevel = typeof rawLevel === "string" ? rawLevel.trim() : "";
  const canonicalLevel = trimmedLevel.toLowerCase() === "mahasiswa" ? "Umum" : trimmedLevel;
  const validLevels: readonly string[] = EDUCATION_LEVELS;
  if (!validLevels.includes(canonicalLevel)) {
    return { student_education_level: "", grade: "" };
  }

  let trimmedGrade = typeof rawGrade === "string" ? rawGrade.trim() : "";
  if (
    trimmedGrade
    && ["SD", "SMP", "SMA"].includes(canonicalLevel)
    && /^\d{1,2}$/.test(trimmedGrade)
  ) {
    trimmedGrade = `Kelas ${trimmedGrade}`;
  }

  const allowedGrades = GRADES_BY_EDUCATION_LEVEL[canonicalLevel] || [];
  const normalizedGrade = allowedGrades.includes(trimmedGrade) ? trimmedGrade : "";

  return {
    student_education_level: canonicalLevel,
    grade: normalizedGrade,
  };
}

export function savePendingGuestOrderDraft(
  draft: Omit<PendingGuestOrderDraft, "saved_at">,
): void {
  try {
    const payload: PendingGuestOrderDraft = {
      ...draft,
      order_code: String(draft.order_code || "").trim(),
      saved_at: new Date().toISOString(),
    };
    sessionStorage.setItem(PENDING_GUEST_ORDER_DRAFT_KEY, JSON.stringify(payload));
  } catch {
    // Penyimpanan sessionStorage bersifat opsional.
  }
}

export function clearPendingGuestOrderDraft(): void {
  try {
    sessionStorage.removeItem(PENDING_GUEST_ORDER_DRAFT_KEY);
  } catch {
    // Abaikan jika sessionStorage tidak tersedia.
  }
}

export function readPendingGuestOrderDraft(
  expectedOrderCode?: string | null,
): PendingGuestOrderDraft | null {
  try {
    const raw = sessionStorage.getItem(PENDING_GUEST_ORDER_DRAFT_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as Partial<PendingGuestOrderDraft> | null;
    if (!parsed || typeof parsed !== "object" || !parsed.order_code) {
      sessionStorage.removeItem(PENDING_GUEST_ORDER_DRAFT_KEY);
      return null;
    }

    const savedTime = parsed.saved_at ? Date.parse(parsed.saved_at) : Number.NaN;
    if (!Number.isFinite(savedTime) || Date.now() - savedTime > DRAFT_TTL_MS) {
      sessionStorage.removeItem(PENDING_GUEST_ORDER_DRAFT_KEY);
      return null;
    }

    const expected = (expectedOrderCode || "").trim();
    const draftCode = String(parsed.order_code).trim();
    if (expected && draftCode !== expected) {
      return null;
    }

    const latitude = parseCoordinate(parsed.latitude, "lat");
    const longitude = parseCoordinate(parsed.longitude, "lng");

    return {
      order_code: draftCode,
      saved_at: String(parsed.saved_at),
      name: typeof parsed.name === "string" ? parsed.name.trim() : "",
      phone: typeof parsed.phone === "string" ? parsed.phone.trim() : "",
      email: typeof parsed.email === "string" ? parsed.email.trim().toLowerCase() : "",
      education_level: typeof parsed.education_level === "string" ? parsed.education_level.trim() : "",
      grade: typeof parsed.grade === "string" ? parsed.grade.trim() : "",
      mode: typeof parsed.mode === "string" ? parsed.mode.trim() : "",
      latitude: latitude !== null && longitude !== null ? latitude : null,
      longitude: latitude !== null && longitude !== null ? longitude : null,
      address: typeof parsed.address === "string" ? parsed.address.trim() : "",
      maps_link: typeof parsed.maps_link === "string" ? parsed.maps_link.trim() : undefined,
      location_consent: Boolean(parsed.location_consent),
    };
  } catch {
    return null;
  }
}
