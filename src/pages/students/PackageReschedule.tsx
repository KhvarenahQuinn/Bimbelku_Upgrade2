import { useCallback, useEffect, useMemo, useState } from "react";
import { Link, useNavigate, useParams } from "react-router-dom";
import { AlertCircle, ArrowLeft, CalendarClock, CheckCircle2, Loader2, RefreshCw } from "lucide-react";

import StudentLayout from "@/components/StudentLayout";
import { ResponsiveSelect } from "@/components/ResponsiveSelect";
import http, { getApiError, getCached } from "@/lib/http";
import { addJakartaDays, formatWibDate, jakartaIsoWeekday, parseJakartaDateTime, parseJakartaInput, toJakartaDateInput } from "@/lib/date";
import { notify } from "@/lib/notify";
import WorkspacePageIntro from "@/components/WorkspacePageIntro";

type TimeSlot = { id: number; start_time: string; label?: string | null };
type BookingRules = { booking_lead_hours: number };
type Session = { id: number; start_at?: string | null };
type MatchingState = { can_change_schedule?: boolean; message?: string | null; reason_code?: string | null };
type PackageSubject = {
  id: number;
  name: string;
  allocated_sessions: number;
  status: string;
  sessions?: Session[] | null;
  matching?: MatchingState | null;
};
type PackageData = {
  id: number;
  package_code: string;
  learning_mode: "online" | "offline";
  duration_hours: 1 | 2;
  subjects?: PackageSubject[] | null;
};
type Draft = {
  id: number;
  name: string;
  count: number;
  startDate: string;
  time: string;
  weekdays: number[];
  schedules: string[];
};

