import { formatWibDateTime, parseJakartaDateTime } from "./date";

export interface MonitoringPersonSummary {
  id: number | null;
  name: string;
  email?: string | null;
}

export interface MonitoringActiveOffer {
  id: number;
  teacher_id: number;
  teacher_name: string;
  distance_km?: number | null;
  offered_at?: string | null;
  expires_at?: string | null;
  is_overdue: boolean;
}

export interface MonitoringOfferHistory {
  id: number;
  teacher: MonitoringPersonSummary & {
    rating_average: number;
    rating_count: number;
    max_travel_km?: number | null;
  };
  status: string;
  status_label: string;
  distance_km?: number | null;
  offered_at?: string | null;
  expires_at?: string | null;
  responded_at?: string | null;
  rejection_reason?: string | null;
  is_overdue: boolean;
}

export interface MonitoringOperationHistory {
  id: number;
  action: "radius_expanded" | "teacher_assigned_manually" | string;
  action_label: string;
  reason?: string | null;
  before_state?: Record<string, unknown> | null;
  after_state?: Record<string, unknown> | null;
  metadata?: Record<string, unknown> | null;
  actor?: MonitoringPersonSummary | null;
  created_at?: string | null;
}

export interface MonitoringSearchItem {
  id: number;
  student: MonitoringPersonSummary;
  subject_name: string;
  education_level: string;
  grade?: string | null;
  learning_mode: "online" | "offline";
  class_type: "private";
  scheduled_at?: string | null;
  is_past_scheduled_at?: boolean;
  status: "matching" | "teacher_pending" | "no_teacher" | "expired";
  status_label: string;
  status_description: string;
  search_radius_km: number | null;
  matching_attempts: number;
  search_started_at?: string | null;
  search_expires_at?: string | null;
  search_window_minutes?: number | null;
  teacher_response_deadline?: string | null;
  next_matching_at?: string | null;
  active_offer_count: number;
  search_age_minutes: number;
  search_age_seconds?: number | null;
  needs_attention: boolean;
  attention_reason?: string | null;
  can_synchronize: boolean;
  next_radius_km?: number | null;
  can_expand_radius: boolean;
  can_assign_manually: boolean;
  can_cancel_search?: boolean;
  matched_teacher?: MonitoringPersonSummary | null;
  active_offer?: MonitoringActiveOffer | null;
  active_offers?: MonitoringActiveOffer[];
  offer_totals: {
    total: number;
    rejected: number;
    expired: number;
    accepted: number;
  };
  source: {
    type: "package";
    label: "Paket Belajar";
    is_legacy: false;
    package_id?: number | null;
    package_status?: string | null;
  };
}

export interface MonitoringOperationDisplayItem extends MonitoringOperationHistory {
  display_label: string;
  repeat_count?: number;
  earliest_created_at?: string | null;
}

export function isScheduledAtPassed(
  item: Pick<MonitoringSearchItem, "scheduled_at" | "is_past_scheduled_at">,
  nowMs = Date.now(),
): boolean {
  if (typeof item.is_past_scheduled_at === "boolean") {
    return item.is_past_scheduled_at;
  }
  const parsed = parseJakartaDateTime(item.scheduled_at);
  if (!parsed) return false;
  return nowMs >= parsed.getTime();
}

export function isSearchWindowExpired(
  item: Pick<MonitoringSearchItem, "search_expires_at" | "status">,
  nowMs = Date.now(),
): boolean {
  if (item.status === "expired") return true;
  const parsed = parseJakartaDateTime(item.search_expires_at);
  if (!parsed) return false;
  return nowMs >= parsed.getTime();
}

function resolveOperationTutorName(
  operation: MonitoringOperationHistory,
  offers: MonitoringOfferHistory[],
): string | null {
  const metadataName = operation.metadata?.teacher_name;
  if (typeof metadataName === "string" && metadataName.trim()) {
    return metadataName.trim();
  }
  const offerId = Number(operation.metadata?.offer_id);
  if (Number.isFinite(offerId) && offerId > 0) {
    const matchedByOffer = offers.find((offer) => offer.id === offerId);
    if (matchedByOffer?.teacher?.name) return matchedByOffer.teacher.name;
  }
  const teacherId = Number(operation.metadata?.teacher_id);
  if (Number.isFinite(teacherId) && teacherId > 0) {
    const matchedByTeacher = offers.find((offer) => offer.teacher?.id === teacherId);
    if (matchedByTeacher?.teacher?.name) return matchedByTeacher.teacher.name;
  }
  return null;
}

function wibMinuteStamp(value?: string | null): string | null {
  const parsed = parseJakartaDateTime(value);
  if (!parsed) return null;
  return new Intl.DateTimeFormat("en-CA", {
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
    hour: "2-digit",
    minute: "2-digit",
    hour12: false,
    timeZone: "Asia/Jakarta",
  }).format(parsed);
}

