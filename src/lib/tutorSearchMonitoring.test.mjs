import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";
import vm from "node:vm";
import ts from "typescript";

async function readSource(relativePath) {
  return readFile(new URL(relativePath, import.meta.url), "utf8");
}

async function loadTsModule(relativePath, requireOverrides = {}) {
  const source = await readSource(relativePath);
  const { outputText } = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
  });
  const module = { exports: {} };
  const requireModule = (name) => {
    if (Object.hasOwn(requireOverrides, name)) return requireOverrides[name];
    return require(name);
  };
  vm.runInNewContext(outputText, { module, exports: module.exports, require: requireModule }, { filename: relativePath });
  return module.exports;
}

test("formatOfferRejectionReason localizes all tutor decline enums and preserves optional notes", async () => {
  const { formatOfferRejectionReason, isStructuralOfferRejectionReason } = await loadTsModule("./statusLabels.ts");

  assert.equal(formatOfferRejectionReason("schedule"), "Jadwal tidak sesuai / bentrok");
  assert.equal(formatOfferRejectionReason("schedule: Bentrok kelas sore"), "Jadwal tidak sesuai / bentrok (Bentrok kelas sore)");
  assert.equal(formatOfferRejectionReason("capacity"), "Kapasitas mengajar penuh");
  assert.equal(formatOfferRejectionReason("subject"), "Mata pelajaran tidak sesuai");
  assert.equal(formatOfferRejectionReason("material"), "Materi tidak sesuai kompetensi tutor");
  assert.equal(formatOfferRejectionReason("location"), "Lokasi terlalu jauh / di luar jangkauan");
  assert.equal(formatOfferRejectionReason("too_far"), "Lokasi terlalu jauh / di luar jangkauan");
  assert.equal(formatOfferRejectionReason("personal"), "Alasan pribadi / berhalangan");
  assert.equal(formatOfferRejectionReason("expired"), "Penawaran kedaluwarsa tanpa jawaban");
  assert.equal(
    formatOfferRejectionReason("Jadwal tutor tidak lagi tersedia setelah penawaran diterima."),
    "Jadwal tutor tidak lagi tersedia setelah penawaran diterima.",
  );
  assert.equal(formatOfferRejectionReason(null), "-");

  assert.equal(isStructuralOfferRejectionReason("schedule"), true);
  assert.equal(isStructuralOfferRejectionReason("schedule: Ada kelas lain"), true);
  assert.equal(isStructuralOfferRejectionReason("subject"), true);
  assert.equal(isStructuralOfferRejectionReason("capacity"), true);
  assert.equal(isStructuralOfferRejectionReason("location"), true);
  assert.equal(isStructuralOfferRejectionReason("too_far"), true);
  assert.equal(isStructuralOfferRejectionReason("material"), true);
  assert.equal(isStructuralOfferRejectionReason("personal"), false);
  assert.equal(isStructuralOfferRejectionReason("other: Sedang di luar kota"), false);
  assert.equal(isStructuralOfferRejectionReason(null), false);
});

test("groupOperationHistory collapses consecutive identical waiting_for_availability entries and preserves earliest timestamp", async () => {
  const dateMod = await loadTsModule("./date.ts");
  const mod = await loadTsModule("./tutorSearchMonitoring.ts", { "./date": dateMod });

  const grouped = mod.groupOperationHistory(
    [
      {
        id: 3,
        action: "matching_exhausted",
        action_label: "Batas pencarian berakhir",
        reason: "Batas waktu pencarian tutor telah berakhir.",
        created_at: "2026-12-04T15:27:00+07:00",
      },
      {
        id: 2,
        action: "waiting_for_availability",
        action_label: "Menunggu ketersediaan tutor",
        reason: "Belum ada kandidat tutor yang tersedia saat ini.",
        after_state: { search_radius_km: 3 },
        metadata: { code: "no_current_candidate" },
        created_at: "2026-12-04T15:00:00+07:00",
      },
      {
        id: 1,
        action: "waiting_for_availability",
        action_label: "Menunggu ketersediaan tutor",
        reason: "Belum ada kandidat tutor yang tersedia saat ini.",
        after_state: { search_radius_km: 3 },
        metadata: { code: "no_current_candidate" },
        created_at: "2026-12-04T14:30:00+07:00",
      },
    ],
    [],
  );

  assert.equal(grouped.length, 2);
  assert.equal(grouped[1].action, "waiting_for_availability");
  assert.equal(grouped[1].repeat_count, 2);
  assert.equal(grouped[1].created_at, "2026-12-04T15:00:00+07:00");
  assert.equal(grouped[1].earliest_created_at, "2026-12-04T14:30:00+07:00");
});

