import { execFileSync, spawn, type ChildProcess } from "node:child_process";
import fs from "node:fs";
import net from "node:net";
import os from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { expect, test, type Page } from "@playwright/test";
import {
  LoginPage,
  MINIMAL_JPEG,
  MINIMAL_PDF,
  TeacherReapplicationPage,
} from "./pages/teacher-reapplication.page";

/**
 * E2E Item #6 — lamaran ulang tutor yang ditolak.
 *
 * Suite ini menyalakan server sementara sendiri (Laravel 127.0.0.1:8000 dan Vite
 * 127.0.0.1:8080) dengan override environment in-process:
 *   TURNSTILE_ENABLED=false TURNSTILE_SECRET_KEY=""   (backend)
 *   VITE_TURNSTILE_SITE_KEY=""                        (frontend)
 * Berkas `.env` di root maupun `bimbelku-backend/.env` tidak disentuh, sehingga
 * konfigurasi pengembangan (TURNSTILE_ENABLED=true) tetap utuh.
 *
 * Fixture akun uji dibuat dan dihapus oleh e2e/fixtures/teacher-reapplication-fixture.php,
 * termasuk profil, mapel, notifikasi, token, baris admin_activity_logs, dan berkas
 * dokumen yang diunggah. Suite ini idempoten: setiap run membersihkan sisanya dulu.
 */

// Proyek ini ESM, jadi lokasi berkas diturunkan dari import.meta.url.
const SPEC_DIR = path.dirname(fileURLToPath(import.meta.url));
const REPO_ROOT = path.resolve(SPEC_DIR, "..");
const BACKEND_DIR = path.join(REPO_ROOT, "bimbelku-backend");
const FIXTURE = path.join(SPEC_DIR, "fixtures", "teacher-reapplication-fixture.php");
const VITE_BIN = path.join(REPO_ROOT, "node_modules", "vite", "bin", "vite.js");

const BACKEND_PORT_PREFERRED = 8000;
const FRONTEND_PORT = 8080;
const PASSWORD = "E2eReapplyPass123!";

const COOLDOWN_EMAIL = "e2e.reapply.cooldown@bimbelku.test";
const READY_EMAIL = "e2e.reapply.ready@bimbelku.test";

const COOLDOWN_REASON = "Foto ijazah kurang jelas";
const READY_REASON = "Mohon perbarui dokumen kualifikasi";

const backendEnv = (port: number): NodeJS.ProcessEnv => ({
  ...process.env,
  TURNSTILE_ENABLED: "false",
  TURNSTILE_SECRET_KEY: "",
  APP_URL: `http://127.0.0.1:${port}`,
  // Cache in-process: hitungan throttle (mis. 3 percobaan / 10 menit per IP+email
  // pada endpoint lamaran ulang) kembali nol setiap server uji dinyalakan, jadi
  // suite tetap idempoten tanpa mengubah konfigurasi `.env` pengembangan.
  CACHE_STORE: "array",
});

const frontendEnv = (backendPort: number): NodeJS.ProcessEnv => ({
  ...process.env,
  VITE_TURNSTILE_SITE_KEY: "",
  // API lokal memakai port backend yang benar-benar dipakai run ini; nilai di
  // `.env` root tetap tidak diubah.
  VITE_API_BASE_URL: `http://127.0.0.1:${backendPort}/api`,
});

let backendPort = BACKEND_PORT_PREFERRED;
let backendOrigin = `http://127.0.0.1:${BACKEND_PORT_PREFERRED}`;
const frontendOrigin = `http://127.0.0.1:${FRONTEND_PORT}`;

const logDir = fs.mkdtempSync(path.join(os.tmpdir(), "bimbelku-e2e-"));
const backendLog = path.join(logDir, "backend.log");
const frontendLog = path.join(logDir, "frontend.log");

let backend: ChildProcess | null = null;
let frontend: ChildProcess | null = null;

