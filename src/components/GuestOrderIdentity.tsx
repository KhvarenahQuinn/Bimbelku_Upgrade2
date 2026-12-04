import { type ReactNode, type RefObject, useState } from "react";
import { CheckCircle2 } from "lucide-react";
import MapLocationPicker from "@/components/MapLocationPicker";
import { buildGoogleMapsUrl } from "@/lib/osmMap";
import {
  isValidEmail,
  isValidRegistrationEmail,
  registrationEmailGuidance,
} from "@/lib/validation";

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
  onLocationDraftChange?: (coords: { latitude: number; longitude: number }) => void;
  onLocationConfirm?: (coords: { latitude: number; longitude: number }) => void;
  locationConfirmed?: boolean;
  locationWarningBanner?: ReactNode;
  locationSectionRef?: RefObject<HTMLDivElement | null>;
  section?: "identity" | "location" | "all";
};

export default function GuestOrderIdentity({
  name,
  email,
  phone,
  mode,
  location,
  onIdentityChange,
  onLocationChange,
  onLocationDraftChange,
  onLocationConfirm,
  locationConfirmed,
  locationWarningBanner,
  locationSectionRef,
  section = "all",
}: Props) {
  if (section === "location") {
    return mode === "offline" ? (
      <LocationFields
        location={location}
        onLocationChange={onLocationChange}
        onLocationDraftChange={onLocationDraftChange}
        onLocationConfirm={onLocationConfirm}
        locationConfirmed={locationConfirmed}
        locationWarningBanner={locationWarningBanner}
        locationSectionRef={locationSectionRef}
      />
    ) : null;
  }

  const [emailTouched, setEmailTouched] = useState(false);
  const trimmedEmail = email.trim();
  const emailError = (emailTouched || trimmedEmail.length > 0) && trimmedEmail.length > 0
    ? !isValidEmail(trimmedEmail)
      ? "Format email belum valid. Contoh: nama@gmail.com."
      : !isValidRegistrationEmail(trimmedEmail)
        ? registrationEmailGuidance
        : ""
    : emailTouched && trimmedEmail.length === 0
      ? "Email aktif wajib diisi untuk menghubungkan pesanan."
      : "";

  return <section className="rounded-[2rem] border border-slate-100 bg-white p-5 shadow-sm sm:p-7">
    <h2 className="text-lg font-black text-slate-900">Identitas pemesan</h2>
    <p className="mt-2 text-sm leading-6 text-slate-600">Belum perlu login. Setelah draf pesanan tercatat, masuk atau daftar dengan email yang sama untuk membuat tagihan dan membayar.</p>
    <div className="mt-5 grid gap-4 sm:grid-cols-2">
      <label className="text-sm font-bold text-slate-700">Nama lengkap<input autoComplete="name" required maxLength={120} value={name} onChange={(event) => onIdentityChange("name", event.target.value)} className="form-field mt-2" /></label>
      <label className="text-sm font-bold text-slate-700">Nomor WhatsApp<input autoComplete="tel" type="tel" required maxLength={30} value={phone} onChange={(event) => onIdentityChange("phone", event.target.value)} className="form-field mt-2" /></label>
      <label className="text-sm font-bold text-slate-700 sm:col-span-2">
        Email untuk menghubungkan pesanan
        <input
          id="guest-order-email"
          autoComplete="email"
          type="email"
          required
          maxLength={255}
          value={email}
          aria-invalid={Boolean(emailError)}
          aria-describedby={emailError ? "guest-order-email-error" : undefined}
          onBlur={() => setEmailTouched(true)}
          onChange={(event) => onIdentityChange("email", event.target.value)}
          className={`form-field mt-2 ${emailError ? "border-red-400 focus:border-red-500 focus:ring-red-100" : ""}`}
        />
        {emailError ? (
          <span
            id="guest-order-email-error"
            role="alert"
            data-testid="guest-email-error"
            className="mt-1.5 block text-xs font-semibold leading-5 text-red-700"
          >
            {emailError}
          </span>
        ) : (
          <span className="mt-1 block text-xs font-normal text-slate-500">Pastikan alamat benar dan dapat diverifikasi. Akun dengan email lain tidak dapat mengambil pesanan ini.</span>
        )}
      </label>
    </div>
    {section === "all" && mode === "offline" && (
      <LocationFields
        location={location}
        onLocationChange={onLocationChange}
        onLocationDraftChange={onLocationDraftChange}
        onLocationConfirm={onLocationConfirm}
        locationConfirmed={locationConfirmed}
        locationWarningBanner={locationWarningBanner}
        locationSectionRef={locationSectionRef}
      />
    )}
  </section>;
}

