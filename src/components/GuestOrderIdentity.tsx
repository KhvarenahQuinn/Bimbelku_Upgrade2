import { useState } from "react";
import { CheckCircle2 } from "lucide-react";
import MapLocationPicker from "@/components/MapLocationPicker";
import { buildGoogleMapsUrl } from "@/lib/osmMap";

export type GuestLocation = {
  address: string;
  maps_link: string;
  latitude: number | null;
  longitude: number | null;
  location_consent: boolean;
};

type Props = {
  name: string;
  email: string;
  phone: string;
  mode: string;
  location: GuestLocation;
  onIdentityChange: (field: "name" | "email" | "phone", value: string) => void;
  onLocationChange: (value: GuestLocation) => void;
  section?: "identity" | "location" | "all";
};

export default function GuestOrderIdentity({ name, email, phone, mode, location, onIdentityChange, onLocationChange, section = "all" }: Props) {
  if (section === "location") return mode === "offline" ? <LocationFields location={location} onLocationChange={onLocationChange} /> : null;

  return <section className="rounded-[2rem] border border-slate-100 bg-white p-5 shadow-sm sm:p-7">
    <h2 className="text-lg font-black text-slate-900">Identitas pemesan</h2>
    <p className="mt-2 text-sm leading-6 text-slate-600">Belum perlu login. Setelah draf pesanan tercatat, masuk atau daftar dengan email yang sama untuk membuat tagihan dan membayar.</p>
    <div className="mt-5 grid gap-4 sm:grid-cols-2">
      <label className="text-sm font-bold text-slate-700">Nama lengkap<input autoComplete="name" required maxLength={120} value={name} onChange={(event) => onIdentityChange("name", event.target.value)} className="form-field mt-2" /></label>
      <label className="text-sm font-bold text-slate-700">Nomor WhatsApp<input autoComplete="tel" type="tel" required maxLength={30} value={phone} onChange={(event) => onIdentityChange("phone", event.target.value)} className="form-field mt-2" /></label>
      <label className="text-sm font-bold text-slate-700 sm:col-span-2">Email untuk menghubungkan pesanan<input autoComplete="email" type="email" required maxLength={255} value={email} onChange={(event) => onIdentityChange("email", event.target.value)} className="form-field mt-2" /><span className="mt-1 block text-xs font-normal text-slate-500">Pastikan alamat benar dan dapat diverifikasi. Akun dengan email lain tidak dapat mengambil pesanan ini.</span></label>
    </div>
    {section === "all" && mode === "offline" && <LocationFields location={location} onLocationChange={onLocationChange} />}
  </section>;
}

function LocationFields({ location, onLocationChange }: { location: GuestLocation; onLocationChange: (value: GuestLocation) => void }) {
  const [locationLocked, setLocationLocked] = useState(false);

  return <div id="guest-location" className="rounded-[2rem] border border-amber-200 bg-amber-50 p-5 shadow-sm sm:p-7">
      <h3 className="font-black text-amber-950">Lokasi kelas tatap muka</h3>
      <p className="mt-1 text-sm leading-6 text-amber-900">Diisi pada tahap jadwal agar pilihan program tidak tertahan oleh data lokasi.</p>
      <label className="mt-3 block text-sm font-bold text-slate-700">Alamat belajar<textarea rows={2} maxLength={1000} value={location.address} onChange={(event) => onLocationChange({ ...location, address: event.target.value })} className="form-field mt-2" placeholder="Jalan, nomor, kelurahan, kota" /></label>
      <div className="mt-4">
        <MapLocationPicker
          latitude={location.latitude}
          longitude={location.longitude}
          accent="amber"
          testIdPrefix="guest-map"
          helperText="Klik langsung pada peta, cari lokasi, atau gunakan lokasi saat ini lalu geser pin hingga tepat di alamat belajar."
          onChange={({ latitude, longitude, mapsLink }) => {
            onLocationChange({ ...location, latitude, longitude, maps_link: mapsLink });
            setLocationLocked(false);
          }}
          onConfirm={({ latitude, longitude }) => {
            onLocationChange({
              ...location,
              latitude,
              longitude,
              maps_link: buildGoogleMapsUrl(latitude, longitude),
            });
            setLocationLocked(true);
          }}
          onApplySuggestedAddress={(suggestedAddress) => onLocationChange({ ...location, address: suggestedAddress })}
        />
        {locationLocked && location.latitude !== null && location.longitude !== null && (
          <p
            role="status"
            data-testid="guest-location-confirmed-status"
            className="mt-3 flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-3.5 py-2.5 text-xs font-bold text-emerald-800"
          >
            <CheckCircle2 size={15} className="shrink-0 text-emerald-600" aria-hidden="true" />
            <span>Titik lokasi terkunci untuk pesanan ini</span>
          </p>
        )}
      </div>
      <label className="mt-4 flex items-start gap-2 text-xs leading-5 text-slate-700"><input type="checkbox" checked={location.location_consent} onChange={(event) => onLocationChange({ ...location, location_consent: event.target.checked })} className="mt-1" />Saya setuju alamat dan titik lokasi ini disimpan ke profil akun yang terhubung agar tutor dapat dicari setelah pembayaran.</label>
    </div>;
}