function isSameWaitingOperation(
  a: MonitoringOperationHistory,
  b: MonitoringOperationHistory,
): boolean {
  if (a.action !== "waiting_for_availability" || b.action !== "waiting_for_availability") {
    return false;
  }
  const reasonA = String(a.reason ?? "").trim();
  const reasonB = String(b.reason ?? "").trim();
  const codeA = String(a.metadata?.code ?? "");
  const codeB = String(b.metadata?.code ?? "");
  const radiusA = String(a.after_state?.search_radius_km ?? "");
  const radiusB = String(b.after_state?.search_radius_km ?? "");
  return reasonA === reasonB && codeA === codeB && radiusA === radiusB;
}

export function groupOperationHistory(
  operations: MonitoringOperationHistory[],
  offers: MonitoringOfferHistory[],
): MonitoringOperationDisplayItem[] {
  const result: MonitoringOperationDisplayItem[] = [];
  let index = 0;

  while (index < operations.length) {
    const current = operations[index];

    if (current.action === "waiting_for_availability") {
      const batch: MonitoringOperationHistory[] = [current];
      while (index + 1 < operations.length && isSameWaitingOperation(current, operations[index + 1])) {
        batch.push(operations[index + 1]);
        index += 1;
      }

      const earliest = batch[batch.length - 1]?.created_at ?? null;
      result.push({
        ...current,
        display_label: current.action_label,
        repeat_count: batch.length,
        earliest_created_at: batch.length > 1 && earliest !== current.created_at ? earliest : null,
      });
      index += 1;
      continue;
    }

    if (current.action !== "offer_expired") {
      result.push({
        ...current,
        display_label: current.action_label,
      });
      index += 1;
      continue;
    }

    const batch: MonitoringOperationHistory[] = [current];
    const baseMs = parseJakartaDateTime(current.created_at)?.getTime() ?? Number.NaN;
    const baseMinute = wibMinuteStamp(current.created_at);

    while (index + 1 < operations.length && operations[index + 1].action === "offer_expired") {
      const next = operations[index + 1];
      const nextMs = parseJakartaDateTime(next.created_at)?.getTime() ?? Number.NaN;
      const nextMinute = wibMinuteStamp(next.created_at);
      const sameMinute = baseMinute !== null && nextMinute !== null && baseMinute === nextMinute;
      const withinSixtySeconds = !Number.isNaN(baseMs) && !Number.isNaN(nextMs) && Math.abs(baseMs - nextMs) <= 60_000;
      const bothMissingTimestamp = !current.created_at && !next.created_at;

      if (!sameMinute && !withinSixtySeconds && !bothMissingTimestamp) {
        break;
      }

      batch.push(next);
      index += 1;
    }

    const tutorNames = Array.from(
      new Set(
        batch
          .map((item) => resolveOperationTutorName(item, offers))
          .filter((name): name is string => Boolean(name)),
      ),
    );

    const displayLabel = batch.length === 1
      ? (tutorNames[0] ? `${current.action_label} · ${tutorNames[0]}` : current.action_label)
      : (tutorNames.length > 0
        ? `${current.action_label} · ${tutorNames.join(", ")}`
        : `${current.action_label} (${batch.length} penawaran)`);

    result.push({
      ...current,
      reason: batch.find((item) => item.reason)?.reason ?? current.reason,
      display_label: displayLabel,
    });
    index += 1;
  }

  return result;
}