test("resolveAttentionReason and formatTeacherResponseDeadline tailor copy by mode, search expiry, and offer state", async () => {
  const dateMod = await loadTsModule("./date.ts");
  const mod = await loadTsModule("./tutorSearchMonitoring.ts", { "./date": dateMod });

  const nowMs = Date.parse("2026-12-04T09:00:00Z"); // 16:00 WIB
  const baseOnline = {
    id: 1,
    student: { id: 2, name: "Murid" },
    subject_name: "Matematika",
    education_level: "SMA",
    learning_mode: "online",
    class_type: "private",
    scheduled_at: "2026-12-05T14:00:00+07:00",
    is_past_scheduled_at: false,
    status: "no_teacher",
    status_label: "Tutor belum ditemukan",
    status_description: "",
    search_radius_km: null,
    matching_attempts: 1,
    search_started_at: "2026-12-04T14:26:00+07:00",
    search_expires_at: "2026-12-04T15:26:00+07:00",
    active_offer_count: 0,
    search_age_minutes: 60,
    needs_attention: true,
    attention_reason: "placeholder",
    can_synchronize: false,
    next_radius_km: null,
    can_expand_radius: false,
    can_assign_manually: true,
    can_cancel_search: false,
    active_offer: null,
    active_offers: [],
    offer_totals: { total: 1, rejected: 0, expired: 1, accepted: 0 },
    source: { type: "package", label: "Paket Belajar", is_legacy: false },
  };

  const onlineMsg = mod.resolveAttentionReason(baseOnline, [], 1, nowMs);
  assert.match(onlineMsg, /Batas pencarian otomatis berakhir/);
  assert.doesNotMatch(onlineMsg, /memperluas/);
  assert.doesNotMatch(onlineMsg, /membatalkan/);

  const offlineExpandable = {
    ...baseOnline,
    learning_mode: "offline",
    search_radius_km: 3,
    next_radius_km: 5,
    can_expand_radius: true,
  };
  const offlineMsg = mod.resolveAttentionReason(offlineExpandable, [], 1, nowMs);
  assert.match(offlineMsg, /memperluas radius pencarian/);

  const deadlineNote = mod.formatTeacherResponseDeadline(baseOnline, [], nowMs);
  assert.equal(deadlineNote, "Tidak ada penawaran aktif (berakhir 4 Des 2026, 15.26 WIB)");
});

test("TutorSearchMonitoring uses date.ts WIB helpers, localized rejection reasons, and consistent admin copy", async () => {
  const source = await readSource("../pages/admin/TutorSearchMonitoring.tsx");

  assert.match(source, /from "@\/lib\/date"/);
  assert.match(source, /formatOfferRejectionReason\(/);
  assert.match(source, /tutor dikirimi penawaran/);
  assert.doesNotMatch(source, /tutor menerima penawaran/);
  assert.match(source, /Perluas radius \(khusus offline\)/);
  assert.match(source, /\(\+\$\{remainingCount\} bab lainnya\)/);
  assert.match(source, /formatTeacherResponseDeadline\(/);
  assert.match(source, /pemeriksaan identik diringkas/);
});