const sleep = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));
const sleepSync = (ms: number) => Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, ms);

const escapeRegExp = (value: string) => value.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");

const tailLog = (file: string) => {
  try {
    return fs.readFileSync(file, "utf8").split("\n").slice(-25).join("\n");
  } catch {
    return "(log belum tersedia)";
  }
};

function startProcess(label: string, command: string, args: string[], cwd: string, env: NodeJS.ProcessEnv, logFile: string): ChildProcess {
  const fd = fs.openSync(logFile, "a");
  // detached: proses menjadi pemimpin grup sendiri sehingga seluruh anak
  // (`artisan serve` menurunkan `php -S`) dapat dihentikan sekaligus.
  const child = spawn(command, args, {
    cwd,
    env,
    detached: true,
    stdio: ["ignore", fd, fd],
  });
  // Kegagalan spawn dilaporkan lewat log dan exit code; melempar dari listener
  // akan menjadi uncaught exception di luar kendali test runner.
  child.on("error", (error) => {
    console.error(`[e2e] ${label} gagal dijalankan: ${error.message}`);
  });
  return child;
}

function stopProcess(child: ChildProcess | null, label: string): void {
  if (!child?.pid) return;
  const pid = child.pid;
  for (const signal of ["SIGTERM", "SIGKILL"] as const) {
    try {
      process.kill(-pid, signal);
    } catch {
      try {
        process.kill(pid, signal);
      } catch {
        return;
      }
    }
    // Tunggu singkat; SIGKILL hanya dikirim bila SIGTERM belum menutup grup.
    const deadline = Date.now() + (signal === "SIGTERM" ? 4_000 : 2_000);
    while (Date.now() < deadline) {
      try {
        process.kill(-pid, 0);
      } catch {
        return;
      }
      sleepSync(200);
    }
    console.log(`[e2e] ${label} belum berhenti dengan ${signal}, mengirim sinyal berikutnya.`);
  }
  console.log(`[e2e] ${label} tidak mengonfirmasi berhenti; proses grup ${pid} dianggap selesai.`);
}

async function waitForHttp(origin: string, label: string, child: ChildProcess, logFile: string, timeoutMs = 90_000): Promise<void> {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    if (child.exitCode !== null) {
      throw new Error(`${label} berhenti lebih awal (exit ${child.exitCode}).\n${tailLog(logFile)}`);
    }
    try {
      const response = await fetch(origin, { signal: AbortSignal.timeout(5_000) });
      if (response.status < 500) return;
    } catch {
      // Belum siap; terus coba sampai batas waktu.
    }
    await sleep(500);
  }
  throw new Error(`${label} tidak siap dalam ${timeoutMs} ms.\n${tailLog(logFile)}`);
}

/**
 * Uji keterikatan port secara nyata (bukan hanya membaca `ss`): sebagian
 * lingkungan membatasi port tertentu tanpa menampilkannya sebagai listener.
 */
async function canBind(port: number): Promise<boolean> {
  return new Promise((resolve) => {
    const probe = net.createServer();
    probe.once("error", () => resolve(false));
    probe.listen({ host: "127.0.0.1", port }, () => {
      probe.close(() => resolve(true));
    });
  });
}

async function resolveBackendPort(): Promise<number> {
  for (let port = BACKEND_PORT_PREFERRED; port < BACKEND_PORT_PREFERRED + 20; port += 1) {
    if (await canBind(port)) return port;
  }
  throw new Error(`Tidak ada port backend yang bebas pada rentang ${BACKEND_PORT_PREFERRED}-${BACKEND_PORT_PREFERRED + 19}.`);
}

function runPhp(args: string[], port: number, extraEnv: NodeJS.ProcessEnv = {}): string {
  return execFileSync("php", args, {
    cwd: BACKEND_DIR,
    env: { ...backendEnv(port), ...extraEnv },
    encoding: "utf8",
    stdio: ["ignore", "pipe", "pipe"],
  });
}