export function resolveAttentionReason(
  item: MonitoringSearchItem,
  offers?: MonitoringOfferHistory[],
  automaticCandidateCount?: number | null,
  nowMs = Date.now(),
): string | null {
  if (!item.attention_reason) return null;

  const isPastScheduled = isScheduledAtPassed(item, nowMs);
  const windowExpired = isSearchWindowExpired(item, nowMs);
  const isOffline = item.learning_mode === "offline";
  const hasNextRadius = isOffline && Boolean(item.next_radius_km);

  const hasDeclinedOrExpiredOffers =
    item.offer_totals.rejected > 0
    || item.offer_totals.expired > 0
    || Boolean(offers?.some((offer) => offer.status === "rejected" || offer.status === "expired"));
  const autoCandidates = automaticCandidateCount ?? item.offer_totals.total;

  if (item.status === "no_teacher") {
    if (
      autoCandidates > 0
      && item.offer_totals.total > 0
      && hasDeclinedOrExpiredOffers
      && item.offer_totals.accepted === 0
    ) {
      if (isPastScheduled) {
        return "Semua penawaran otomatis ditolak atau kedaluwarsa dan waktu mulai kelas sudah terlewati. Admin dapat meninjau riwayat penawaran atau membatalkan pencarian.";
      }

      if (hasNextRadius) {
        return windowExpired
          ? "Batas pencarian otomatis berakhir dan semua penawaran ditolak atau kedaluwarsa. Admin dapat meninjau riwayat penawaran, memperluas radius pencarian, atau menetapkan tutor manual jika ada kandidat yang layak."
          : "Semua penawaran saat ini ditolak atau kedaluwarsa. Admin dapat meninjau riwayat penawaran, memperluas radius pencarian, atau menetapkan tutor manual jika ada kandidat yang layak.";
      }

      return windowExpired
        ? "Batas pencarian otomatis berakhir dan semua penawaran ditolak atau kedaluwarsa. Admin dapat meninjau riwayat penawaran atau menetapkan tutor manual jika ada kandidat yang layak."
        : "Semua penawaran otomatis ditolak atau kedaluwarsa. Admin dapat meninjau riwayat penawaran atau menetapkan tutor manual jika ada kandidat yang layak.";
    }

    if (autoCandidates === 0 && item.offer_totals.total === 0) {
      if (isPastScheduled) {
        return isOffline && item.search_radius_km
          ? `Belum ada tutor yang cocok pada radius ${item.search_radius_km} km hingga waktu mulai kelas terlewati. Admin dapat membatalkan pencarian.`
          : "Belum ada tutor online yang cocok hingga waktu mulai kelas terlewati. Admin dapat membatalkan pencarian.";
      }

      if (hasNextRadius && item.search_radius_km) {
        return windowExpired
          ? `Batas pencarian otomatis berakhir tanpa tutor yang cocok pada radius ${item.search_radius_km} km. Admin dapat memperluas radius pencarian.`
          : `Belum ada tutor yang cocok pada radius ${item.search_radius_km} km. Admin dapat memperluas radius pencarian.`;
      }

      if (isOffline && item.search_radius_km) {
        return windowExpired
          ? `Batas pencarian otomatis berakhir dan belum ada tutor yang cocok hingga radius ${item.search_radius_km} km.`
          : `Belum ada tutor yang cocok pada radius ${item.search_radius_km} km.`;
      }

      return windowExpired
        ? "Batas pencarian otomatis berakhir tanpa tutor online yang cocok pada jadwal dan kebutuhan ini."
        : "Belum ada tutor online yang cocok pada jadwal dan kebutuhan ini.";
    }
  }

  return item.attention_reason;
}

function latestTimestampIso(candidates: Array<string | null | undefined>): string | null {
  let latestIso: string | null = null;
  let latestMs = Number.NEGATIVE_INFINITY;
  for (const candidate of candidates) {
    const parsed = parseJakartaDateTime(candidate);
    if (!parsed) continue;
    const ms = parsed.getTime();
    if (ms > latestMs) {
      latestMs = ms;
      latestIso = candidate ?? null;
    }
  }
  return latestIso;
}

export function formatTeacherResponseDeadline(
  item: Pick<
    MonitoringSearchItem,
    "status" | "active_offer_count" | "active_offer" | "active_offers" | "teacher_response_deadline" | "search_expires_at" | "offer_totals"
  >,
  offers: MonitoringOfferHistory[] = [],
  nowMs = Date.now(),
): string {
  const activeOfferCandidates = [
    ...(item.active_offers ?? []).map((offer) => offer.expires_at),
    item.active_offer?.expires_at,
  ];
  const hasPendingOfferInHistory = offers.some((offer) => offer.status === "pending");
  const hasActiveOffer = item.active_offer_count > 0 || Boolean(item.active_offer) || hasPendingOfferInHistory;

  if (hasActiveOffer) {
    const activeDeadline =
      item.teacher_response_deadline
      || latestTimestampIso([
        ...activeOfferCandidates,
        ...offers.filter((offer) => offer.status === "pending").map((offer) => offer.expires_at),
      ]);
    const parsed = parseJakartaDateTime(activeDeadline);
    if (parsed) {
      const formatted = formatWibDateTime(parsed, { withWib: true, fallback: "Belum tersedia" });
      if (item.active_offer?.is_overdue || parsed.getTime() <= nowMs) {
        return `Terlewati (${formatted})`;
      }
      return formatted;
    }
  }

  const windowEnded = isSearchWindowExpired(item, nowMs);
  if (windowEnded && item.search_expires_at) {
    const formattedEnd = formatWibDateTime(item.search_expires_at, { withWib: true, fallback: "" });
    if (formattedEnd) {
      return `Tidak ada penawaran aktif (berakhir ${formattedEnd})`;
    }
  }

  const hasPastOffers = item.offer_totals.total > 0 || offers.length > 0;
  if (hasPastOffers) {
    const endedAt = latestTimestampIso([
      ...offers.map((offer) => offer.responded_at || offer.expires_at),
      item.search_expires_at,
    ]);
    const formattedEnd = formatWibDateTime(endedAt, { withWib: true, fallback: "" });
    return formattedEnd
      ? `Tidak ada penawaran aktif (berakhir ${formattedEnd})`
      : "Tidak ada penawaran aktif";
  }

  return windowEnded ? "Tidak ada penawaran aktif" : "Belum ada penawaran aktif";
}
