const STATUS_LABELS: Record<string, string> = {
  open: "Terbuka",
  pending: "Menunggu",
  in_progress: "Sedang berlangsung",
  submitted: "Diajukan",
  approved: "Disetujui",
  rejected: "Ditolak",
  expired: "Kedaluwarsa",
  paid: "Lunas",
  unpaid: "Belum dibayar",
  awaiting_payment: "Menunggu pembayaran",
  payment_submitted: "Pembayaran dikirim",
  payment_rejected: "Pembayaran ditolak",
  payment_expired: "Pembayaran kedaluwarsa",
  refund_pending: "Menunggu pengembalian dana",
  refunded: "Dana dikembalikan",
  processing: "Diproses",
  unclear: "Belum dapat dipastikan",
  active: "Aktif",
  inactive: "Nonaktif",
  banned: "Diblokir",
  suspended: "Ditangguhkan",
  cancelled: "Dibatalkan",
  canceled: "Dibatalkan",
  completed: "Selesai",
  confirmed: "Terkonfirmasi",
  scheduled: "Terjadwal",
  matched: "Tutor ditemukan",
  matching: "Mencari tutor",
  teacher_pending: "Menunggu tutor",
  teacher_selected: "Tutor dipilih",
  accepted: "Diterima",
  no_teacher: "Belum ada tutor",
  resolved: "Selesai ditangani",
  closed: "Ditutup",
  under_review: "Sedang ditinjau",
  reviewing: "Sedang ditinjau",
  ready: "Siap",
  held: "Ditahan",
  disbursed: "Dicairkan",
  failed: "Gagal",
  success: "Berhasil",
  draft: "Draf",
  absent: "Tidak hadir",
  present: "Hadir",
  unknown: "Belum diketahui",
  none: "Tidak ada",
  awaiting_destination: "Menunggu tujuan dana",
  admin_review_required: "Diperiksa admin",
  "admin review required": "Diperiksa admin",
  awaiting_student_approval: "Menunggu murid",
  "awaiting student approval": "Menunggu murid",
  absence_review: "Kehadiran diperiksa",
  "absence review": "Kehadiran diperiksa",
  disputed: "Keberatan diperiksa",
  emergency_refund_pending: "Refund darurat",
  "emergency refund pending": "Refund darurat",
  partially_refunded: "Sebagian direfund",
  "partially refunded": "Sebagian direfund",
};

const DISPUTE_STATUS_LABELS: Record<string, string> = {
  ...STATUS_LABELS,
  open: "Terbuka",
  under_review: "Sedang ditinjau",
  resolved: "Selesai ditangani",
  rejected: "Ditolak",
  closed: "Ditutup",
  escalated: "Dieskalasi",
};

const REFUND_STATUS_LABELS: Record<string, string> = {
  ...STATUS_LABELS,
  pending: "Menunggu",
  processing: "Sedang diproses",
  approved: "Disetujui",
  paid: "Sudah ditransfer",
  completed: "Selesai",
  rejected: "Ditolak",
  failed: "Gagal",
  cancelled: "Dibatalkan",
  awaiting_destination: "Menunggu tujuan dana",
};

const PAYOUT_STATUS_LABELS: Record<string, string> = {
  ...STATUS_LABELS,
  pending: "Menunggu pencairan",
  held: "Ditahan",
  eligible: "Siap dicairkan",
  processing: "Sedang dicairkan",
  paid: "Sudah dicairkan",
  disbursed: "Sudah dicairkan",
  cancelled: "Dibatalkan",
  rejected: "Ditolak",
  none: "Belum diproses",
};

const EVIDENCE_STATE_LABELS: Record<string, string> = {
  unclear: "Belum dapat dipastikan",
  both_confirmed: "Tutor dan murid mengonfirmasi",
  tutor_confirmed_only: "Hanya tutor mengonfirmasi",
  student_confirmed_only: "Hanya murid mengonfirmasi",
  confirmed: "Terkonfirmasi",
  tutor_absent: "Tutor tidak hadir",
  student_absent: "Murid tidak hadir",
  no_evidence: "Belum ada bukti",
  complete: "Bukti lengkap",
  partial: "Bukti sebagian",
};

const ADMIN_MODULE_LABELS: Record<string, string> = {
  admins: "Admin & akses",
  auth: "Autentikasi",
  pricing: "Tarif & harga",
  tutors: "Tutor",
  users: "Pengguna",
  finance: "Keuangan",
  payments: "Pembayaran",
  payouts: "Pencairan",
  refunds: "Pengembalian dana",
  cases: "Pusat kasus",
  disputes: "Keberatan",
  classes: "Kelas",
  cheap_classes: "Kelas hemat",
  packages: "Paket belajar",
  matching: "Pencarian tutor",
  subjects: "Mata pelajaran",
  programs: "Program",
  ratings: "Ulasan",
  website: "Website publik",
  notifications: "Notifikasi",
  settings: "Pengaturan",
  stage_five: "Promo & konten",
  notes: "Catatan admin",
  audit: "Log audit",
};