function LocationFields({
  location,
  onLocationChange,
  onLocationDraftChange,
  onLocationConfirm,
  locationConfirmed,
  locationWarningBanner,
  locationSectionRef,
}: {
  location: GuestLocation;
  onLocationChange: (value: GuestLocation) => void;
  onLocationDraftChange?: (coords: { latitude: number; longitude: number }) => void;
  onLocationConfirm?: (coords: { latitude: number; longitude: number }) => void;
  locationConfirmed?: boolean;
  locationWarningBanner?: ReactNode;
  locationSectionRef?: RefObject<HTMLDivElement | null>;
}) {
  const [internalLocked, setInternalLocked] = useState(false);
  const isConfirmed = locationConfirmed !== undefined ? locationConfirmed : internalLocked;

  return <div
      id="guest-location"
      ref={locationSectionRef}
      tabIndex={-1}
      className="rounded-[2rem] border border-amber-200 bg-amber-50 p-5 shadow-sm outline-none sm:p-7"
    >
      <h3 className="font-black text-amber-950">Lokasi kelas tatap muka</h3>
      <p className="mt-1 text-sm leading-6 text-amber-900">Pilih dan konfirmasi titik lokasi belajar agar sistem dapat memeriksa jangkauan tutor offline di sekitarmu.</p>
      <label className="mt-3 block text-sm font-bold text-slate-700">Alamat belajar<textarea rows={2} maxLength={1000} value={location.address} onChange={(event) => onLocationChange({ ...location, address: event.target.value })} className="form-field mt-2" placeholder="Jalan, nomor, kelurahan, kota" /></label>
      <div className="mt-4 space-y-3">
        {locationWarningBanner}
        <MapLocationPicker
          latitude={location.latitude}
          longitude={location.longitude}
          accent="amber"
          testIdPrefix="guest-map"
          helperText="Klik langsung pada peta, cari lokasi, atau gunakan lokasi saat ini lalu geser pin hingga tepat di alamat belajar."
          onChange={({ latitude, longitude, mapsLink }) => {
            onLocationChange({ ...location, latitude, longitude, maps_link: mapsLink });
            onLocationDraftChange?.({ latitude, longitude });
            setInternalLocked(false);
          }}
          onConfirm={({ latitude, longitude }) => {
            onLocationChange({
              ...location,
              latitude,
              longitude,
              maps_link: buildGoogleMapsUrl(latitude, longitude),
            });
            onLocationConfirm?.({ latitude, longitude });
            setInternalLocked(true);
          }}
          onApplySuggestedAddress={(suggestedAddress) => onLocationChange({ ...location, address: suggestedAddress })}
        />
        {isConfirmed && location.latitude !== null && location.longitude !== null && (
          <p
            role="status"
            data-testid="guest-location-confirmed-status"
            className="flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-3.5 py-2.5 text-xs font-bold text-emerald-800"
          >
            <CheckCircle2 size={15} className="shrink-0 text-emerald-600" aria-hidden="true" />
            <span>Titik lokasi terkunci untuk pesanan ini</span>
          </p>
        )}
      </div>
      <label className="mt-4 flex items-start gap-2 text-xs leading-5 text-slate-700"><input type="checkbox" checked={location.location_consent} onChange={(event) => onLocationChange({ ...location, location_consent: event.target.checked })} className="mt-1" />Saya setuju alamat dan titik lokasi ini disimpan ke profil akun yang terhubung agar tutor dapat dicari setelah pembayaran.</label>
    </div>;
}