function assertNoTurnstileWidget(page: Page) {
  // Guard: bila override VITE_TURNSTILE_SITE_KEY tidak berlaku, langkah 1 tidak
  // akan pernah bisa dikirim dan seluruh skenario harus gagal dengan jelas.
  return expect(page.locator('script[src*="challenges.cloudflare.com"], iframe[src*="challenges.cloudflare.com"]')).toHaveCount(0);
}

test.describe.configure({ mode: "serial", timeout: 180_000 });

test.describe("Rejected tutor re-application", () => {
  test.beforeAll(async () => {
    if (!(await canBind(FRONTEND_PORT))) {
      throw new Error(
        `Port ${FRONTEND_PORT} untuk Vite sudah dipakai. Hentikan proses tersebut lebih dulu: ` +
          `origin frontend harus ${frontendOrigin} agar CORS backend mengizinkannya.`,
      );
    }

    backendPort = await resolveBackendPort();
    backendOrigin = `http://127.0.0.1:${backendPort}`;
    if (backendPort !== BACKEND_PORT_PREFERRED) {
      console.log(`[e2e] port ${BACKEND_PORT_PREFERRED} tidak dapat dipakai, backend memakai ${backendPort}.`);
    }

    // Migrasi baru bersifat aditif dan idempoten; tanpa ini kolom penghitung
    // lamaran ulang belum ada pada basis data pengembangan.
    runPhp(["artisan", "migrate", "--force"], backendPort);

    backend = startProcess(
      "Laravel",
      "php",
      ["artisan", "serve", "--host=127.0.0.1", `--port=${backendPort}`],
      BACKEND_DIR,
      backendEnv(backendPort),
      backendLog,
    );
    await waitForHttp(`${backendOrigin}/up`, "Laravel", backend, backendLog);

    frontend = startProcess(
      "Vite",
      process.execPath,
      [VITE_BIN, "--host", "127.0.0.1", "--port", String(FRONTEND_PORT), "--strictPort"],
      REPO_ROOT,
      frontendEnv(backendPort),
      frontendLog,
    );
    await waitForHttp(frontendOrigin, "Vite", frontend, frontendLog);

    runPhp([FIXTURE, "seed"], backendPort, { E2E_REAPPLY_PASSWORD: PASSWORD });
  });

  test.afterAll(() => {
    try {
      runPhp([FIXTURE, "cleanup"], backendPort, { E2E_REAPPLY_PASSWORD: PASSWORD });
    } catch (error) {
      console.error("[e2e] pembersihan fixture gagal:", error);
    }
    stopProcess(frontend, "Vite");
    stopProcess(backend, "Laravel");
    fs.rmSync(logDir, { recursive: true, force: true });
  });

  test("Scenario 1: rejected login prompts re-application and the 24h cooldown gate blocks submission", async ({ page }) => {
    const login = new LoginPage(page);
    const reapply = new TeacherReapplicationPage(page);
    const expectedEmail = encodeURIComponent(COOLDOWN_EMAIL);

    await login.goto();
    await assertNoTurnstileWidget(page);

    await login.submitCredentials(COOLDOWN_EMAIL, PASSWORD);

    await expect(login.reapplyPrompt()).toBeVisible();
    const href = await login.reapplyLink().getAttribute("href");
    expect(href).toMatch(
      new RegExp(`^/guru/ajukan-ulang\\?email=(?:${escapeRegExp(expectedEmail)}|${escapeRegExp(COOLDOWN_EMAIL)})$`),
    );

    await login.reapplyLink().click();
    await expect(page).toHaveURL(new RegExp(`/guru/ajukan-ulang\\?email=`));
    await expect(page.getByRole("heading", { name: "Ajukan ulang verifikasi" })).toBeVisible();

    // Email dari tautan dipakai kembali, jadi tutor tidak perlu mengetik ulang.
    await expect(reapply.emailInput()).toHaveValue(COOLDOWN_EMAIL);

    await reapply.verifyPassword(PASSWORD);

    // Langkah 2 tampil tanpa formulir: alasan penolakan + hitung mundur 24 jam.
    await expect(page.getByText(COOLDOWN_REASON)).toBeVisible();
    await expect(page.getByText(/24 jam setelah penolakan/)).toBeVisible();
    await expect(reapply.blockedPanel()).toBeVisible();
    await expect(page.getByText(/Sisa kesempatan: 2/)).toBeVisible();

    // Tidak ada jalan untuk mengirim pada masa tunggu.
    await expect(page.getByRole("button", { name: /Kirim lamaran ulang/ })).toHaveCount(0);
    await expect(page.locator("#reapply-row-identity-document")).toHaveCount(0);
    await expect(page.getByRole("button", { name: /^Lanjutkan$/ })).toHaveCount(0);
  });

  test("Scenario 2: full 3-step self-service resubmission leaves the account pending again", async ({ page }) => {
    const reapply = new TeacherReapplicationPage(page);

    await reapply.goto(READY_EMAIL);
    await assertNoTurnstileWidget(page);
    await expect(reapply.emailInput()).toHaveValue(READY_EMAIL);

    await reapply.verifyPassword(PASSWORD);

    // Langkah 2 menandakan permintaan verifikasi selesai; token disimpan setelah
    // respons datang, jadi dibaca dengan polling agar tidak balapan.
    await expect(page.getByText(READY_REASON)).toBeVisible();

    // Token sesi lamaran hanya untuk tab ini, bukan sesi aplikasi.
    await expect.poll(() => reapply.sessionToken(), { timeout: 15_000 }).not.toBeNull();
    expect(await reapply.localToken()).toBeNull();

    const identity = reapply.identityList();
    await expect(identity).toContainText("Tutor E2E Siap");
    await expect(identity).toContainText(READY_EMAIL);
    await expect(identity).toContainText("081200000002");
    await expect(identity).toContainText("TUTOR-");
    await expect(page.getByText(/Perubahan nama, email, atau nomor WhatsApp hanya dapat dilakukan admin/)).toBeVisible();
    await expect(page.locator("input#reapply-name, input[name='name'], input[name='phone']")).toHaveCount(0);

    // Data profesional tetap dapat diperbarui.
    await expect(reapply.degreeInput()).toHaveValue("S.Pd.");
    await reapply.degreeInput().fill("S.Pd. Matematika");
    await expect(reapply.degreeInput()).toHaveValue("S.Pd. Matematika");

    // Tiga dokumen wajib diunggah ulang dengan berkas yang benar-benar valid.
    await reapply.upload("identity_document", { name: "ktp.pdf", mimeType: "application/pdf", buffer: MINIMAL_PDF });
    await reapply.upload("live_selfie", { name: "selfie.jpg", mimeType: "image/jpeg", buffer: MINIMAL_JPEG });
    await reapply.upload("qualification_document", { name: "ijazah.pdf", mimeType: "application/pdf", buffer: MINIMAL_PDF });

    await reapply.goToReview();

    // Langkah 3: ringkasan + step-up password + pernyataan.
    await expect(page.getByText(/Ringkasan pengiriman ke-2/)).toBeVisible();
    await expect(page.getByText("S.Pd. Matematika")).toBeVisible();
    await reapply.submit(PASSWORD);

    // Pengiriman mengunggah tiga berkas dan diolah server (validasi isi +
    // re-encode gambar), jadi kartu sukses diberi batas waktu lebih longgar.
    await expect(reapply.successCard(2)).toBeVisible({ timeout: 45_000 });
    await expect(page.getByText(/Status akun Anda kembali/)).toBeVisible();

    // Sesi lamaran selesai bersama pengiriman.
    expect(await reapply.sessionToken()).toBeNull();
    expect(await reapply.localToken()).toBeNull();
  });
});