const WEEKDAYS = [
  { value: 1, short: "Sen" }, { value: 2, short: "Sel" }, { value: 3, short: "Rab" },
  { value: 4, short: "Kam" }, { value: 5, short: "Jum" }, { value: 6, short: "Sab" }, { value: 7, short: "Min" },
];
const wibDateTime = (value: string) => {
  const parsed = parseJakartaDateTime(value);
  if (!parsed) return { date: "", time: "" };
  const parts = new Intl.DateTimeFormat("en-GB", { timeZone: "Asia/Jakarta", year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit", hourCycle: "h23" }).formatToParts(parsed);
  const part = (type: string) => parts.find((item) => item.type === type)?.value || "";
  return { date: `${part("year")}-${part("month")}-${part("day")}`, time: `${part("hour")}:${part("minute")}` };
};
const earliest = (time: string, leadHours = 24) => {
  const threshold = new Date(Date.now() + leadHours * 60 * 60 * 1000);
  const thresholdDate = toJakartaDateInput(threshold);
  const [hourText = "00", minuteText = "00"] = time.split(":");
  const candidate = parseJakartaInput(
    `${thresholdDate}T${hourText.padStart(2, "0")}:${minuteText.padStart(2, "0")}`,
  );
  if (candidate && candidate.getTime() < threshold.getTime()) {
    return addJakartaDays(thresholdDate, 1);
  }
  return thresholdDate;
};
const buildSchedules = (count: number, startDate: string, time: string, weekdays: number[]) => {
  if (!startDate || !time || count < 1) return [];
  if (count === 1) return [`${startDate}T${time}`];
  if (!weekdays.length) return [];
  const result: string[] = [];
  let cursorDate = startDate.slice(0, 10);
  const days = new Set(weekdays);
  let guard = 0;
  while (result.length < count && guard < 730) {
    if (days.has(jakartaIsoWeekday(cursorDate))) result.push(`${cursorDate}T${time}`);
    cursorDate = addJakartaDays(cursorDate, 1);
    guard += 1;
  }
  return result;
};

export default function PackageReschedule() {
  const { id } = useParams();
  const navigate = useNavigate();
  const [pkg, setPkg] = useState<PackageData | null>(null);
  const [slots, setSlots] = useState<TimeSlot[]>([]);
  const [bookingLeadHours, setBookingLeadHours] = useState(24);
  const [drafts, setDrafts] = useState<Draft[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true); setError(null);
    try {
      const [packageResponse, slotResponse, rulesResponse] = await Promise.all([
        http.get<PackageData>(`/student/packages/${id}`),
        getCached<TimeSlot[]>("/learning-time-slots", { maxAgeMs: 5 * 60_000 }),
        getCached<BookingRules>("/package-booking-rules", { maxAgeMs: 5 * 60_000 }),
      ]);
      const data = packageResponse.data;
      const fullHourSlots = slotResponse.data.filter((slot) => slot.start_time.slice(3, 5) === "00");
      const editable = (data.subjects || []).filter((subject) => subject.matching?.can_change_schedule);
      if (!editable.length) throw new Error("Tidak ada jadwal yang dapat diubah pada paket ini.");
      const leadHours = rulesResponse.data.booking_lead_hours;
      setPkg(data); setSlots(fullHourSlots); setBookingLeadHours(leadHours);
      setDrafts(editable.map((subject) => {
        const old = (subject.sessions || []).map((session) => session.start_at).filter((value): value is string => Boolean(value));
        const fallbackTime = fullHourSlots.find((slot) => slot.start_time.slice(0, 5) === "18:00")?.start_time.slice(0, 5) || fullHourSlots[0]?.start_time.slice(0, 5) || "18:00";
        const time = old[0] ? wibDateTime(old[0]).time : fallbackTime;
        const startDate = earliest(time, leadHours);
        const maximumDays = Math.min(4, subject.allocated_sessions);
        const weekdays = subject.allocated_sessions === 1
          ? [jakartaIsoWeekday(startDate)]
          : old.length
            ? [...new Set(old.map((value) => jakartaIsoWeekday(wibDateTime(value).date)))].slice(0, maximumDays)
            : [jakartaIsoWeekday(startDate)];
        return { id: subject.id, name: subject.name, count: subject.allocated_sessions, startDate, time, weekdays, schedules: buildSchedules(subject.allocated_sessions, startDate, time, weekdays) };
      }));
    } catch (err) {
      setError(getApiError(err, err instanceof Error ? err.message : "Jadwal paket gagal dimuat."));
    } finally { setLoading(false); }
  }, [id]);
  useEffect(() => { void load(); }, [load]);

  const duration = Number(pkg?.duration_hours || 1);
  const compatibleSlots = useMemo(() => slots.filter((slot) => Number(slot.start_time.slice(0, 2)) + duration <= 23), [slots, duration]);
  const update = (subjectId: number, patch: Partial<Draft>) => setDrafts((current) => current.map((draft) => {
    if (draft.id !== subjectId) return draft;
    const next = { ...draft, ...patch };
    if (patch.startDate !== undefined || patch.time !== undefined || patch.weekdays !== undefined) {
      next.schedules = buildSchedules(next.count, next.startDate, next.time, next.weekdays);
    }
    return next;
  }));

  const getSessionDateErrors = (draft: Draft) => {
    const minDate = earliest(draft.time, bookingLeadHours);
    const counts = new Map<string, number>();
    draft.schedules.forEach((schedule) => {
      const datePart = schedule.slice(0, 10);
      if (datePart) counts.set(datePart, (counts.get(datePart) || 0) + 1);
    });
    return draft.schedules.map((schedule) => {
      const datePart = schedule.slice(0, 10);
      if (!datePart) return "Tanggal sesi wajib diisi.";
      if (datePart < minDate) return `Tanggal paling cepat ${minDate}.`;
      if ((counts.get(datePart) || 0) > 1) return "Tanggal sesi tidak boleh duplikat.";
      return null;
    });
  };

  const submit = async () => {
    const hasInvalidDate = drafts.some((draft) => getSessionDateErrors(draft).some(Boolean));
    if (!drafts.length || drafts.some((draft) => !draft.startDate || !draft.time || draft.schedules.length !== draft.count) || hasInvalidDate) {
      notify.error("Periksa dan lengkapi seluruh tanggal, jam, serta hari belajar sebelum menyimpan.");
      return;
    }
    setSaving(true);
    try {
      const response = await http.post(`/student/packages/${id}/reschedule`, {
        subjects: drafts.map((draft) => ({ package_subject_id: draft.id, schedules: draft.schedules })),
      });
      notify.success(response.data.message);
      navigate("/student/packages", { replace: true });
    } catch (err) { notify.error(getApiError(err, "Jadwal gagal diperbarui.")); }
    finally { setSaving(false); }
  };

  return <StudentLayout title="Ubah Jadwal Paket">
    <div className="space-y-5 pb-24">
      <Link to="/student/packages" className="inline-flex min-h-11 items-center gap-2 rounded-xl px-2 text-sm font-black text-indigo-700"><ArrowLeft size={17}/>Kembali ke Proses</Link>
      <WorkspacePageIntro eyebrow="Pencarian tutor" title="Ubah jadwal paket" description="Atur ulang hanya mapel yang belum mendapat tutor. Pembayaran tidak diulang dan pencarian dimulai kembali setelah jadwal disimpan." icon={CalendarClock} />
      <p className="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-bold leading-6 text-amber-900">Perubahan jadwal dapat membuka lebih banyak kandidat tutor. Periksa seluruh tanggal sebelum menyimpan.</p>

      {loading ? <div className="grid min-h-64 place-items-center"><Loader2 className="animate-spin text-indigo-600" size={34}/></div> : error ? (
        <div className="rounded-3xl border border-rose-200 bg-rose-50 p-6 text-center"><AlertCircle className="mx-auto text-rose-500"/><p className="mt-3 font-bold text-rose-800">{error}</p><button onClick={() => void load()} className="mt-4 inline-flex min-h-11 items-center gap-2 rounded-xl bg-white px-4 font-black text-rose-700"><RefreshCw size={16}/>Coba lagi</button></div>
      ) : <>
        <div className="space-y-4">
          {drafts.map((draft) => {
            const sessionErrors = getSessionDateErrors(draft);
            return <section key={draft.id} className="rounded-[2rem] border border-slate-100 bg-white p-5 shadow-sm sm:p-6">
            <div className="flex flex-wrap items-start justify-between gap-3"><div><h2 className="text-lg font-black text-slate-900">{draft.name}</h2><p className="mt-1 text-xs font-semibold text-slate-500">{draft.count} sesi · {duration} jam/pertemuan</p></div><span className="rounded-full bg-indigo-50 px-3 py-1 text-xs font-black text-indigo-700">Cari ulang setelah disimpan</span></div>
            <div className="mt-5 grid gap-4 md:grid-cols-2">
              <div>
                <label htmlFor={`reschedule-start-${draft.id}`} className="mb-2 block text-xs font-black uppercase tracking-wider text-slate-500">Mulai belajar</label>
                <input id={`reschedule-start-${draft.id}`} type="date" min={earliest(draft.time, bookingLeadHours)} value={draft.startDate} onChange={(e) => update(draft.id,{startDate:e.target.value})} className="form-field"/>
              </div>
              <div className="min-w-0">
                <label htmlFor={`reschedule-time-${draft.id}`} className="mb-2 block text-xs font-black uppercase tracking-wider text-slate-500">Jam belajar</label>
                <ResponsiveSelect id={`reschedule-time-${draft.id}`} value={draft.time} onValueChange={(time)=>update(draft.id,{time})} ariaLabel={`Pilih jam belajar ${draft.name}`} tone="emerald" className="border-emerald-300 bg-emerald-50 text-emerald-800" options={compatibleSlots.map((slot)=>({ value: slot.start_time.slice(0,5), label: slot.label || `${slot.start_time.slice(0,5).replace(":", ".")} WIB` }))}/>
              </div>
            </div>
            {draft.count === 1 ? (
              <p className="mt-4 rounded-xl border border-indigo-100 bg-indigo-50 p-3 text-xs font-semibold leading-5 text-indigo-800">Mapel ini hanya memiliki satu sesi. Tanggal dan jam di atas adalah jadwal yang akan dicari ulang—tidak perlu memilih pola hari berulang.</p>
            ) : (
              <div className="mt-4"><p className="mb-2 text-xs font-black uppercase tracking-wider text-slate-500">Hari belajar · pilih paling banyak {Math.min(4, draft.count)}</p><div className="grid grid-cols-4 gap-2 sm:grid-cols-7">{WEEKDAYS.map((day)=>{const active=draft.weekdays.includes(day.value); const disabled=!active&&draft.weekdays.length>=Math.min(4,draft.count); return <button key={day.value} type="button" disabled={disabled} aria-pressed={active} onClick={()=>{const days=active?draft.weekdays.filter(v=>v!==day.value):[...draft.weekdays,day.value].sort((a,b)=>a-b); update(draft.id,{weekdays:days});}} className={`min-h-11 rounded-xl border text-xs font-black ${active?"border-indigo-600 bg-indigo-600 text-white":"border-slate-200 bg-white text-slate-600 disabled:opacity-30"}`}>{day.short}</button>})}</div><p className="mt-2 text-xs text-slate-500">Ketuk hari aktif untuk membatalkannya, lalu pilih hari lain.</p></div>
            )}
            <div className="mt-5 rounded-2xl bg-slate-50 p-4"><p className="flex items-center gap-2 text-sm font-black text-slate-800"><CalendarClock size={17}/>Tanggal pertemuan</p><ol className="mt-3 grid gap-2 sm:grid-cols-2">{draft.schedules.map((schedule,index)=>{ const dateErr = sessionErrors[index]; return <li key={`${draft.id}-${index}`} className="rounded-xl bg-white p-3 text-xs font-bold text-slate-600"><span>{index+1}. {formatWibDate(parseJakartaInput(schedule),{weekday:"short",day:"numeric",month:"short"})} · {draft.time.replace(":", ".")} WIB</span>{draft.count > 1 && <><input type="date" aria-label={`Tanggal sesi ${index + 1}`} aria-invalid={Boolean(dateErr)} min={earliest(draft.time, bookingLeadHours)} value={schedule.slice(0,10)} onChange={(e)=>setDrafts(current=>current.map(item=>{if(item.id!==draft.id)return item; const schedules=[...item.schedules]; schedules[index]=`${e.target.value}T${item.time}`; schedules.sort((a,b)=>(parseJakartaInput(a)?.getTime()??0)-(parseJakartaInput(b)?.getTime()??0)); return {...item,schedules};}))} className={`form-field mt-2 ${dateErr ? "border-rose-400 focus:border-rose-500 focus:ring-rose-100" : ""}`}/>{dateErr && <p className="mt-1 text-xs font-semibold text-rose-600">{dateErr}</p>}</>}</li>; })}</ol>{draft.schedules.length !== draft.count && <p className="mt-3 text-xs font-bold text-amber-700">Pilih setidaknya satu hari belajar agar {draft.count} tanggal sesi dapat disusun.</p>}</div>
          </section>; })}
        </div>
        <div className="sticky bottom-20 z-20 rounded-2xl border border-indigo-100 bg-white/95 p-3 shadow-xl backdrop-blur sm:bottom-4"><button onClick={submit} disabled={saving||!drafts.length} className="flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-indigo-600 px-5 text-sm font-black text-white disabled:opacity-50">{saving?<Loader2 className="animate-spin" size={18}/>:<CheckCircle2 size={18}/>} {saving?"Menyimpan & mencari tutor…":"Simpan Jadwal & Cari Tutor Lagi"}</button></div>
      </>}
    </div>
  </StudentLayout>;
}