const AUDIENCE_LABELS: Record<string, string> = {
  all: "Semua pengguna",
  public: "Publik",
  guest: "Tamu",
  student: "Murid",
  students: "Murid",
  teacher: "Tutor",
  teachers: "Tutor",
  tutor: "Tutor",
  admin: "Admin",
  admins: "Admin",
};

const CONTEXT_LABELS: Record<string, string> = {
  dashboard: "Dasbor",
  packages: "Paket belajar",
  classes: "Kelas",
  my_classes: "Kelas saya",
  schedule: "Jadwal",
  wallet: "Dompet",
  profile: "Profil",
  messages: "Pesan",
  notifications: "Notifikasi",
  history: "Riwayat",
  progress: "Progres belajar",
  vouchers: "Voucher",
  cheap_classes: "Kelas hemat",
  general: "Umum",
};

const OFFER_REJECTION_REASON_LABELS: Record<string, string> = {
  schedule: "Jadwal tidak sesuai / bentrok",
  schedule_conflict: "Jadwal tidak sesuai / bentrok",
  conflict: "Jadwal tidak sesuai / bentrok",
  capacity: "Kapasitas mengajar penuh",
  subject: "Mata pelajaran tidak sesuai",
  material: "Materi tidak sesuai kompetensi tutor",
  location: "Lokasi terlalu jauh / di luar jangkauan",
  too_far: "Lokasi terlalu jauh / di luar jangkauan",
  personal: "Alasan pribadi / berhalangan",
  expired: "Penawaran kedaluwarsa tanpa jawaban",
  no_response: "Tidak dijawab hingga batas waktu",
  unavailable: "Tutor sedang tidak tersedia",
  other: "Alasan lainnya",
};

const STRUCTURAL_OFFER_REJECTION_REASONS = new Set([
  "schedule",
  "schedule_conflict",
  "conflict",
  "subject",
  "material",
  "capacity",
  "location",
  "too_far",
]);

function normalizeEnumKey(value?: string | null): string {
  return String(value ?? "").trim().toLowerCase();
}

function humanizeFallback(key: string): string {
  const spaced = key.replace(/_/g, " ").trim();
  return spaced ? `${spaced.charAt(0).toUpperCase()}${spaced.slice(1)}` : "-";
}

function lookupLabel(map: Record<string, string>, value?: string | null, fallback = "-"): string {
  const key = normalizeEnumKey(value);
  if (!key) return fallback;
  const snakeKey = key.replace(/\s+/g, "_");
  return map[key] || map[snakeKey] || humanizeFallback(key);
}

export function formatStatusLabel(status?: string | null, fallback = "-"): string {
  return lookupLabel(STATUS_LABELS, status, fallback);
}

export function formatDisputeStatusLabel(status?: string | null, fallback = "-"): string {
  return lookupLabel(DISPUTE_STATUS_LABELS, status, fallback);
}

export function formatRefundStatusLabel(status?: string | null, fallback = "-"): string {
  return lookupLabel(REFUND_STATUS_LABELS, status, fallback);
}

export function formatPayoutStatusLabel(status?: string | null, fallback = "-"): string {
  return lookupLabel(PAYOUT_STATUS_LABELS, status, fallback);
}

export function formatEvidenceStateLabel(state?: string | null, fallback = "Belum dapat dipastikan"): string {
  const key = normalizeEnumKey(state);
  if (!key) return fallback;
  return EVIDENCE_STATE_LABELS[key] || fallback;
}

export function formatAdminModuleLabel(module?: string | null, fallback = "-"): string {
  return lookupLabel(ADMIN_MODULE_LABELS, module, fallback);
}

export function formatAudienceLabel(audience?: string | null, fallback = "-"): string {
  return lookupLabel(AUDIENCE_LABELS, audience, fallback);
}

export function formatContextLabel(context?: string | null, fallback = "-"): string {
  return lookupLabel(CONTEXT_LABELS, context, fallback);
}

function parseOfferRejectionCode(reason?: string | null): { code: string; note: string } {
  const trimmed = String(reason ?? "").trim();
  if (!trimmed) return { code: "", note: "" };
  const colonIdx = trimmed.indexOf(":");
  if (colonIdx > 0) {
    const rawCode = normalizeEnumKey(trimmed.slice(0, colonIdx)).replace(/\s+/g, "_");
    const note = trimmed.slice(colonIdx + 1).trim();
    return { code: rawCode, note };
  }
  return { code: normalizeEnumKey(trimmed).replace(/\s+/g, "_"), note: "" };
}

export function isStructuralOfferRejectionReason(reason?: string | null): boolean {
  const { code } = parseOfferRejectionCode(reason);
  return code !== "" && STRUCTURAL_OFFER_REJECTION_REASONS.has(code);
}

export function formatOfferRejectionReason(reason?: string | null, fallback = "-"): string {
  const trimmed = String(reason ?? "").trim();
  if (!trimmed) return fallback;
  const { code, note } = parseOfferRejectionCode(trimmed);
  const label = OFFER_REJECTION_REASON_LABELS[code];
  if (label) {
    return note ? `${label} (${note})` : label;
  }
  return trimmed;
}
